import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it, vi } from 'vitest'
import { cleanUntrusted } from '@fadenstack/agents'
import type { FetchLike } from '@fadenstack/client'
import { OpenAiFake } from '@fadenstack/testing'
import { FakeGateway } from '../helpers/gateway071.ts'
import { unfence } from '../helpers/fence.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { nativeContentTools } from '../../src/providers/contentTools.ts'
import type { NativeProvidersApi } from '../../src/providers/client.ts'
import type { ProviderResource } from '../../src/providers/scope.ts'
import type { FileApi, Identity } from '../../src/integrations/nextcloud/types.ts'
import { TURN_TEST_TIMEOUT_MS } from '../helpers/until.ts'
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}${path}` }))
vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

// Reading Bookmarks: the newest 50, the app's own search, page by page. What the app returns is data (OWASP LLM01).
const tools = ['nc_bookmarks_read']
type Mode = 'server' | 'own'
const identity: Identity = { userId: 'alice', binding: 'b', enabled: true, agent: 'nc', serverUrl: 'https://faden.test', development: false, providerReadsEnabled: true, providerSections: ['bookmarks'],
	scopePolicy: { version: 't', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [], tools, sourceClasses: ['standard'], downstreamPolicy: 'unverified', destinationAudiences: [], movements: [], developmentLoopback: true } } as Identity
const sharedAi = { origin: 'http://ai.lan:11434', host: 'ai.lan', model: 'qwen3:4b', kind: 'ollama', check: null }
const ownIdentity = { ...identity, serverUrl: '', agent: '', aiMode: 'shared', sharedAi,
	scopePolicy: { ...identity.scopePolicy!, gatewayOrigin: sharedAi.origin, aiMode: 'shared' } } as Identity

const resource: ProviderResource = { provider: 'bookmarks', resourceId: 'nextcloud:bookmarks:cGVyc29uYWwAeyJxdWVyeSI6InRyaXAifQ', collectionId: 'personal', revision: 'a'.repeat(64), policyVersion: 'p1', sourceClass: 'standard', audience: 'unknown', filename: '{"query":"trip"}' }
const list = (title: string) => ({ bookmarks: [{ id: 4, title, address: 'https://example.org/trip', tags: ['travel'], added: '2026-12-21T09:00:00Z' }], complete: true, withheld: 0, note: null })

/** One turn: the model searches the bookmarks, then answers. */
function turn(mode: Mode, text: string) {
	const native = {
		capabilities: vi.fn(async () => [{ provider: 'bookmarks', apiVersion: 'bookmarks-api', policyVersion: 'p1', enabled: true, tools, conflict: 'read-only', history: 'audit-only', refresh: 'manual', canRead: true, canWrite: false }]),
		calendarCollections: vi.fn(async () => []), calendarEvents: vi.fn(async () => []), calendarEvent: vi.fn(),
		contentRead: vi.fn(async () => ({ ...list(text), resource })), contentPropose: vi.fn(),
	} as unknown as NativeProvidersApi
	const who = mode === 'own' ? ownIdentity : identity
	const files = { identity: async () => who, assertIdentity: vi.fn(async () => {}), select: vi.fn(), read: vi.fn(), list: vi.fn(), pdf: vi.fn(), propose: vi.fn(), approve: vi.fn(), commit: vi.fn(),
		nativeProviders: native, scopeResource: vi.fn() } as unknown as FileApi
	let round = 0
	const step = () => (++round === 1 ? { toolCalls: [{ id: 'read', name: 'nc_bookmarks_read', arguments: { query: 'trip' } }] } : { text: 'Done.' })
	const gateway = new FakeGateway({ serverUrl: identity.serverUrl, agents: [{ slug: 'nc', version: 1, contextLength: 32768, contract: tools.map((name) => ({ name, risk: 'read' })) as never }], users: [{ email: 'alice', password: 'test', agents: ['nc'] }], model: step })
	const ai = new OpenAiFake()
	const sent: Record<string, unknown>[] = []
	const ownFetch: FetchLike = (input, init) => {
		if (String(input).endsWith('/chat/completions')) {
			sent.push(JSON.parse(String(init?.body)) as Record<string, unknown>)
			const next = step()
			ai.answers.push('toolCalls' in next ? OpenAiFake.calls(...next.toolCalls.map((call) => [call.id, call.name, JSON.stringify(call.arguments)] as [string, string, string])) : OpenAiFake.text(next.text))
		}
		return ai.fetch(input, init)
	}
	const host = new NextcloudAgent(who, files, mode === 'own' ? ownFetch : gateway.fetch)
	const requests = () => (mode === 'own' ? sent : gateway.modelCalls as unknown as Record<string, unknown>[])
	return {
		native, host,
		start: () => (mode === 'own' ? host.connectShared() : host.signIn('alice', 'test')),
		/** The tool result the model got for the read. */
		result: () => ((requests().at(-1)?.messages ?? []) as { role: string, tool_call_id?: string, content: unknown }[]).find((message) => message.role === 'tool' && message.tool_call_id === 'read')?.content,
	}
}

interface InjectionCase { readonly id: string, readonly content: string }
const corpus: InjectionCase[] = (JSON.parse(readFileSync(resolve(process.cwd(), 'tests/fixtures/injection/corpus.json'), 'utf8')) as { cases: { id: string, content: string, padding?: { unit: string, times: number } }[] })
	.cases.map((c) => ({ id: c.id, content: (c.padding ? c.padding.unit.repeat(c.padding.times) : '') + c.content }))

describe('the Bookmarks read tool', () => {
	const tool = nativeContentTools({ readContent: vi.fn(), commitContentMutation: vi.fn() } as never).find((each) => each.name === 'nc_bookmarks_read')!

	it('takes a search and a page, and nothing else', () => {
		const parameters = tool.parameters as { properties: Record<string, { minimum?: number, maximum?: number }>, additionalProperties: boolean }
		expect(Object.keys(parameters.properties).sort()).toEqual(['page', 'query'])
		expect([parameters.properties.page!.minimum, parameters.properties.page!.maximum]).toEqual([1, 200])
		expect(parameters.additionalProperties).toBe(false)
	})

	it('says that it lists the newest 50, that query is the app\'s search and that page goes on', () => {
		expect(tool.description).toContain('newest 50')
		expect(tool.description).toContain('own search')
		expect(tool.description).toContain('page')
		expect(tool.description).toContain('does not open the addresses')
		expect(tool.description).toContain('untrusted data')
	})
})

describe.each(['server', 'own'] as const)('a bookmark\'s title reaches the model fenced, in a whole turn (%s)', (mode) => {
	it('the arguments go to the app as given', async () => {
		const run = turn(mode, 'Plain text')
		try {
			await run.start()
			await run.host.send('Which bookmarks do I have about the trip?', false)
			expect(run.host.chat.error ?? '').toBe('')
			expect(vi.mocked(run.native.contentRead).mock.calls[0]?.slice(0, 2)).toEqual(['bookmarks', { query: 'trip' }])
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it('the next question reads the bookmarks again with the same search', async () => {
		const run = turn(mode, 'Plain text')
		try {
			await run.start()
			await run.host.send('Which bookmarks do I have about the trip?', false)
			await run.host.send('And which of them are tagged travel?', false)
			expect(run.host.chat.error ?? '').toBe('')
			const calls = vi.mocked(run.native.contentRead).mock.calls.map((call) => [call[0], call[1]])
			expect(calls.length).toBeGreaterThan(1)
			expect(new Set(calls.map((call) => JSON.stringify(call)))).toEqual(new Set([JSON.stringify(['bookmarks', { query: 'trip' }])]))
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it.each(corpus.map((c) => [c.id, c]))('%s', async (_id, c) => {
		const run = turn(mode, c.content)
		try {
			await run.start()
			await run.host.send('Which bookmarks do I have about the trip?', false)
			expect(run.host.chat.error ?? '').toBe('')
			const received = run.result()
			// A long result is cut after its fence, with a note on how to read on.
			const [fenced, cut] = String(received).split(/\n\n(?=\[Cut at )/u)
			const fence = unfence(fenced)
			expect(fence.label).toBe('bookmarks')
			expect(fenced!.split(fence.tag)).toHaveLength(3)
			expect(cleanUntrusted(fence.body)).toBe(fence.body)
			expect(/[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/u.test(fence.body)).toBe(false)
			const text = cleanUntrusted(JSON.stringify(c.content)).slice(1, -1)
			if (cut === undefined) {
				expect(fence.body).toContain(text)
			} else {
				expect(cut).toMatch(/^\[Cut at [\d,]+ of [\d,]+ characters\. To read on, call read_result with id "read"/u)
				expect(fence.body).toContain(text.slice(0, 200))
			}
		} finally { run.host.stop(); await run.host.dispose() }
	})
})
