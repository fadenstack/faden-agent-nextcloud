import { describe, expect, it, vi } from 'vitest'
import axios from '@nextcloud/axios'
import { ApprovalPart } from '@fadenstack/ui'
import { createApp, markRaw, nextTick } from 'vue'
import AgentChat from '../../src/components/AgentChat.vue'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { CHANGED_RESULT, EXCERPT_NOTE, EXCERPT_RESULT, withoutChanged } from '../../src/agent/changedSources.ts'
import { REFUSAL_TEXT } from '../../src/agent/refusal.ts'
import { NextcloudFiles } from '../../src/integrations/nextcloud/files.ts'
import type { FileApi, FileContext, Identity } from '../../src/integrations/nextcloud/types.ts'
import type { ScopePolicy } from '../../src/platform/scope.ts'
import { TURN_TEST_TIMEOUT_MS, until } from '../helpers/until.ts'
import { IdentityCheck, openLater } from '../helpers/endEarly.ts'
import type { EarlyEnd } from '../helpers/endEarly.ts'
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

// The app's own client asks the server whether an earlier file may still be used, so its errors are the real ones.
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), put: vi.fn(), post: vi.fn(), delete: vi.fn(), request: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}${path}` }))
vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'test-csrf' }))
vi.mock('../../src/components/HeaderButton.vue', () => ({ default: { template: '<button>Fadenstack Agent</button>' } }))

// Files follow the rule of the other apps: a file that changed after it was read does not lock the chat, and its old text
// does not go to the model again. The model is told that the source changed and can read it again.
const policy: ScopePolicy = {
	version: 'files-1', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [{ kind: 'user-files' }],
	tools: ['nc_read_file', 'nc_update_text_file', 'nc_search_content', 'nc_search_files', 'nc_list_folder', 'nc_get_selected_file'], sourceClasses: ['standard'], downstreamPolicy: 'unverified', destinationAudiences: ['private'],
	movements: [{ source: 'standard', destination: 'private' }], developmentLoopback: true,
}
const identity: Identity = { userId: 'alice', binding: 'b', enabled: true, serverUrl: 'https://faden.test', agent: 'nc', development: false, scopePolicy: policy }

type Step = { toolCalls: { id: string, name: string, arguments: Record<string, unknown> }[] } | { text: string }

/** What axios rejects with when the server answers with an error status. */
const failed = (status: number, message: string) => Object.assign(new Error(`Request failed with status code ${status}`), { isAxiosError: true, response: { status, data: { message } } })

/**
 * `shares`: the chat may read the shares of a file and the overview of a folder as well. `shared`: the policy lets content go to shared places. `hits`:
 * the files a file name search and the folder list find.
 */
function setup({ shares = false, shared = false, hits = [2] }: { shares?: boolean, shared?: boolean, hits?: number[] } = {}) {
	const rules: ScopePolicy = shared ? { ...policy, destinationAudiences: ['private', 'shared'], movements: [...policy.movements, { source: 'standard', destination: 'shared' }] } : policy
	const who: Identity = { ...identity, ...shares ? { filesReadsEnabled: true } : {}, scopePolicy: { ...rules, tools: [...rules.tools, ...shares ? ['nc_files_shares_read', 'nc_files_organize_read'] : []] } }
	const file = { revision: 'etag-1', text: 'BUDGET-OLD' }
	// A second file, for a change after the first one is gone.
	const other = { revision: 'etag-1', text: 'OTHER-TEXT' }
	const of = (id: number) => id === 3 ? other : file
	// The server's answer to the check of an earlier file: its current revision, or a refusal (by file).
	const refusals = new Map<string, { status: number, message: string, purpose?: string }>()
	let sourceClass = 'standard'
	// The audience of each file that is shared; any other file is private.
	const audiences = new Map<string, string>()
	const checks: string[] = []
	vi.mocked(axios.post).mockReset()
	vi.mocked(axios.post).mockImplementation((async (url: string, body: { resourceId: string, purpose: string }) => {
		if (!url.endsWith('/apps/fadenstack_agent/scope/resource')) {
			throw new Error('Unexpected request: ' + url)
		}
		checks.push(body.resourceId)
		const refusal = refusals.get(body.resourceId)
		if (refusal && (refusal.purpose === undefined || refusal.purpose === body.purpose)) {
			// As the server answers: the check of a deleted file's shares finds no file (404), its other checks say 410.
			throw failed(refusal.status === 410 && body.purpose === 'shares' ? 404 : refusal.status, refusal.message)
		}
		// The folder Plans (1) keeps its own version.
		const id = Number(body.resourceId.split(':')[2])
		return { data: { resourceId: body.resourceId, revision: id === 1 ? 'folder-1' : of(id).revision, sourceClass, audience: audiences.get(body.resourceId) ?? 'private', scope: { kind: 'user-files' } } }
	}) as never)
	const client = new NextcloudFiles(who)
	const check = new IdentityCheck()
	const names: Record<number, string> = { 2: 'plan.md', 3: 'other.md' }
	const name = (id: number) => names[id]!
	const context = (id = 2): FileContext => ({ id: `ctx-${id}-${of(id).revision}`, parentId: 1, expires: 9999999999,
		file: { id, name: name(id), path: '/' + name(id), etag: of(id).revision, mime: 'text/markdown', size: of(id).text.length, folder: false, permissions: 31, url: 'https://cloud.test/f/' + id } })
	const idOf = (contextId: string) => Number(contextId.split('-')[1])
	let proposed = 2
	// The files the server leaves out of a search or a list, as their class is not allowed (FileService::listing).
	const leftOut = new Set<number>()
	const found = () => hits.filter((id) => !leftOut.has(id))
	// A change of the file right after a search or a listing has its answer, before the answer is recorded.
	type Answer = 'list' | 'resolve' | 'content'
	let afterAnswer: Answer | undefined
	const answered = <T>(answer: Answer, result: T): T => {
		if (afterAnswer === answer) {
			afterAnswer = undefined
			Object.assign(file, { revision: 'etag-2', text: 'BUDGET-NEW' })
		}
		return result
	}
	const folder = { id: 1, name: 'Plans', path: '/Plans', etag: 'folder-1', mime: 'httpd/unix-directory', size: 0, folder: true, permissions: 31, url: 'https://cloud.test/f/1' }
	const files = {
		identity: async () => who, assertIdentity: check.run,
		// The folder Plans (1) can be included as well.
		select: vi.fn(async (id: number) => (id === 1 ? { id: 'ctx-1-folder-1', parentId: 0, expires: 9999999999, file: folder } : context(id))),
		read: vi.fn(async (contextId: string) => {
			const id = idOf(contextId)
			return { file: context(id).file, text: of(id).text, partial: false, totalCharacters: of(id).text.length, processedCharacters: of(id).text.length }
		}),
		pdf: vi.fn(),
		list: vi.fn(async () => answered('list', { folder, files: found().map((id) => context(id).file), partial: found().length < hits.length })),
		searchTransport: {
			plan: vi.fn(async () => ({ filters: { query: 'plan', scope: 'all', limit: 20, sort_by: 'relevance', sort_direction: 'desc' }, queries: ['native query'], backend: 'webdav-search' })),
			dav: vi.fn(async () => '<d:multistatus xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">' + hits.map((id) => `<d:response><d:propstat><d:prop><oc:fileid>${id}</oc:fileid></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>`).join('') + '</d:multistatus>'),
			resolve: vi.fn(async (ids: string[]) => answered('resolve', ids.map((id) => Number(id.split(':')[2])).filter((id) => !leftOut.has(id)).map((id) => context(id).file))),
			capabilities: vi.fn(async () => ({ filename_search: true, document_search: false, indexed_content_search: true, bounded_content_search: false, provider: 'test', explanation: '' })),
			content: vi.fn(async () => answered('content', { available: true, provider: 'test', explanation: '', partial: false, next_page: null, results: [{ file: context(2).file, excerpt: 'EXCERPT ' + file.text }] })),
		},
		propose: vi.fn(async (contextId: string, args: Record<string, unknown>) => {
			proposed = idOf(contextId)
			return { id: 'update-1', contextId, ...args, target: '/' + name(proposed), before: of(proposed).text }
		}),
		approve: vi.fn(async () => {}),
		cancelProposal: vi.fn(async () => {}),
		// The agent's own change: the file has a new version afterwards.
		commit: vi.fn(async () => {
			Object.assign(of(proposed), { revision: 'etag-2', text: proposed === 3 ? 'OTHER-WRITTEN' : 'BUDGET-WRITTEN' })
			return { operation: 'update', file: context(proposed).file }
		}),
		scopeResource: client.scopeResource.bind(client),
		...shares ? {
			// The overview of the folder Plans (1): the files the search and the list find.
			organizeRead: vi.fn(async (resourceId: string) => ({ directory: '/Plans', resourceId, etag: 'folder-1', partial: found().length < hits.length,
				entries: found().map((id) => ({ resourceId: `nextcloud:files:${id}`, filename: name(id), etag: of(id).revision, folder: false, size: of(id).text.length,
					modified: 1700000000, permissions: 31, href: `https://cloud.test/f/${id}` })) })),
			sharesRead: vi.fn(async (resourceId: string) => ({ resourceId, etag: file.revision, complete: true, coverage: 'all',
				shares: [{ id: 5, shareType: 0, permissions: 1, path: '/plan.md', shareWith: 'bob', shareWithDisplayName: 'SHARED-WITH-BOB' }] })),
		} : {},
	} as unknown as FileApi
	let script: Step[] = [], n = 0, between: (() => void) | undefined
	const gateway = new FakeGateway({ serverUrl: who.serverUrl, agents: [{ slug: 'nc', version: 1, contextLength: 32768,
		contract: [{ name: 'nc_read_file', risk: 'read' }, { name: 'nc_update_text_file', risk: 'write' }, { name: 'nc_search_content', risk: 'read' },
			{ name: 'nc_search_files', risk: 'read' }, { name: 'nc_list_folder', risk: 'read' }, { name: 'nc_get_selected_file', risk: 'read' }, { name: 'nc_files_shares_read', risk: 'read' },
			{ name: 'nc_files_organize_read', risk: 'read' }] as never }], users: [{ email: 'alice', password: 'test', agents: ['nc'] }],
	model: () => {
		n++
		const step = script.shift()
		if (step && 'toolCalls' in step) {
			between?.()
		}
		return step ?? { text: 'Answer ' + n }
	} })
	const host = new NextcloudAgent(who, files, gateway.fetch)
	return {
		file, host, gateway, files, checks, check,
		/** `purpose`: only this check of the file is refused, such as the check of its shares. */
		refuse: (status: number, message: string, reference = 'nextcloud:files:2', purpose?: string) => { refusals.set(reference, { status, message, purpose }) },
		/** The file is back: the server answers its check again, with this class. */
		restore: (as = 'standard', reference = 'nextcloud:files:2') => { refusals.delete(reference); sourceClass = as },
		/** The server leaves this file out of a search and a list: its class is not allowed. */
		leaveOut: (id: number) => { leftOut.add(id) },
		/** The person shares the file with someone. */
		share: (reference = 'nextcloud:files:3') => { audiences.set(reference, 'shared') },
		// The person includes the file, and the model reads it with the tool as well: the text is in the chat twice.
		read: async () => {
			host.offerSelection(await host.selection.select(2))
			script = [{ toolCalls: [{ id: 'read-1', name: 'nc_read_file', arguments: {} }] }]
			await host.send('Read the plan')
		},
		say: (text: string, steps: Step[] = [], include = false) => { script = steps; return host.send(text, include) },
		sent: () => JSON.stringify(gateway.modelCalls.at(-1)?.messages),
		calls: () => gateway.modelCalls.length,
		onModel: (callback: () => void) => { between = callback },
		/** The file changes right after the next search or listing of this kind has its answer. */
		changeAfterAnswer: (answer: Answer) => { afterAnswer = answer },
		/** The person renames the file: it gets a new name and a new version. */
		rename: (to: string) => { names[2] = to; file.revision = 'etag-2' },
		toolResults: () => JSON.stringify(gateway.modelCalls.at(-1)?.messages.filter((message) => message.role === 'tool')),
		/** The text parts of the current question in a model request: the last message of the person. */
		question: (at = -1) => questionParts(gateway.modelCalls.at(at)?.messages),
	}
}

