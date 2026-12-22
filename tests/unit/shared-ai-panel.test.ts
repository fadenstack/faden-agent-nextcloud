import { createHash } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, markRaw, nextTick } from 'vue'
import { register, unregister } from '@nextcloud/l10n'
import AgentChat from '../../src/components/AgentChat.vue'
import { OpenAiFake } from '@fadenstack/testing'
import { DeviceSigner } from '@fadenstack/provenance'
import { DEFAULT_PROVENANCE_POLICY } from '@fadenstack/client'
import type { FetchLike, PlacementReport } from '@fadenstack/client'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { SharedAiMarks, sharedAiDefinition, sharedAiOf } from '../../src/agent/sharedAi.ts'
import { relayBase, relayBusyOf, relayFetch } from '../../src/integrations/nextcloud/relay.ts'
import contract from '../../contracts/nextcloud-agent.json'
import type { FileApi, FileContext, Identity } from '../../src/integrations/nextcloud/types.ts'
import type { ScopePolicy } from '../../src/platform/scope.ts'
import type { NativeProvidersApi } from '../../src/providers/client.ts'
import { TURN_TEST_TIMEOUT_MS } from '../helpers/until.ts'
// These tests run whole agent turns; a turn takes longer on a busy machine (tests/helpers/until.ts).
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

