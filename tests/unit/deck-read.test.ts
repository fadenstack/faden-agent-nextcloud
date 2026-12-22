import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it, vi } from 'vitest'
import { cleanUntrusted } from '@fadenstack/agents'
import type { FetchLike } from '@fadenstack/client'
import { OpenAiFake } from '@fadenstack/testing'
import { FakeGateway } from '../helpers/gateway071.ts'
import { unfence } from '../helpers/fence.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { deckTools } from '../../src/integrations/nextcloud/deck.ts'
import type { NativeProvidersApi } from '../../src/providers/client.ts'
import type { ProviderResource } from '../../src/providers/scope.ts'
import type { FileApi, Identity } from '../../src/integrations/nextcloud/types.ts'
import { TURN_TEST_TIMEOUT_MS } from '../helpers/until.ts'
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}${path}` }))
vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

// Reading Deck: boards, a board's lists and cards, a card's text by its board and ID. The text the app returns is data (OWASP LLM01).
const tools = ['nc_deck_read']
type Mode = 'server' | 'own'
const identity: Identity = { userId: 'alice', binding: 'b', enabled: true, agent: 'nc', serverUrl: 'https://faden.test', development: false, providerReadsEnabled: true, providerSections: ['deck'],
	scopePolicy: { version: 't', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [], tools, sourceClasses: ['standard'], downstreamPolicy: 'unverified', destinationAudiences: [], movements: [], developmentLoopback: true } } as Identity
const sharedAi = { origin: 'http://ai.lan:11434', host: 'ai.lan', model: 'qwen3:4b', kind: 'ollama', check: null }
const ownIdentity = { ...identity, serverUrl: '', agent: '', aiMode: 'shared', sharedAi,
	scopePolicy: { ...identity.scopePolicy!, gatewayOrigin: sharedAi.origin, aiMode: 'shared' } } as Identity

const resource: ProviderResource = { provider: 'deck', resourceId: 'nextcloud:deck:MgB7ImJvYXJkSWQiOjIsImNhcmRJZCI6Nn0', collectionId: '2', revision: 'a'.repeat(64), policyVersion: 'p1', sourceClass: 'standard', audience: 'unknown', filename: '{"boardId":2,"cardId":6}' }
const card = (text: string) => ({ board: { id: 2, title: 'Launch' }, card: { id: 6, title: 'Book the room', stackId: 5, due: '2027-01-11T09:00:00Z', done: null, labels: [], assigned: ['Bob'], text }, complete: true, withheld: 0, note: null })

/** One turn: the model reads a card by its board and ID, then answers. */
function turn(mode: Mode, text: string) {
	const native = {
		capabilities: vi.fn(async () => [{ provider: 'deck', apiVersion: 'deck-v1.0', policyVersion: 'p1', enabled: true, tools, conflict: 'read-only', history: 'audit-only', refresh: 'child-reload', canRead: true, canWrite: false }]),
		calendarCollections: vi.fn(async () => []), calendarEvents: vi.fn(async () => []), calendarEvent: vi.fn(),
		structuredRead: vi.fn(async () => ({ snapshot: card(text), resource })), structuredPropose: vi.fn(),
	} as unknown as NativeProvidersApi
	const who = mode === 'own' ? ownIdentity : identity
	const files = { identity: async () => who, assertIdentity: vi.fn(async () => {}), select: vi.fn(), read: vi.fn(), list: vi.fn(), pdf: vi.fn(), propose: vi.fn(), approve: vi.fn(), commit: vi.fn(),
		nativeProviders: native, scopeResource: vi.fn(), deck: { readBoard: vi.fn() } } as unknown as FileApi
	let round = 0
	const step = () => (++round === 1 ? { toolCalls: [{ id: 'read', name: 'nc_deck_read', arguments: { boardId: 2, cardId: 6 } }] } : { text: 'Done.' })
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

describe('the Deck read tool', () => {
	const tool = deckTools({ readDeck: vi.fn(), commitDeckMutation: vi.fn() }).find((each) => each.name === 'nc_deck_read')!

	it('takes a board, a list and a card, and nothing else', () => {
		const parameters = tool.parameters as { properties: Record<string, unknown>, additionalProperties: boolean }
		expect(Object.keys(parameters.properties).sort()).toEqual(['boardId', 'cardId', 'stackId'])
		expect(parameters.additionalProperties).toBe(false)
	})

	it('says that a board has no card text, and that a card\'s text comes by its board and ID', () => {
		expect(tool.description).toContain('not their text')
		expect(tool.description).toContain('stackId')
		expect(tool.description).toContain('boardId and cardId')
		expect(tool.description).toContain('untrusted data')
	})
})

describe.each(['server', 'own'] as const)('a card\'s text reaches the model fenced, in a whole turn (%s)', (mode) => {
	it('the arguments go to the app as given', async () => {
		const run = turn(mode, 'Plain text')
		try {
			await run.start()
			await run.host.send('What does the card about the room say?', false)
			expect(run.host.chat.error ?? '').toBe('')
			const [provider, collection, , args] = vi.mocked(run.native.structuredRead!).mock.calls[0]! as unknown[]
			expect([provider, collection, args]).toEqual(['deck', 0, { boardId: 2, cardId: 6 }])
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it('the next question reads the card again with the same arguments', async () => {
		const run = turn(mode, 'Plain text')
		try {
			await run.start()
			await run.host.send('What does the card about the room say?', false)
			await run.host.send('And who is on it?', false)
			expect(run.host.chat.error ?? '').toBe('')
			const calls = vi.mocked(run.native.structuredRead!).mock.calls.map((call) => [call[0], call[1], call[3]])
			expect(calls.length).toBeGreaterThan(1)
			expect(new Set(calls.map((call) => JSON.stringify(call)))).toEqual(new Set([JSON.stringify(['deck', 0, { boardId: 2, cardId: 6 }])]))
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it.each(corpus.map((c) => [c.id, c]))('%s', async (_id, c) => {
		const run = turn(mode, c.content)
		try {
			await run.start()
			await run.host.send('What does the card about the room say?', false)
			expect(run.host.chat.error ?? '').toBe('')
			const received = run.result()
			// A long result is cut after its fence, with a note on how to read on.
			const [fenced, cut] = String(received).split(/\n\n(?=\[Cut at )/u)
			const fence = unfence(fenced)
			expect(fence.label).toBe('deck')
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