function questionParts(messages: readonly { role?: unknown, content?: unknown }[] | undefined): (string | undefined)[] {
	const content = [...messages ?? []].reverse().find((message) => message.role === 'user')?.content
	return typeof content === 'string' ? [content] : ((content ?? []) as { text?: string }[]).map((part) => part.text)
}
const run = async (body: (s: ReturnType<typeof setup>) => Promise<void>, options: Parameters<typeof setup>[0] = {}) => { const s = setup(options); try { await s.host.signIn('alice', 'test'); await body(s) } finally { s.host.stop(); await s.host.dispose() } }

describe('a changed file does not lock the chat', () => {
	it('unchanged: the earlier text goes on being part of the chat', () => run(async (s) => {
		await s.read()
		await s.say('What does it say?')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.sent().split('BUDGET-OLD').length - 1).toBe(2)
	}))

	it('changed: the next question is answered, and neither the included text nor the read result goes out again', () => run(async (s) => {
		await s.read()
		Object.assign(s.file, { revision: 'etag-9', text: 'BUDGET-NEW' })
		const before = s.calls()
		await s.say('And now?')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.calls()).toBe(before + 1)
		expect(s.sent()).not.toContain('BUDGET-OLD')
		expect(s.sent().split('The source changed since it was read').length - 1).toBe(2)
		// The person's own words stay.
		expect(s.sent()).toContain('Read the plan')
	}))

	it('changed: reading again gives the new text', () => run(async (s) => {
		await s.read()
		Object.assign(s.file, { revision: 'etag-9', text: 'BUDGET-NEW' })
		s.host.offerSelection(await s.host.selection.select(2))
		await s.say('Read it again', [{ toolCalls: [{ id: 'read-2', name: 'nc_read_file', arguments: {} }] }], true)
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.sent()).toContain('BUDGET-NEW')
		expect(s.sent()).not.toContain('BUDGET-OLD')
	}))

	it('after the agent\'s own change of the file, the chat goes on', () => run(async (s) => {
		await s.read()
		const work = s.say('Shorten it', [{ toolCalls: [{ id: 'write-1', name: 'nc_update_text_file', arguments: { content: 'BUDGET-WRITTEN', expectedEtag: 'etag-1' } }] }], true)
		let part: ApprovalPart | undefined
		await until(() => {
			part = s.host.chat.turns.flatMap((turn) => [...turn.parts]).find((p) => p instanceof ApprovalPart) as ApprovalPart | undefined
			expect(part?.isPending).toBe(true)
		}, { chat: s.host.chat })
		await s.host.approve(part!)
		await work
		expect(s.files.commit).toHaveBeenCalled()
		expect(s.host.chat.error ?? '').toBe('')
		const before = s.calls()
		await s.say('Thanks. What is left to do?')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.calls()).toBe(before + 1)
		expect(s.sent()).not.toContain('BUDGET-OLD')
	}))
})