// The relay's address on this Nextcloud, as a root install gives it (jsdom has no webroot).
vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}/index.php${path}` }))

/**
 * Shared AI in the panel (brief section 5 C and D, review R1, Compliance's conditions of 17 Dec): the relay as the endpoint,
 * the contract's read tools only, no sign-in, and the device's marks on what is copied out of the chat.
 */

const sharedAi = { origin: 'http://ai.lan:11434', host: 'ai.lan', model: 'qwen3:4b', kind: 'ollama', check: null }
const identity: Identity = { userId: 'pilot-alice', binding: 'binding-1', enabled: true, serverUrl: '', agent: '', development: false, aiMode: 'shared', sharedAi }
const selected: FileContext = { id: 'opaque-context', parentId: 1, expires: 9999999999, file: { id: 2, name: 'report.md', path: '/report.md', etag: 'revision-1', mime: 'text/markdown', size: 20, folder: false, permissions: 31, url: 'https://cloud.test/f/2' } }
const READ_TOOLS = new Set(contract.version.host_tool_contract.filter((tool) => tool.risk === 'read').map((tool) => tool.name))

function fixture(answers: ReturnType<typeof OpenAiFake.text>[], hostIdentity: Identity = identity, fileChanges: Partial<FileApi> = {}) {
	const ai = new OpenAiFake()
	ai.answers.push(...answers)
	const sent: { url: string, init: RequestInit | undefined }[] = []
	const fetchImpl: FetchLike = (input, init) => {
		sent.push({ url: String(input), init })
		return ai.fetch(input, init)
	}
	const files: FileApi = {
		identity: vi.fn(async () => hostIdentity),
		assertIdentity: vi.fn(async () => {}),
		select: vi.fn(async () => selected),
		read: vi.fn(async () => ({ file: selected.file, text: 'The report says 3 %.', partial: false, totalCharacters: 20, processedCharacters: 20 })),
		pdf: vi.fn(async () => new Uint8Array()),
		list: vi.fn(async () => ({ folder: { ...selected.file, folder: true }, files: [], partial: false })),
		propose: vi.fn(),
		approve: vi.fn(),
		commit: vi.fn(),
		...fileChanges,
	}
	return { ai, sent, files, host: new NextcloudAgent(hostIdentity, files, fetchImpl) }
}

/** The JWS header of a signature, base64url-decoded. */
function header(jws: string): Record<string, unknown> {
	const part = jws.split('.')[0]!.replace(/-/g, '+').replace(/_/g, '/')
	return JSON.parse(atob(part + '='.repeat((4 - part.length % 4) % 4)))
}

afterEach(() => {
	vi.restoreAllMocks()
})

describe('shared AI: the definition', () => {
	it('offers the contract\'s read tools only, and no writing suggestion, in five languages', () => {
		const definition = sharedAiDefinition()
		expect(definition.hostToolContract.length).toBeGreaterThan(0)
		expect(definition.hostToolContract.every((tool) => tool.risk === 'read')).toBe(true)
		expect(definition.hostToolContract.map((tool) => tool.name)).toContain('nc_read_file')
		expect(definition.hostToolContract.map((tool) => tool.name)).not.toContain('nc_create_text_file')
		const ui = definition.ui as { suggestions: string[], languages: Record<string, { greeting: string, suggestions: string[] }> }
		expect(ui.suggestions.some((text) => /write|note/i.test(text))).toBe(false)
		expect(Object.keys(ui.languages).sort()).toEqual(['de', 'es', 'fr', 'zh-Hans'])
		for (const own of Object.values(ui.languages)) {
			expect(own.suggestions).toHaveLength(ui.suggestions.length)
		}
	})
	it('is used only when the server says shared AI and names the service', () => {
		expect(sharedAiOf(identity)).toBe(sharedAi)
		expect(sharedAiOf({ ...identity, aiMode: 'server' })).toBeUndefined()
		expect(sharedAiOf({ ...identity, sharedAi: null })).toBeUndefined()
	})
})

describe('shared AI: the panel', () => {
	it('starts without a sign-in, talks only to the relay with the Nextcloud session, and offers read tools only', async () => {
		const { host, sent } = fixture([OpenAiFake.text('The report says 3 %.')])
		try {
			expect(host.tokens).toBeUndefined()
			await host.connectShared()
			expect(host.chat.isReady).toBe(true)
			expect(host.agent.connection).toBe('standalone')
			await expect(host.signIn('alice', 'x')).rejects.toThrow('no sign-in')
			host.offerSelection(await host.selection.select(2))
			await host.send('What does the report say?')
			expect(sent.length).toBeGreaterThan(0)
			for (const request of sent) {
				expect(request.url.startsWith(relayBase() + '/')).toBe(true)
				const headers = new Headers(request.init?.headers)
				expect(headers.get('X-Fadenstack-Session')).toBe('binding-1')
				expect(headers.has('requesttoken')).toBe(true)
				expect(headers.has('authorization')).toBe(false)
				expect(request.init?.credentials).toBe('same-origin')
			}
			const chat = sent.find((request) => request.url.endsWith('/chat/completions'))!
			const body = JSON.parse(String(chat.init?.body))
			expect(body.model).toBe('qwen3:4b')
			const offered = (body.tools ?? []).map((tool: { function: { name: string } }) => tool.function.name).filter((name: string) => name.startsWith('nc_'))
			expect(offered.length).toBeGreaterThan(0)
			expect(offered.every((name: string) => READ_TOOLS.has(name))).toBe(true)
			expect(host.historyAvailable).toBe(false)
		} finally { host.stop(); await host.dispose() }
	})
	it('keeps the scope checks with a policy for a plain-http AI service behind the relay', async () => {
		const policy: ScopePolicy = { version: 'shared-1', gatewayOrigin: sharedAi.origin, aiMode: 'shared', sources: [{ kind: 'user-files' }], destinations: [],
			tools: ['nc_get_selected_file', 'nc_read_file'], sourceClasses: ['standard'], downstreamPolicy: 'unverified', destinationAudiences: [], movements: [], developmentLoopback: true }
		const scopeResource = vi.fn(async (reference: string) => ({ resourceId: reference, revision: 'revision-1', sourceClass: 'standard' as const, audience: 'private' as const, scope: policy.sources[0]! }))
		const { host, sent } = fixture([OpenAiFake.calls(['read', 'nc_read_file', JSON.stringify({ resource_id: 'nextcloud:files:2' })]), OpenAiFake.text('3 %.')],
			{ ...identity, scopePolicy: policy }, { scopeResource })
		try {
			await host.connectShared()
			host.offerSelection(await host.selection.select(2))
			await host.send('What does the report say?')
			expect(host.chat.error).toBeFalsy()
			expect(scopeResource).toHaveBeenCalled()
			expect(sent.filter((request) => request.url.endsWith('/chat/completions'))).toHaveLength(2)
		} finally { host.stop(); await host.dispose() }
	})
	// The stored check as the administrator's check saves it (Settings::storeCheck keeps every field but models and baseUrl).
	// SDK 0.3.3 adds effortLevels; a check saved before has none, and the panel keeps every level then.
	it.each([
		['offers only Auto and Off where the stored check found no thinking levels (qwen3 on Ollama)', { effortLevels: false }, ['auto', 'off'], 'always'],
		['keeps every level where the stored check is older than that field', {}, ['auto', 'off', 'low', 'medium', 'high'], 'lowest'],
	])('%s', async (_name, fields, levels, thinksWhenOff) => {
		const check = { model: 'qwen3:4b', server: 'Ollama', dialect: 'ollama', reachable: true, chat: true, usage: true, toolCalls: true, vision: false, thinksWhenOff: true, contextLength: 40960, watermark: { status: 'Never' }, problems: [], ...fields }
		const { host } = fixture([], { ...identity, sharedAi: { ...sharedAi, check } })
		try {
			await host.connectShared()
			expect([...host.agent.reasoningChoices.levels]).toEqual(levels)
			expect(host.agent.reasoningChoices.thinksWhenOff).toBe(thinksWhenOff)
		} finally {
			host.stop()
			await host.dispose()
		}
	})
	it('says what is missing, and who can set it up, where the scope refuses the Nextcloud address', async () => {
		// The jsdom page is plain http on localhost: without the development switch, the panel's scope refuses it.
		expect(location.origin).toBe('http://localhost:3000')
		const policy: ScopePolicy = { version: 'shared-1', gatewayOrigin: sharedAi.origin, aiMode: 'shared', sources: [{ kind: 'user-files' }], destinations: [], tools: ['nc_get_selected_file', 'nc_read_file'], sourceClasses: ['standard'], downstreamPolicy: 'unverified', destinationAudiences: [], movements: [], developmentLoopback: false }
		const scopeResource = vi.fn(async (reference: string) => ({ resourceId: reference, revision: 'revision-1', sourceClass: 'standard' as const, audience: 'private' as const, scope: policy.sources[0]! }))
		const { host, sent } = fixture([OpenAiFake.text('3 %.')], { ...identity, scopePolicy: policy }, { scopeResource })
		try {
			await host.connectShared()
			host.offerSelection(await host.selection.select(2))
			// The programmatic send keeps the scope's own refusal; the person reads the chat's text.
			await expect(host.send('What does the report say?')).rejects.toMatchObject({ code: 'nextcloud_origin' })
			expect(host.chat.error).toBe('The agent does not work on this Nextcloud address because it does not use HTTPS. Ask your administrator to set up HTTPS for Nextcloud.')
			expect(scopeResource).not.toHaveBeenCalled()
			expect(sent.filter((request) => request.url.endsWith('/chat/completions'))).toHaveLength(0)
		} finally {
			host.stop()
			await host.dispose()
		}
	})
	it('refuses a request anywhere but the relay\'s own routes', async () => {
		const reached = vi.fn(async () => new Response('{}'))
		const relay = relayFetch('binding-1', reached)
		await expect(relay('http://ai.lan:11434/v1/chat/completions')).rejects.toThrow('only to the relay')
		await expect(relay(`${location.origin}/index.php/apps/fadenstack_agent/config`)).rejects.toThrow('only to the relay')
		await expect(relay(`${relayBase()}/models?all=1`)).rejects.toThrow('only to the relay')
		expect(reached).not.toHaveBeenCalled()
		await relay(`${relayBase()}/models`)
		expect(reached).toHaveBeenCalledTimes(1)
	})
})

describe('shared AI: marks on copied answers (review R1, Compliance conditions 2, 4 and 6)', () => {
	it('an answer copied out of the chat carries a device mark that DeviceSigner.verify accepts, with a device: kid and no user id', async () => {
		const answer = 'The report says 3 % of the budget went to travel, which is above the plan for this year.'
		const { host } = fixture([OpenAiFake.text(answer)])
		try {
			await host.connectShared()
			await host.send('What does the report say?')
			const turn = host.chat.turns.at(-1)!
			const copied = await host.agent.markCopy({ text: answer, html: `<p>${answer}</p>`, chat: host.chat.session?.id, turn: turn.id })
			expect(copied.marked).toBe(true)
			expect(copied.html).toContain(`data-ai-generated="${copied.recordId}"`)
			expect(copied.text).toBe(answer)
			const kept = await (await host.marks!.backend()).keptRecords()
			const record = kept.find((entry) => entry.signed.record.id === copied.recordId)!
			expect(record).toBeDefined()
			expect(await DeviceSigner.verify(record.signed.signature)).not.toBeNull()
			expect(String(header(record.signed.signature).kid).startsWith('device:')).toBe(true)
			expect(record.signed.record.provider).toBe('standalone')
			expect(record.timeSource).toBe('device-clock')
			expect(record.signed.timestamp).toBeNull()
			// Condition 2: neither the record nor the signature names the Nextcloud user, not even by the hash that names the key's database.
			const hashed = createHash('sha256').update('pilot-alice').digest('hex')
			const payload = atob(record.signed.signature.split('.')[1]!.replace(/-/g, '+').replace(/_/g, '/'))
			for (const text of [JSON.stringify(record.signed), payload, JSON.stringify(header(record.signed.signature))]) {
				expect(text).not.toContain('pilot-alice')
				expect(text).not.toContain(hashed)
				expect(text).not.toContain(hashed.slice(0, 16))
			}
			expect(host.copyNotes.unmarked).toBe(0)
		} finally { host.stop(); await host.dispose() }
	})
	it('a copied answer\'s record asks no time-stamp authority, carries device-clock, and leaves the time-stamp queue empty', async () => {
		// Compliance, 18 Dec: shared AI's marks carry the computer's clock and no RFC 3161 token. Without the app's switch the SDK
		// would send the signature's hash to DigiCert through the global fetch, and queue the record while it cannot.
		const timeStampRequests: string[] = []
		const isTimeStampRequest = (input: unknown, init?: RequestInit) => /timestamp/i.test(String(input)) || /timestamp-query/i.test(JSON.stringify(init?.headers ?? {}))
		vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
			if (isTimeStampRequest(input, init)) {
				timeStampRequests.push(String(input))
			}
			throw new TypeError('no network in this test')
		})
		const answer = 'The report says 3 % of the budget went to travel.'
		const { host } = fixture([OpenAiFake.text(answer)])
		try {
			await host.connectShared()
			const sign = vi.spyOn(host.marks!, 'signRecord')
			await host.send('What does the report say?')
			const copied = await host.agent.markCopy({ text: answer, html: `<p>${answer}</p>` })
			expect(copied.marked).toBe(true)
			const backend = await host.marks!.backend()
			const kept = await backend.keptRecords()
			const record = kept.find((entry) => entry.signed.record.id === copied.recordId)!
			expect(record.timeSource).toBe('device-clock')
			expect(record.signed.timestamp).toBeNull()
			expect(kept.filter((entry) => entry.queued)).toEqual([])
			expect(await backend.flushTimestampQueue()).toBe(0)
			expect(timeStampRequests).toEqual([])

			// The app's switch wins even over an authority and a fetch handed to the backend.
			const authorityFetch = vi.fn(async () => new Response(new Uint8Array(), { status: 200 }))
			const named = new SharedAiMarks('pilot-alice', () => ({ name: 'Nextcloud Files', version: '0' }), { timestampAuthority: 'https://tsa.example.test/', fetch: authorityFetch })
			const request = sign.mock.calls[0]![0]
			await named.signRecord(request, new AbortController().signal)
			const namedKept = await (await named.backend()).keptRecords()
			expect(namedKept.length).toBeGreaterThan(0)
			expect(namedKept.every((entry) => entry.timeSource === 'device-clock' && entry.signed.timestamp === null && !entry.queued)).toBe(true)
			expect(await (await named.backend()).flushTimestampQueue()).toBe(0)
			expect(authorityFetch).not.toHaveBeenCalled()
			expect(timeStampRequests).toEqual([])
		} finally { host.stop(); await host.dispose() }
	})
	it('a copy this browser cannot sign is still offered, gets the panel\'s note, and is logged without content', async () => {
		const answer = 'A confidential answer that must not reach any log line.'
		const { host } = fixture([OpenAiFake.text(answer)])
		const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
		try {
			await host.connectShared()
			await host.send('Question')
			vi.spyOn(crypto.subtle, 'generateKey').mockRejectedValue(new Error('WebCrypto unavailable'))
			const copied = await host.agent.markCopy({ text: answer, html: `<p>${answer}</p>` })
			expect(copied.marked).toBe(false)
			expect(copied.text).toBe(answer)
			expect(host.copyNotes.unmarked).toBe(1)
			const ours = warn.mock.calls.filter((call) => String(call[0]).startsWith('Fadenstack Agent:'))
			expect(ours).toHaveLength(1)
			expect(JSON.stringify(warn.mock.calls)).not.toContain('confidential')
		} finally { host.stop(); await host.dispose() }
	})
	it('keeps the key in a database named by the user id\'s hash, which "Remove my data" deletes', async () => {
		const names: string[] = []
		const factory = {
			deleteDatabase(name: string) {
				names.push(name)
				const request = {} as IDBOpenDBRequest
				queueMicrotask(() => request.onsuccess?.({ oldVersion: 1 } as unknown as Event))
				return request
			},
		} as unknown as IDBFactory
		const marks = new SharedAiMarks('pilot-alice', () => ({ name: 'Nextcloud Files', version: '0' }))
		const hash = createHash('sha256').update('pilot-alice').digest('hex')
		expect(await marks.principal()).toEqual({ tenantId: 'nextcloud', userId: hash })
		expect(await marks.forget(factory)).toBe(1)
		expect(names).toEqual([`fadenstack-provenance:nextcloud:${hash}`])
		const { host } = fixture([])
		try {
			const forget = vi.spyOn(host.marks!, 'forget').mockResolvedValue(1)
			await host.connectShared()
			await host.agent.deleteMyData()
			expect(forget).toHaveBeenCalled()
		} finally { host.stop(); await host.dispose() }
	})
})

describe('shared AI: the chat shows where the text goes', () => {
	it('names the AI service and model, has no sign-out or workflow connections, and shows the copy note until it is closed', async () => {
		const { host } = fixture([], identity, { nativeProviders: { engineConnections: vi.fn(async () => []) } as unknown as FileApi['nativeProviders'] })
		await host.connectShared()
		const root = document.createElement('div')
		document.body.append(root)
		const app = createApp(AgentChat, { host: markRaw(host) })
		app.mount(root)
		try {
			await nextTick()
			const sign = root.querySelector<HTMLElement>('.fadenstack-own-ai')!
			expect(sign.getAttribute('role')).toBe('note')
			expect(sign.getAttribute('aria-label')).toMatch(/^Standalone: own AI service at ai.lan/)
			expect(sign.getAttribute('aria-label')).toContain('without a Fadenstack server')
			host.chat.setSettingsOpen(true)
			await nextTick()
			expect(root.textContent).toContain('ai.lan')
			expect(root.textContent).toContain('qwen3:4b')
			expect(root.textContent).not.toContain('Sign out')
			// Workflow connections are a server-mode feature: the server refuses their routes in shared mode, so no entry leads there.
			expect(root.textContent).not.toContain('Workflow connections')
			host.chat.setSettingsOpen(false)
			expect(root.querySelector('.fadenstack-copy-note')).toBeNull()
			host.copyNotes.unmarked++
			await nextTick()
			const note = root.querySelector<HTMLElement>('.fadenstack-copy-note')!
			expect(note.getAttribute('role')).toBe('alert')
			expect(note.textContent).toContain('No AI mark: it could not be signed.')
			note.querySelector<HTMLButtonElement>('button')!.click()
			await nextTick()
			expect(root.querySelector('.fadenstack-copy-note')).toBeNull()
			host.copyNotes.unmarked++
			await nextTick()
			expect(root.querySelector('.fadenstack-copy-note')).not.toBeNull()
		} finally { app.unmount(); root.remove(); host.stop(); await host.dispose() }
	})
})

describe('shared AI: the instructions name only the tools of each request', () => {
	/** Each chat request's system message, and the names of the tools it offers. */
	function chatRequests(sent: { url: string, init: RequestInit | undefined }[]) {
		return sent.filter((request) => request.url.endsWith('/chat/completions')).map((request) => {
			const body = JSON.parse(String(request.init?.body)) as { messages: { role: string, content: string }[], tools?: { function: { name: string } }[] }
			return { system: body.messages.find((message) => message.role === 'system')?.content ?? '', tools: (body.tools ?? []).map((tool) => tool.function.name) }
		})
	}
	/** No tool the request does not offer, and nothing only a write needs (drafts, sends, ETag updates, approval cards). */
	function expectOnlyOffered(request: { system: string, tools: string[] }) {
		expect(request.system).toContain('In this Nextcloud you only read.')
		expect((request.system.match(/\bnc_\w+/g) ?? []).filter((name) => !request.tools.includes(name))).toEqual([])
		expect(request.system).not.toMatch(/ETag|edit_kind|Allow|Post in Talk|read before you change/)
	}
	const fileTools = ['nc_get_selected_file', 'nc_get_file_metadata', 'nc_search_files', 'nc_search_in_file', 'nc_read_file', 'nc_list_folder']
	const calendarPolicy: ScopePolicy = {
		version: 'shared-calendar-1',
		gatewayOrigin: sharedAi.origin,
		aiMode: 'shared',
		sources: [{ kind: 'user-files' }],
		destinations: [],
		tools: [...fileTools, 'nc_calendar_list', 'nc_calendar_read'],
		sourceClasses: ['standard'],
		downstreamPolicy: 'unverified',
		destinationAudiences: [],
		movements: [],
		developmentLoopback: true,
	}
	const twoTools: ScopePolicy = { ...calendarPolicy, version: 'shared-two-1', tools: ['nc_get_selected_file', 'nc_read_file'] }
	const scopeResource = (policy: ScopePolicy) => vi.fn(async (reference: string) => ({ resourceId: reference, revision: 'revision-1', sourceClass: 'standard' as const, audience: 'private' as const, scope: policy.sources[0]! }))
	const calendarCapability = { provider: 'calendar', apiVersion: 'caldav-v1', policyVersion: 'native-1', enabled: true, tools: ['nc_calendar_list', 'nc_calendar_read'], conflict: 'conditional', history: 'audit-only', refresh: 'manual', canRead: true, canWrite: false }
	const calendar = (): NativeProvidersApi => ({
		capabilities: vi.fn(async () => [calendarCapability]),
		calendarCollections: vi.fn(async () => []),
		calendarEvents: vi.fn(async () => []),
		calendarEvent: vi.fn(),
	}) as unknown as NativeProvidersApi

	it('the definition\'s instructions name only the contract\'s read tools, and none of its write lines', () => {
		const text = sharedAiDefinition().instructions
		expect((text.match(/\bnc_\w+/g) ?? []).filter((name) => !READ_TOOLS.has(name))).toEqual([])
		expect(text).not.toMatch(/ETag|edit_kind|Allow|draft|Post in Talk|read before you change/)
	})

	it.each([
		['every other app off, without a policy', identity, {}, ['nc_search_files', 'nc_search_in_file', 'nc_read_file']],
		['every other app off, with a policy of two file tools', { ...identity, scopePolicy: twoTools }, { scopeResource: scopeResource(twoTools) }, ['nc_read_file']],
	] as const)('names files only: %s', async (_name, hostIdentity, fileChanges, expected) => {
		const { host, sent } = fixture([OpenAiFake.text('The agent reads only here.')], hostIdentity, fileChanges)
		try {
			await host.connectShared()
			await host.send('Rename report.md to final.md')
			expect(host.chat.error).toBeFalsy()
			const [request] = chatRequests(sent)
			expect(request!.tools).toEqual(expect.arrayContaining([...expected]))
			expectOnlyOffered(request!)
			expect(request!.system).toContain('In this chat you can read files.')
			expect(request!.system).not.toMatch(/calendar|tasks|contacts|mail|talk/i)
			if (hostIdentity.scopePolicy === twoTools) {
				expect(request!.tools.filter((name) => name.startsWith('nc_')).sort()).toEqual(['nc_get_selected_file', 'nc_read_file'])
				expect(request!.system).not.toMatch(/nc_search_files|nc_search_in_file/)
			} else {
				expect(request!.system).toContain('nc_search_files')
			}
		} finally {
			host.stop()
			await host.dispose()
		}
	})

	it('names notes and no other app when only Notes is on', async () => {
		const notesPolicy: ScopePolicy = { ...calendarPolicy, version: 'shared-notes-1', tools: [...fileTools, 'nc_notes_read'] }
		const hostIdentity: Identity = { ...identity, providerSections: ['notes'], scopePolicy: notesPolicy }
		const notes = (): NativeProvidersApi => ({
			capabilities: vi.fn(async () => [{ ...calendarCapability, provider: 'notes', apiVersion: 'notes-v1', tools: ['nc_notes_read'] }]),
			contentRead: vi.fn(), contentPropose: vi.fn(),
		}) as unknown as NativeProvidersApi
		const { host, sent } = fixture([OpenAiFake.text('You have no notes on that.')], hostIdentity, { scopeResource: scopeResource(notesPolicy), nativeProviders: notes() })
		try {
			await host.connectShared()
			await host.send('What do my notes say about the trip?')
			expect(host.chat.error).toBeFalsy()
			const [request] = chatRequests(sent)
			expect(request!.tools).toEqual(expect.arrayContaining(['nc_notes_read', 'nc_read_file']))
			expect(request!.tools).not.toContain('nc_notes_create')
			expectOnlyOffered(request!)
			expect(request!.system).toContain('In this chat you can read files and notes.')
			expect(request!.system).not.toMatch(/calendar|tasks|contacts|mail|talk/i)
		} finally {
			host.stop()
			await host.dispose()
		}
	})

	it('names bookmarks and no other app when only Bookmarks is on', async () => {
		const bookmarksPolicy: ScopePolicy = { ...calendarPolicy, version: 'shared-bookmarks-1', tools: [...fileTools, 'nc_bookmarks_read'] }
		const hostIdentity: Identity = { ...identity, providerSections: ['bookmarks'], scopePolicy: bookmarksPolicy }
		const bookmarks = (): NativeProvidersApi => ({
			capabilities: vi.fn(async () => [{ ...calendarCapability, provider: 'bookmarks', apiVersion: 'bookmarks-api', tools: ['nc_bookmarks_read'] }]),
			contentRead: vi.fn(), contentPropose: vi.fn(),
		}) as unknown as NativeProvidersApi
		const { host, sent } = fixture([OpenAiFake.text('You have no bookmark on that.')], hostIdentity, { scopeResource: scopeResource(bookmarksPolicy), nativeProviders: bookmarks() })
		try {
			await host.connectShared()
			await host.send('Which bookmarks do I have about the trip?')
			expect(host.chat.error).toBeFalsy()
			const [request] = chatRequests(sent)
			expect(request!.tools).toEqual(expect.arrayContaining(['nc_bookmarks_read', 'nc_read_file']))
			expect(request!.tools).not.toContain('nc_bookmarks_create')
			expectOnlyOffered(request!)
			expect(request!.system).toContain('In this chat you can read files and bookmarks.')
			expect(request!.system).not.toMatch(/calendar|tasks|contacts|mail|talk|notes|deck/i)
		} finally {
			host.stop()
			await host.dispose()
		}
	})

	it('names forms and no other app when only Forms is on', async () => {
		const formsPolicy: ScopePolicy = { ...calendarPolicy, version: 'shared-forms-1', tools: [...fileTools, 'nc_forms_read'] }
		const hostIdentity: Identity = { ...identity, providerSections: ['forms'], scopePolicy: formsPolicy }
		const forms = (): NativeProvidersApi => ({
			capabilities: vi.fn(async () => [{ ...calendarCapability, provider: 'forms', apiVersion: 'forms-v3', tools: ['nc_forms_read'] }]),
			contentRead: vi.fn(), contentPropose: vi.fn(),
		}) as unknown as NativeProvidersApi
		const { host, sent } = fixture([OpenAiFake.text('You have no form on that.')], hostIdentity, { scopeResource: scopeResource(formsPolicy), nativeProviders: forms() })
		try {
			await host.connectShared()
			await host.send('Which forms do I have?')
			expect(host.chat.error).toBeFalsy()
			const [request] = chatRequests(sent)
			expect(request!.tools).toEqual(expect.arrayContaining(['nc_forms_read', 'nc_read_file']))
			for (const write of ['nc_forms_create_form', 'nc_forms_submit_response']) expect(request!.tools).not.toContain(write)
			expectOnlyOffered(request!)
			expect(request!.system).toContain('In this chat you can read files and forms.')
			expect(request!.system).not.toMatch(/calendar|tasks|contacts|mail|talk|notes|deck|bookmark/i)
		} finally {
			host.stop()
			await host.dispose()
		}
	})

	it('names Collectives pages and no other app when only Collectives is on', async () => {
		const collectivesPolicy: ScopePolicy = { ...calendarPolicy, version: 'shared-collectives-1', tools: [...fileTools, 'nc_collectives_read'] }
		const hostIdentity: Identity = { ...identity, providerSections: ['collectives'], scopePolicy: collectivesPolicy }
		const collectives = (): NativeProvidersApi => ({
			capabilities: vi.fn(async () => [{ ...calendarCapability, provider: 'collectives', apiVersion: 'collectives-v1.0', tools: ['nc_collectives_read'] }]),
			contentRead: vi.fn(), contentPropose: vi.fn(),
		}) as unknown as NativeProvidersApi
		const { host, sent } = fixture([OpenAiFake.text('You have no page on that.')], hostIdentity, { scopeResource: scopeResource(collectivesPolicy), nativeProviders: collectives() })
		try {
			await host.connectShared()
			await host.send('Which collectives do I have?')
			expect(host.chat.error).toBeFalsy()
			const [request] = chatRequests(sent)
			expect(request!.tools).toEqual(expect.arrayContaining(['nc_collectives_read', 'nc_read_file']))
			for (const write of ['nc_collectives_create_page', 'nc_collectives_delete_page']) expect(request!.tools).not.toContain(write)
			expectOnlyOffered(request!)
			expect(request!.system).toContain('In this chat you can read files and Collectives pages.')
			expect(request!.system).not.toMatch(/calendar|tasks|contacts|mail|talk|notes|deck|bookmark|forms|tables/i)
		} finally {
			host.stop()
			await host.dispose()
		}
	})

	it('names tables and no other app when only Tables is on', async () => {
		const tablesPolicy: ScopePolicy = { ...calendarPolicy, version: 'shared-tables-1', tools: [...fileTools, 'nc_tables_read'] }
		const hostIdentity: Identity = { ...identity, providerSections: ['tables'], scopePolicy: tablesPolicy }
		const tables = (): NativeProvidersApi => ({
			capabilities: vi.fn(async () => [{ ...calendarCapability, provider: 'tables', apiVersion: 'tables-v1', tools: ['nc_tables_read'] }]),
			structuredRead: vi.fn(), structuredPropose: vi.fn(),
		}) as unknown as NativeProvidersApi
		const { host, sent } = fixture([OpenAiFake.text('You have no table on that.')], hostIdentity, { scopeResource: scopeResource(tablesPolicy), nativeProviders: tables(), tables: { readTable: vi.fn() } as never })
		try {
			await host.connectShared()
			await host.send('Which tables do I have?')
			expect(host.chat.error).toBeFalsy()
			const [request] = chatRequests(sent)
			expect(request!.tools).toEqual(expect.arrayContaining(['nc_tables_read', 'nc_read_file']))
			for (const write of ['nc_tables_add_column', 'nc_tables_add_row', 'nc_tables_update_row', 'nc_tables_delete_row']) expect(request!.tools).not.toContain(write)
			expectOnlyOffered(request!)
			expect(request!.system).toContain('In this chat you can read files and tables.')
			expect(request!.system).not.toMatch(/calendar|tasks|contacts|mail|talk|notes|deck|bookmark|forms/i)
		} finally {
			host.stop()
			await host.dispose()
		}
	})

	it('names Deck boards and no other app when only Deck is on', async () => {
		const deckPolicy: ScopePolicy = { ...calendarPolicy, version: 'shared-deck-1', tools: [...fileTools, 'nc_deck_read'] }
		const hostIdentity: Identity = { ...identity, providerSections: ['deck'], scopePolicy: deckPolicy }
		const deck = (): NativeProvidersApi => ({
			capabilities: vi.fn(async () => [{ ...calendarCapability, provider: 'deck', apiVersion: 'deck-v1.0', tools: ['nc_deck_read'] }]),
			structuredRead: vi.fn(), structuredPropose: vi.fn(),
		}) as unknown as NativeProvidersApi
		const { host, sent } = fixture([OpenAiFake.text('Nothing is due on your boards.')], hostIdentity, { scopeResource: scopeResource(deckPolicy), nativeProviders: deck(), deck: { readBoard: vi.fn() } })
		try {
			await host.connectShared()
			await host.send('What is due on my boards?')
			expect(host.chat.error).toBeFalsy()
			const [request] = chatRequests(sent)
			expect(request!.tools).toEqual(expect.arrayContaining(['nc_deck_read', 'nc_read_file']))
			for (const write of ['nc_deck_patch', 'nc_deck_create', 'nc_deck_move', 'nc_deck_assign', 'nc_deck_label']) expect(request!.tools).not.toContain(write)
			expectOnlyOffered(request!)
			expect(request!.system).toContain('In this chat you can read files and Deck boards.')
			expect(request!.system).not.toMatch(/calendar|tasks|contacts|mail|talk|notes/i)
		} finally {
			host.stop()
			await host.dispose()
		}
	})

	it('names the calendar read and no other app when only Calendar is on', async () => {
		const hostIdentity: Identity = { ...identity, providerSections: ['calendar'], scopePolicy: calendarPolicy }
		const { host, sent } = fixture([OpenAiFake.text('Nothing is planned today.')], hostIdentity, { scopeResource: scopeResource(calendarPolicy), nativeProviders: calendar() })
		try {
			await host.connectShared()
			await host.send('What is on my calendar today?')
			expect(host.chat.error).toBeFalsy()
			const [request] = chatRequests(sent)
			expect(request!.tools).toEqual(expect.arrayContaining(['nc_calendar_read', 'nc_read_file']))
			expect(request!.tools.filter((name) => /^nc_(tasks|contacts|mail|talk)_/.test(name))).toEqual([])
			expectOnlyOffered(request!)
			expect(request!.system).toContain('nc_calendar_read reads a date window')
			expect(request!.system).toContain('In this chat you can read files and calendar events.')
			expect(request!.system).not.toMatch(/tasks|contacts|mail|talk/i)
		} finally {
			host.stop()
			await host.dispose()
		}
	})
})

describe('shared AI: an answer SGLang sent without its mark (Compliance, 18 Dec)', () => {
	// Long enough to need the watermark layer (the policy's short_text_tokens is 200).
	const answer = 'The report says 3 % of the budget went to travel, which is above the plan for this year. '.repeat(30).trim()
	const sglang = { ...sharedAi, kind: 'sglang' }

	/** Copies the answer of one turn, with what the relay said of the mark; the placement's watermark layer and the copy. */
	async function copied(relaySaid: Record<string, string>, onMissing: 'record' | 'refuse') {
		const { ai, host } = fixture([OpenAiFake.text(answer)], { ...identity, sharedAi: sglang })
		Object.assign(ai.chatHeaders, relaySaid)
		try {
			await host.connectShared()
			vi.spyOn(host.marks!, 'policy').mockResolvedValue({ ...DEFAULT_PROVENANCE_POLICY, on_missing: onMissing })
			const reports: PlacementReport[] = []
			vi.spyOn(host.marks!, 'reportPlacement').mockImplementation(async (report) => {
				reports.push(report)
			})
			await host.send('What does the report say?')
			const copy = await host.agent.markCopy({ text: answer, html: `<p>${answer}</p>`, chat: host.chat.session?.id, turn: host.chat.turns.at(-1)!.id })
			return { copy, watermark: reports.flatMap((report) => report.layers).find((layer) => layer.layer === 'watermark') }
		} finally {
			host.stop()
			await host.dispose()
		}
	}

	it.each([
		['no --enable-watermark', 'flag'],
		['no key in --watermark-config', 'key'],
	])('the record says the watermark was not applied, and why, after the relay sent the request without it (%s)', async (_case, missing) => {
		// What the relay sends on that answer (lib/SharedAi/StreamResponse.php).
		const { copy, watermark } = await copied({ 'x-watermark': 'none', 'x-fadenstack-watermark-missing': missing }, 'record')
		expect(copy.marked).toBe(true)
		expect(watermark).toMatchObject({ layer: 'watermark', method: 'endpoint-sglang', applied: false, reason: 'no-watermark-remote-model' })
	})
	it('a policy that requires the watermark still refuses that copy', async () => {
		const { copy } = await copied({ 'x-watermark': 'none', 'x-fadenstack-watermark-missing': 'flag' }, 'refuse')
		expect(copy.refused).toBe(true)
		expect(copy.marked).toBe(false)
		expect(copy.html).toBeUndefined()
	})
	it('an answer SGLang confirms as marked keeps its mark, under the same policy', async () => {
		const { copy, watermark } = await copied({ 'x-watermark': 'true' }, 'refuse')
		expect(watermark).toMatchObject({ layer: 'watermark', applied: true })
		expect(copy.refused).toBeFalsy()
		expect(copy.marked).toBe(true)
	})
})

describe('shared AI: the busy notice in the panel\'s words (18 Dec)', () => {
	const SENTENCE = {
		shared_ai_busy: 'Your question was not sent, because as many answers are already running as your administrator allows at one time.',
		shared_ai_busy_self: 'One of your answers is still running in another tab or window, or on another device, so wait for it or stop it there.',
	}
	const vllm: Identity = { ...identity, sharedAi: { ...sharedAi, kind: 'vllm' } }
	/** A panel whose relay answers every chat with Nextcloud's 429 and this code (lib/SharedAi/Leases.php, RelayProblem.php). */
	function busy(code: string) {
		const { files } = fixture([], vllm)
		const ai = new OpenAiFake()
		const fetchImpl: FetchLike = async (input, init) => String(input).endsWith('/chat/completions')
			? new Response(JSON.stringify({ error: { message: 'The relay\'s own English words.', type: 'fadenstack_relay', code } }), { status: 429, headers: { 'Content-Type': 'application/json', 'Retry-After': '5' } })
			: ai.fetch(input, init)
		return new NextcloudAgent(vllm, files, fetchImpl)
	}
	/** The notice the panel shows after one question, and after `then` (a reload of the chat, say). */
	async function notice(code: string, then?: (host: NextcloudAgent) => Promise<void>): Promise<HTMLElement> {
		const host = busy(code)
		await host.connectShared()
		const root = document.createElement('div')
		document.body.append(root)
		const app = createApp(AgentChat, { host: markRaw(host) })
		app.mount(root)
		try {
			await host.send('What does the report say?')
			await then?.(host)
			await nextTick()
			const shown = root.querySelector<HTMLElement>('.fdn-notice')!
			expect(shown).not.toBeNull()
			return shown.cloneNode(true) as HTMLElement
		} finally {
			app.unmount()
			root.remove()
			host.stop()
			await host.dispose()
		}
	}

	// Also the check on the SDK: should it word its 429 line differently, the renderer no longer matches and these fail.
	it.each(['shared_ai_busy', 'shared_ai_busy_self'] as const)('%s: the SDK\'s warning with the panel\'s sentence, not its technical line', async (code) => {
		const shown = await notice(code)
		expect(shown.className).toContain('fdn-notice-warning')
		expect(shown.getAttribute('role')).toBe('alert')
		expect(shown.querySelector('strong')?.textContent).toBe('Too many requests')
		expect(shown.textContent).toContain(`${SENTENCE[code]} Try again in 5 s.`)
		for (const technical of ['endpoint', '429', code, 'The relay\'s own English words.']) {
			expect(shown.textContent).not.toContain(technical)
		}
	})
	it('keeps the sentence when the chat is opened again, without the wait the SDK does not keep', async () => {
		const shown = await notice('shared_ai_busy', async (host) => {
			await host.chat.openSession(host.chat.session!.id)
		})
		expect(shown.textContent).toContain(SENTENCE.shared_ai_busy)
		expect(shown.textContent).not.toContain('endpoint')
	})
	it('shows the sentence in the page\'s language', async () => {
		const german = JSON.parse(readFileSync('l10n/de.json', 'utf8')) as { translations: Record<string, string> }
		register('fadenstack_agent', german.translations)
		try {
			expect((await notice('shared_ai_busy_self')).textContent).toContain(german.translations[SENTENCE.shared_ai_busy_self])
		} finally {
			unregister('fadenstack_agent')
		}
	})
	it('leaves every other 429 in the SDK\'s words', async () => {
		expect((await notice('rate_limit_exceeded')).textContent).toContain('The endpoint\'s rate limit applied (429): rate_limit_exceeded')
	})
	it('matches only the relay\'s two codes at the start of the SDK\'s line', () => {
		expect(relayBusyOf('The endpoint\'s rate limit applied (429): shared_ai_busy Try again in 5 s.')).toEqual({ code: 'shared_ai_busy', rest: 'Try again in 5 s.' })
		expect(relayBusyOf('The endpoint\'s rate limit applied (429): shared_ai_busy_self')).toEqual({ code: 'shared_ai_busy_self', rest: '' })
		expect(relayBusyOf('The endpoint\'s rate limit applied (429): shared_ai_busy_selfish')).toBeNull()
		expect(relayBusyOf('Quoted: The endpoint\'s rate limit applied (429): shared_ai_busy')).toBeNull()
		expect(relayBusyOf('The server\'s rate limit applied (429): shared_ai_busy')).toBeNull()
	})
})