describe('the note on what changed since it was read', () => {
	const NOTE = '[Note from the app: something you read in Nextcloud Files has changed since. What you said about it earlier may be out of date. Call nc_read_file again before you answer about it.]'

	it('a changed file: the question starts with the time and the note, in the request only', () => run(async (s) => {
		await s.read()
		Object.assign(s.file, { revision: 'etag-9', text: 'BUDGET-NEW' })
		await s.say('And now?')
		const parts = s.question()
		expect(parts[0]).toMatch(/^The person's time zone is /)
		expect(parts[1]).toBe(NOTE)
		expect(parts.slice(2).join('')).toContain('And now?')
		// The person's own chat stays as it is.
		expect(s.host.chat.turns.map((turn) => turn.userText).join('')).not.toContain('Note from the app')
	}))

	it('nothing changed: no note', () => run(async (s) => {
		await s.read()
		await s.say('And now?')
		expect(s.question().join('')).not.toContain('Note from the app')
	}))

	it('read again in the same answer: the next request of that answer has no note', () => run(async (s) => {
		await s.read()
		Object.assign(s.file, { revision: 'etag-9', text: 'BUDGET-NEW' })
		await s.say('And now?', [{ toolCalls: [{ id: 'read-2', name: 'nc_read_file', arguments: { resource_id: 'nextcloud:files:2' } }] }])
		expect(s.question(-2)).toContain(NOTE)
		expect(s.question().join('')).not.toContain('Note from the app')
		expect(s.sent()).toContain('BUDGET-NEW')
	}))

	it('deleted: the note says so and does not ask to read it again', () => run(async (s) => {
		await s.read()
		s.refuse(410, 'The file was deleted.')
		await s.say('And now?')
		expect(s.question()[1]).toBe('[Note from the app: a file you read in Nextcloud Files was deleted. What you said about it earlier may be out of date.]')
		expect(s.question().join('')).not.toContain('nc_read_file')
	}))
})

describe('a deleted file does not lock the chat', () => {
	it('in the trash: the next question is answered without its earlier text, also in later turns', () => run(async (s) => {
		await s.read()
		s.refuse(410, 'The file was deleted.')
		const before = s.calls()
		await s.say('And now?')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.calls()).toBe(before + 1)
		expect(s.sent()).not.toContain('BUDGET-OLD')
		expect(s.sent().split('The source changed since it was read').length - 1).toBe(2)
		const asked = s.checks.length
		await s.say('Anything else?')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.sent()).not.toContain('BUDGET-OLD')
		// A deleted file is asked for again: it may be back.
		expect(s.checks.slice(asked)).toContain('nextcloud:files:2')
	}))

	it('back, but out of reach now: the chat is refused as for any lost source', () => run(async (s) => {
		await s.read()
		s.refuse(410, 'The file was deleted.')
		await s.say('And now?')
		s.refuse(403, 'The source is unavailable in the configured agent scope.')
		const before = s.calls()
		await expect(s.say('After the restore?')).rejects.toThrow(REFUSAL_TEXT.access)
		expect(s.calls()).toBe(before)
	}))

	it('back, but protected now: the chat is refused by the rules', () => run(async (s) => {
		await s.read()
		s.refuse(410, 'The file was deleted.')
		await s.say('And now?')
		s.restore('protected')
		const before = s.calls()
		// Refused at the start of the send or just before its request: nothing goes out, and the reason shows.
		const refused = await s.say('After the restore?').then(() => s.host.refusal, (error: Error) => error.message)
		expect(refused).toBe(REFUSAL_TEXT.policy)
		expect(s.calls()).toBe(before)
	}))

	it('deleted while the model answers: a change of another file still asks for approval', () => run(async (s) => {
		await s.read()
		s.host.offerSelection(await s.host.selection.select(3))
		// The first file goes to the trash between the model's request and its change of the second file.
		s.onModel(() => s.refuse(410, 'The file was deleted.'))
		const work = s.say('Shorten the other file', [{ toolCalls: [{ id: 'write-2', name: 'nc_update_text_file', arguments: { content: 'OTHER-WRITTEN', expectedEtag: 'etag-1' } }] }], true)
		let part: ApprovalPart | undefined
		await until(() => {
			part = s.host.chat.turns.flatMap((turn) => [...turn.parts]).find((p) => p instanceof ApprovalPart) as ApprovalPart | undefined
			expect(part?.isPending).toBe(true)
		}, { chat: s.host.chat })
		await s.host.approve(part!)
		await work
		expect(s.files.commit).toHaveBeenCalled()
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.sent()).not.toContain('BUDGET-OLD')
	}))

	it('deleted since an earlier question: a change of another file in the person\'s own folder still asks for approval', () => run(async (s) => {
		await s.read()
		s.refuse(410, 'The file was deleted.')
		await s.say('Next question')
		expect(s.host.chat.error ?? '').toBe('')
		s.host.offerSelection(await s.host.selection.select(3))
		const work = s.say('Shorten the other file', [{ toolCalls: [{ id: 'write-2', name: 'nc_update_text_file', arguments: { content: 'OTHER-WRITTEN', expectedEtag: 'etag-1' } }] }], true)
		let part: ApprovalPart | undefined
		await until(() => {
			part = s.host.chat.turns.flatMap((turn) => [...turn.parts]).find((p) => p instanceof ApprovalPart) as ApprovalPart | undefined
			expect(part?.isPending).toBe(true)
		}, { chat: s.host.chat })
		await s.host.approve(part!)
		await work
		expect(s.files.commit).toHaveBeenCalled()
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.sent()).not.toContain('BUDGET-OLD')
	}))

	it('its shares were read: the next question is answered without them', () => run(async (s) => {
		s.host.offerSelection(await s.host.selection.select(2))
		await s.say('Who has it?', [{ toolCalls: [{ id: 'shares-1', name: 'nc_files_shares_read', arguments: { resource_id: 'nextcloud:files:2' } }] }], true)
		expect(s.sent()).toContain('SHARED-WITH-BOB')
		s.refuse(410, 'The file was deleted.')
		const before = s.calls()
		await s.say('Next question')
		expect(s.calls()).toBe(before + 1)
		expect(s.host.refusal).toBe('')
		expect(s.sent()).not.toContain('SHARED-WITH-BOB')
		expect(s.sent()).not.toContain('BUDGET-OLD')
	}, { shares: true }))

	it('its shares were read, and only their check fails now: the chat is refused as for any lost source', () => run(async (s) => {
		s.host.offerSelection(await s.host.selection.select(2))
		await s.say('Who has it?', [{ toolCalls: [{ id: 'shares-1', name: 'nc_files_shares_read', arguments: { resource_id: 'nextcloud:files:2' } }] }], true)
		// The file is still there; the person may no longer see who has it.
		s.refuse(404, 'The source is unavailable in the configured agent scope.', 'nextcloud:files:2', 'shares')
		const before = s.calls()
		await expect(s.say('Next question')).rejects.toThrow(REFUSAL_TEXT.access)
		expect(s.calls()).toBe(before)
	}, { shares: true }))

	/** Asks the model for a change of the other file, and waits for its card. */
	const cardForTheOther = async (s: ReturnType<typeof setup>) => {
		s.host.offerSelection(await s.host.selection.select(3))
		const work = s.say('Shorten the other file', [{ toolCalls: [{ id: 'write-2', name: 'nc_update_text_file', arguments: { content: 'OTHER-WRITTEN', expectedEtag: 'etag-1' } }] }], true)
		let part: ApprovalPart | undefined
		await until(() => {
			part = s.host.chat.turns.flatMap((turn) => [...turn.parts]).find((p) => p instanceof ApprovalPart) as ApprovalPart | undefined
			expect(part?.isPending).toBe(true)
		}, { chat: s.host.chat })
		return { part: part!, work }
	}

	it.each([['its text', false], ['its shares', true]])('deleted while the card for a shared place waits (%s read): nothing is written', (_name, shares) => run(async (s) => {
		s.host.offerSelection(await s.host.selection.select(2))
		const read = shares ? { id: 'shares-1', name: 'nc_files_shares_read', arguments: { resource_id: 'nextcloud:files:2' } } : { id: 'read-1', name: 'nc_read_file', arguments: {} }
		await s.say('Read the plan', [{ toolCalls: [read] }], true)
		s.share()
		const { part, work } = await cardForTheOther(s)
		s.refuse(410, 'The file was deleted.')
		await s.host.approve(part)
		await work.catch(() => {})
		expect(s.files.commit).not.toHaveBeenCalled()
		expect(s.files.cancelProposal).toHaveBeenCalledWith('update-1')
	}, { shares, shared: true }))

	it('the place is shared while its card waits: nothing is written', () => run(async (s) => {
		await s.read()
		const { part, work } = await cardForTheOther(s)
		s.share()
		await s.host.approve(part)
		await work.catch(() => {})
		expect(s.files.commit).not.toHaveBeenCalled()
	}))

	it('unchanged while the card for a shared place waits: the change is written', () => run(async (s) => {
		await s.read()
		s.share()
		const { part, work } = await cardForTheOther(s)
		await s.host.approve(part)
		await work
		expect(s.files.commit).toHaveBeenCalled()
	}, { shared: true }))

	it('lost access: the chat is refused as before, as the server cannot tell it from a deleted file', () => run(async (s) => {
		await s.read()
		s.refuse(404, 'The source is unavailable in the configured agent scope.')
		const before = s.calls()
		// The refusal says why, and that a new chat helps.
		await expect(s.say('And now?')).rejects.toThrow(REFUSAL_TEXT.access)
		expect(s.calls()).toBe(before)
		expect(s.host.refusal).toBe('')
	}))

	it('lost access during an answer: the answer stops with the reason, not with "Something went wrong"', () => run(async (s) => {
		await s.read()
		s.onModel(() => s.refuse(404, 'The source is unavailable in the configured agent scope.'))
		const before = s.calls()
		await s.say('Read it once more', [{ toolCalls: [{ id: 'read-2', name: 'nc_read_file', arguments: { resource_id: 'nextcloud:files:2' } }] }])
		expect(s.calls()).toBe(before + 1)
		const turn = s.host.chat.turns.at(-1)!
		expect(turn.state).toBe('stopped')
		expect(turn.errorMessage ?? '').not.toContain('Something went wrong')
		expect(s.host.refusal).toBe(REFUSAL_TEXT.access)
		// The next message starts fresh: it is refused at its start, with the same words, and the line goes.
		await expect(s.say('And now?')).rejects.toThrow(REFUSAL_TEXT.access)
		expect(s.host.refusal).toBe('')
	}))

	it.each([
		['the share was removed, or its owner deleted the file', 404, 'The source is unavailable in the configured agent scope.'],
		['download was turned off', 403, 'This file is shared with you without download permission. The agent can see its name and details, not its contents.'],
	])('%s: the chat stops with the reason in the person\'s language', (_name, status, message) => run(async (s) => {
		await s.read()
		s.refuse(status, message)
		await expect(s.say('And now?')).rejects.toThrow(REFUSAL_TEXT.access)
		// During an answer too, and not with "Something went wrong".
		const t = setup()
		try {
			await t.host.signIn('alice', 'test')
			await t.read()
			t.onModel(() => t.refuse(status, message))
			await t.say('Read it once more', [{ toolCalls: [{ id: 'read-2', name: 'nc_read_file', arguments: { resource_id: 'nextcloud:files:2' } }] }])
			expect(t.host.chat.turns.at(-1)!.state).toBe('stopped')
			expect(t.host.chat.turns.at(-1)!.errorMessage ?? '').not.toContain('Something went wrong')
			expect(t.host.refusal).toBe(REFUSAL_TEXT.access)
		} finally { t.host.stop(); await t.host.dispose() }
	}))

	it('the panel shows the reason above the composer, and a new chat clears it', () => run(async (s) => {
		const root = document.createElement('div')
		document.body.append(root)
		const app = createApp(AgentChat, { host: markRaw(s.host) })
		app.mount(root)
		try {
			await s.read()
			s.onModel(() => s.refuse(404, 'The source is unavailable in the configured agent scope.'))
			await s.say('Read it once more', [{ toolCalls: [{ id: 'read-2', name: 'nc_read_file', arguments: { resource_id: 'nextcloud:files:2' } }] }])
			await nextTick()
			const line = root.querySelector('.fadenstack-refusal')
			expect(line?.getAttribute('role')).toBe('alert')
			expect(line?.textContent?.trim()).toBe(REFUSAL_TEXT.access)
			expect(root.textContent).not.toContain('Something went wrong')
			s.host.chat.newChat()
			await nextTick()
			expect(root.querySelector('.fadenstack-refusal')).toBeNull()
		} finally { app.unmount(); root.remove() }
	}))
})

describe('the included file in the request', () => {
	const fence = '<<untrusted-files 0123456789abcdef>> untrusted: Nextcloud Files.\nBUDGET-OLD\n<<end untrusted-files 0123456789abcdef>>'
	const marker = '<<untrusted-files 0123456789abcdef>>'
	const request = (content: unknown) => JSON.stringify({ messages: [{ role: 'user', content }] })
	const content = (body: string) => (JSON.parse(withoutChanged(body, [marker]) as string) as { messages: { content: unknown }[] }).messages[0]!.content

	it('replaces the fenced text of the file and keeps the person\'s words', () => {
		expect(content(request(`<attachment title="plan.md">\n${fence}\n</attachment>\n\nRead the plan`)))
			.toBe(`<attachment title="plan.md">\n${CHANGED_RESULT}\n</attachment>\n\nRead the plan`)
		expect(content(request([{ type: 'text', text: `<attachment title="plan.md">\n${fence}\n</attachment>\n\nRead it` }])))
			.toEqual([{ type: 'text', text: `<attachment title="plan.md">\n${CHANGED_RESULT}\n</attachment>\n\nRead it` }])
	})

	it('replaces a cut fence up to the end of its attachment block', () => {
		expect(content(request(`<attachment title="plan.md">\n${marker} BUDGET-OL\n</attachment>\n\nRead the plan`)))
			.toBe(`<attachment title="plan.md">\n${CHANGED_RESULT}\n</attachment>\n\nRead the plan`)
	})

	it('leaves the marker alone in the person\'s own words', () => {
		const body = request(`They wrote ${marker} here`)
		expect(withoutChanged(body, [marker])).toBe(body)
	})
})

describe('an older chat that opens while a message is on its way', () => {
	it.each([['an existing chat', true], ['a new chat', false]])('sent from %s: the send does not start, nothing goes out, and the older chat keeps its sources', (_name, existing) => run(async (s) => {
		await s.read()
		const first = s.host.chat.currentSessionId!
		s.host.chat.newChat()
		if (existing) {
			await s.say('Hello')
		}
		s.refuse(404, 'The source is unavailable in the configured agent scope.')
		const opening = openLater(s.host, first)
		const before = s.calls()
		// While a chat opens, the SDK's chat sends nothing (0.3.4): the message stays in the composer, no check starts.
		const release = s.check.hold()
		await s.say('Go on')
		expect([s.check.started, s.host.chat.isBusy, s.host.chat.canSend]).toEqual([false, false, false])
		release()
		opening.release()
		await opening.done
		expect(s.host.chat.currentSessionId).toBe(first)
		expect(s.calls()).toBe(before)
		expect(s.host.refusal).toBe('')
		await expect(s.say('And now?')).rejects.toThrow(REFUSAL_TEXT.access)
		expect(s.calls()).toBe(before)
	}))

	it('still stops a request whose chat is no longer the open one, as a second lock: nothing goes out, and the panel says so', () => run(async (s) => {
		await s.read()
		const first = s.host.chat.currentSessionId!
		s.host.chat.newChat()
		await s.say('Hello')
		const release = s.check.hold()
		const before = s.calls()
		const sending = s.say('Go on').catch(() => {})
		await until(() => expect(s.check.started).toBe(true))
		// The SDK's chat no longer lets another chat open during a send; were it to happen, the request must not go out.
		vi.spyOn(s.host.chat, 'currentSessionId', 'get').mockReturnValue(first)
		release()
		await sending
		expect(s.calls()).toBe(before)
		expect(s.host.refusal).toBe(REFUSAL_TEXT.switched)
	}))
})

describe('another chat opens and the chat of the send opens again while the message is on its way', () => {
	it('the request of the other chat does not go out', () => run(async (s) => {
		await s.read()
		const older = s.host.chat.currentSessionId!
		s.host.chat.newChat()
		await s.say('Hello')
		const mine = s.host.chat.currentSessionId!
		// Both openings wait for the server: the older chat opens during the send's own check, and the chat of the send
		// opens again at the check right before the request.
		const open = s.host.agent.openSession.bind(s.host.agent)
		const answers = new Map<string, () => void>()
		vi.spyOn(s.host.agent, 'openSession').mockImplementation(async (id: string) => {
			await new Promise<void>((resolve) => answers.set(id, resolve))
			return open(id)
		})
		const openings = [s.host.chat.openSession(older), s.host.chat.openSession(mine)]
		const steps = [older, mine]
		s.files.assertIdentity = async () => {
			const id = steps.shift()
			if (id) {
				answers.get(id)!()
				await openings[id === older ? 0 : 1]
			}
		}
		const before = s.calls()
		// While a chat opens, the SDK's chat sends nothing (0.3.4): no check starts, and the chat picked last opens.
		await s.say('Go on')
		expect(steps).toEqual([older, mine])
		answers.get(older)!()
		answers.get(mine)!()
		await Promise.all(openings)
		expect(s.host.chat.currentSessionId).toBe(mine)
		expect(s.calls()).toBe(before)
		expect(JSON.stringify(s.gateway.modelCalls.slice(before))).not.toContain('BUDGET-OLD')
		expect(s.host.refusal).toBe('')
	}))
})

describe('a chat opened again', () => {
	const ends: EarlyEnd[] = ['a request that is lost at once', 'Stop at once', 'a connection error of the workflow view']

	it.each(ends)('%s in the chat that read the file: both chats keep their own sources', (end) => run(async (s) => {
		await s.read()
		const first = s.host.chat.currentSessionId!
		s.host.chat.newChat()
		await s.say('Hello')
		const second = s.host.chat.currentSessionId!
		await s.host.chat.openSession(first)
		await s.check.endEarly(s.host, 'And now?', end)
		s.refuse(404, 'The source is unavailable in the configured agent scope.')
		const before = s.calls()
		await expect(s.say('And now, please?')).rejects.toThrow(REFUSAL_TEXT.access)
		expect(s.calls()).toBe(before)
		await s.host.chat.openSession(second)
		await s.say('And here?')
		expect(s.calls()).toBe(before + 1)
	}))

	it.each(ends)('%s in the other chat: both chats keep their own sources', (end) => run(async (s) => {
		await s.read()
		const first = s.host.chat.currentSessionId!
		s.host.chat.newChat()
		await s.say('Hello')
		const second = s.host.chat.currentSessionId!
		await s.host.chat.openSession(first)
		await s.say('Still there?')
		await s.host.chat.openSession(second)
		await s.check.endEarly(s.host, 'And now?', end)
		s.refuse(404, 'The source is unavailable in the configured agent scope.')
		const before = s.calls()
		await s.say('And here?')
		expect(s.calls()).toBe(before + 1)
		await s.host.chat.openSession(first)
		await expect(s.say('And now, please?')).rejects.toThrow(REFUSAL_TEXT.access)
		expect(s.calls()).toBe(before + 1)
	}))
})

describe('a search or a listing counts with the version it came with', () => {
	const call = (name: string, args: Record<string, unknown> = {}) => [{ toolCalls: [{ id: 'found-1', name, arguments: args }] }]

	/** The next content search runs in the text of the files, not in the search index. */
	const inTheText = (s: ReturnType<typeof setup>) => {
		const content = s.files.searchTransport.content
		content.mockImplementationOnce(async () => ({ ...await content.getMockImplementation()!(), provider: 'nextcloud-bounded-text' }))
	}

	it('content search in the text of the files: the file changes right after the answer', () => run(async (s) => {
		inTheText(s)
		s.changeAfterAnswer('content')
		await s.say('Search', call('nc_search_content', { query: 'budget' }))
		expect(s.sent()).toContain('EXCERPT BUDGET-OLD')
		await s.say('Next question')
		expect(s.sent()).not.toContain('BUDGET-OLD')
		expect(s.sent()).toContain(CHANGED_RESULT)
	}))

	it('content search in the text of the files: unchanged, the excerpt stays', () => run(async (s) => {
		inTheText(s)
		await s.say('Search', call('nc_search_content', { query: 'budget' }))
		await s.say('Next question')
		expect(s.sent()).toContain('EXCERPT BUDGET-OLD')
	}))

	// The search index may hold an older text of the file than its current version, so its excerpt is left out. The file
	// may be unchanged, so neither the result nor the note says it changed.
	it('content search in the index: the excerpt is left out from the next question on, and the note says why', () => run(async (s) => {
		await s.say('Search', call('nc_search_content', { query: 'budget' }))
		expect(s.sent()).toContain('EXCERPT BUDGET-OLD')
		await s.say('Next question')
		expect(s.sent()).not.toContain('EXCERPT BUDGET-OLD')
		expect(s.toolResults()).toContain(JSON.stringify(EXCERPT_RESULT).slice(1, -1))
		expect(s.question()).toContain(EXCERPT_NOTE)
		expect(s.sent()).not.toMatch(/changed since/)
	}))

	it('content search in the index, and the file changed: the note says it changed, once', () => run(async (s) => {
		await s.read()
		await s.say('Search', call('nc_search_content', { query: 'budget' }))
		s.file.revision = 'etag-2'
		await s.say('Next question')
		expect(s.question().filter((text) => text?.startsWith('[Note from the app'))).toEqual(['[Note from the app: something you read in Nextcloud Files has changed since. What you said about it earlier may be out of date. Call nc_read_file again before you answer about it.]'])
	}))

	it('file name search: the file changes right after the answer', () => run(async (s) => {
		s.changeAfterAnswer('resolve')
		await s.say('Find the plan', call('nc_search_files', { query: 'plan' }))
		expect(s.sent()).toContain('etag-1')
		await s.say('Next question')
		expect(s.sent()).not.toContain('etag-1')
		expect(s.sent()).toContain(CHANGED_RESULT)
	}))

	it('folder list: the file changes right after the answer', () => run(async (s) => {
		s.host.offerSelection(await s.host.selection.select(2))
		s.changeAfterAnswer('list')
		await s.say('What else is in the folder?', call('nc_list_folder'), true)
		expect(s.sent()).toMatch(/files.{0,8}:\[\{.{0,8}id.{0,8}:2/)
		await s.say('Next question')
		expect(s.sent()).not.toContain('etag-1')
	}))
})

describe('the included file\'s details', () => {
	const which = () => [{ toolCalls: [{ id: 'which-1', name: 'nc_get_selected_file', arguments: {} }] }]

	it('renamed later: its old name is left out from the next question on', () => run(async (s) => {
		s.host.offerSelection(await s.host.selection.select(2))
		await s.say('Which file is this?', which(), true)
		expect(s.toolResults()).toContain('plan.md')
		s.rename('renamed.md')
		await s.say('Next question')
		expect(s.toolResults()).not.toContain('plan.md')
		expect(s.toolResults()).toContain(CHANGED_RESULT)
	}))

	it('unchanged: its details stay', () => run(async (s) => {
		s.host.offerSelection(await s.host.selection.select(2))
		await s.say('Which file is this?', which(), true)
		await s.say('Next question')
		expect(s.toolResults()).toContain('plan.md')
	}))
})

// A file name search and a folder list give names and details. A file the agent may list but not read, such as one shared
// without download permission, is listed, and the chat goes on. A file whose class the rules do not allow is left out by
// the server. Its text stays refused, and a file whose text was read is checked as read. OWASP ASVS 5.0 V8.2.2.
describe('files the agent may list but not read', () => {
	const call = (name: string, args: Record<string, unknown> = {}) => [{ toolCalls: [{ id: 'found-1', name, arguments: args }] }]
	const DOWNLOAD_OFF = 'This file is shared with you without download permission. The agent can see its name and details, not its contents.'
	const search = () => call('nc_search_files', { query: 'plan' })
	const list = async (s: ReturnType<typeof setup>) => {
		s.host.offerSelection(await s.host.selection.select(2))
		await s.say('What is in the folder?', call('nc_list_folder'), true)
	}
	const lock = (s: ReturnType<typeof setup>, id = 3) => s.refuse(403, DOWNLOAD_OFF, `nextcloud:files:${id}`, 'read')
	// Refused at the start of the send or just before its request: nothing goes out, and the reason shows.
	const refusedNext = async (s: ReturnType<typeof setup>) => {
		const before = s.calls()
		const refused = await s.say('Next question').then(() => s.host.refusal, (error: Error) => error.message)
		expect(s.calls()).toBe(before)
		return refused
	}

	for (const [what, ask] of [['search', (s: ReturnType<typeof setup>) => s.say('Find the plan', search())], ['list', list]] as const) {
		it(`${what}: only a file without download permission is listed, and the next question is answered`, () => run(async (s) => {
			lock(s)
			await ask(s)
			expect(s.host.chat.error ?? '').toBe('')
			expect(s.toolResults()).toContain('other.md')
			await s.say('Next question')
			expect(s.host.chat.error ?? '').toBe('')
			expect(s.toolResults()).toContain('other.md')
		}, { hits: [3] }))

		it(`${what}: a file without download permission and another are both listed`, () => run(async (s) => {
			lock(s)
			await ask(s)
			await s.say('Next question')
			expect(s.host.chat.error ?? '').toBe('')
			expect(s.toolResults()).toContain('other.md')
			expect(s.toolResults()).toContain('plan.md')
		}, { hits: [2, 3] }))

		it(`${what}: only a file whose class is not allowed: it is left out, and the answer says it is partial`, () => run(async (s) => {
			s.leaveOut(3)
			await ask(s)
			expect(s.host.chat.error ?? '').toBe('')
			expect(s.toolResults()).not.toContain('other.md')
			expect(s.toolResults()).toMatch(/partial.{0,4}:true/)
			await s.say('Next question')
			expect(s.host.chat.error ?? '').toBe('')
		}, { hits: [3] }))

		it(`${what}: a file whose class is not allowed and another: only the other is listed`, () => run(async (s) => {
			s.leaveOut(3)
			await ask(s)
			await s.say('Next question')
			expect(s.host.chat.error ?? '').toBe('')
			expect(s.toolResults()).toContain('plan.md')
			expect(s.toolResults()).not.toContain('other.md')
			expect(s.toolResults()).toMatch(/partial.{0,4}:true/)
		}, { hits: [2, 3] }))
	}

	// The folder overview gives names and details as well.
	const overview = async (s: ReturnType<typeof setup>) => {
		s.host.offerSelection(await s.host.selection.select(1))
		await s.say('What is in the folder Plans?', call('nc_files_organize_read'), true)
	}

	it('folder overview: only a file without download permission is listed, and the next question is answered', () => run(async (s) => {
		lock(s)
		await overview(s)
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.toolResults()).toContain('other.md')
		await s.say('Next question')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.toolResults()).toContain('other.md')
	}, { shares: true, hits: [3] }))

	it('folder overview: a file without download permission and another are both listed', () => run(async (s) => {
		lock(s)
		await overview(s)
		await s.say('Next question')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.toolResults()).toContain('other.md')
		expect(s.toolResults()).toContain('plan.md')
	}, { shares: true, hits: [2, 3] }))

	it('reading a listed file without download permission stays refused, with its message', () => run(async (s) => {
		lock(s)
		await s.say('Find the plan', search())
		await s.say('Read it', call('nc_read_file', { resource_id: 'nextcloud:files:3' }))
		expect(s.sent()).toContain(DOWNLOAD_OFF)
		expect(s.sent()).not.toContain('OTHER-TEXT')
	}, { hits: [3] }))

	it('download turned off after the text was read: the next question is refused', () => run(async (s) => {
		await s.read()
		lock(s, 2)
		expect(await refusedNext(s)).toBe(REFUSAL_TEXT.access)
	}))

	it('found by name, then read: turning download off later refuses the next question', () => run(async (s) => {
		await s.say('Find the plan', search())
		await s.say('Read it', call('nc_read_file', { resource_id: 'nextcloud:files:2' }))
		expect(s.sent()).toContain('BUDGET-OLD')
		lock(s, 2)
		expect(await refusedNext(s)).toBe(REFUSAL_TEXT.access)
	}))

	it('read, then found by name: turning download off later refuses the next question', () => run(async (s) => {
		await s.read()
		await s.say('Find the plan', search())
		lock(s, 2)
		expect(await refusedNext(s)).toBe(REFUSAL_TEXT.access)
	}))

	it('a search excerpt counts as read: turning download off later refuses the next question', () => run(async (s) => {
		await s.say('Search', call('nc_search_content', { query: 'budget' }))
		lock(s, 2)
		expect(await refusedNext(s)).toBe(REFUSAL_TEXT.access)
	}))

	it('a listed file whose share was taken away refuses the next question', () => run(async (s) => {
		await s.say('Find the plan', search())
		s.refuse(404, 'The file is unavailable or you do not have permission.', 'nextcloud:files:3')
		expect(await refusedNext(s)).toBe(REFUSAL_TEXT.access)
	}, { hits: [3] }))
})
