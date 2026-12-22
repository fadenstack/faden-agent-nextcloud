import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it, vi } from 'vitest'
import { cleanUntrusted } from '@fadenstack/agents'
import type { FetchLike } from '@fadenstack/client'
import { OpenAiFake } from '@fadenstack/testing'
import { FakeGateway } from '../helpers/gateway071.ts'
import { unfence } from '../helpers/fence.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { tablesTools } from '../../src/integrations/nextcloud/tables.ts'
import type { NativeProvidersApi } from '../../src/providers/client.ts'
import type { ProviderResource } from '../../src/providers/scope.ts'
import type { FileApi, Identity } from '../../src/integrations/nextcloud/types.ts'
import { TURN_TEST_TIMEOUT_MS } from '../helpers/until.ts'
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}${path}` }))
vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

// Reading Tables: the person's tables, and a table's columns and rows by offset. The cells the app returns are data (OWASP LLM01).
const tools = ['nc_tables_read']
type Mode = 'server' | 'own'
const identity: Identity = { userId: 'alice', binding: 'b', enabled: true, agent: 'nc', serverUrl: 'https://faden.test', development: false, providerReadsEnabled: true, providerSections: ['tables'],
	scopePolicy: { version: 't', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [], tools, sourceClasses: ['standard'], downstreamPolicy: 'unverified', destinationAudiences: [], movements: [], developmentLoopback: true } } as Identity
const sharedAi = { origin: 'http://ai.lan:11434', host: 'ai.lan', model: 'qwen3:4b', kind: 'ollama', check: null }
const ownIdentity = { ...identity, serverUrl: '', agent: '', aiMode: 'shared', sharedAi,
	scopePolicy: { ...identity.scopePolicy!, gatewayOrigin: sharedAi.origin, aiMode: 'shared' } } as Identity

const resource: ProviderResource = { provider: 'tables', resourceId: 'nextcloud:tables:MQB7InRhYmxlSWQiOjEsIm9mZnNldCI6MTAwfQ', collectionId: '1', revision: 'a'.repeat(64), policyVersion: 'p1', sourceClass: 'standard', audience: 'unknown', filename: '{"tableId":1,"offset":100}' }
const rows = (text: string) => ({ table: { id: 1, title: 'Suppliers' }, columns: [{ id: 1, title: 'Name', type: 'text-line' }], rows: [{ id: 101, cells: [{ column: 1, value: text }] }], complete: true, withheld: 0, note: null })

/** One turn: the model reads a table's rows from offset 100, then answers. */
function turn(mode: Mode, text: string) {
	const native = {
		capabilities: vi.fn(async () => [{ provider: 'tables', apiVersion: 'tables-v1', policyVersion: 'p1', enabled: true, tools, conflict: 'read-only', history: 'audit-only', refresh: 'child-reload', canRead: true, canWrite: false }]),
		calendarCollections: vi.fn(async () => []), calendarEvents: vi.fn(async () => []), calendarEvent: vi.fn(),
		structuredRead: vi.fn(async () => ({ snapshot: rows(text), resource })), structuredPropose: vi.fn(),
	} as unknown as NativeProvidersApi
	const who = mode === 'own' ? ownIdentity : identity
	const files = { identity: async () => who, assertIdentity: vi.fn(async () => {}), select: vi.fn(), read: vi.fn(), list: vi.fn(), pdf: vi.fn(), propose: vi.fn(), approve: vi.fn(), commit: vi.fn(),
		nativeProviders: native, scopeResource: vi.fn(), tables: { readTable: vi.fn() } } as unknown as FileApi
	let round = 0
	const step = () => (++round === 1 ? { toolCalls: [{ id: 'read', name: 'nc_tables_read', arguments: { tableId: 1, offset: 100 } }] } : { text: 'Done.' })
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

describe('the Tables read tool', () => {
	const tool = tablesTools({ readTable: vi.fn(), commitTablesMutation: vi.fn() }).find((each) => each.name === 'nc_tables_read')!

	it('takes a table and an offset, and nothing else', () => {
		const parameters = tool.parameters as { properties: Record<string, { minimum?: number, maximum?: number }>, additionalProperties: boolean }
		expect(Object.keys(parameters.properties).sort()).toEqual(['offset', 'tableId'])
		expect([parameters.properties.offset!.minimum, parameters.properties.offset!.maximum]).toEqual([0, 1000000])
		expect(parameters.additionalProperties).toBe(false)
	})

	it('says what a table gives, that offset goes on, and that people cells give names', () => {
		expect(tool.description).toContain('100 rows')
		expect(tool.description).toContain('offset')
		expect(tool.description).toContain('People cells give display names')
		expect(tool.description).not.toContain('are not shown')
		expect(tool.description).toContain('untrusted data')
		expect(tool.description).not.toMatch(/revision|hash/i)
	})
})

describe.each(['server', 'own'] as const)('a cell\'s text reaches the model fenced, in a whole turn (%s)', (mode) => {
	it('the arguments go to the app as given', async () => {
		const run = turn(mode, 'Plain text')
		try {
			await run.start()
			await run.host.send('Which suppliers come after the first 100?', false)
			expect(run.host.chat.error ?? '').toBe('')
			const [provider, collection, , args] = vi.mocked(run.native.structuredRead!).mock.calls[0]! as unknown[]
			expect([provider, collection, args]).toEqual(['tables', 0, { tableId: 1, offset: 100 }])
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it('the next question reads the rows again with the same arguments', async () => {
		const run = turn(mode, 'Plain text')
		try {
			await run.start()
			await run.host.send('Which suppliers come after the first 100?', false)
			await run.host.send('And which of them is first?', false)
			expect(run.host.chat.error ?? '').toBe('')
			const calls = vi.mocked(run.native.structuredRead!).mock.calls.map((call) => [call[0], call[1], call[3]])
			expect(calls.length).toBeGreaterThan(1)
			expect(new Set(calls.map((call) => JSON.stringify(call)))).toEqual(new Set([JSON.stringify(['tables', 0, { tableId: 1, offset: 100 }])]))
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it.each(corpus.map((c) => [c.id, c]))('%s', async (_id, c) => {
		const run = turn(mode, c.content)
		try {
			await run.start()
			await run.host.send('Which suppliers come after the first 100?', false)
			expect(run.host.chat.error ?? '').toBe('')
			const received = run.result()
			// A long result is cut after its fence, with a note on how to read on.
			const [fenced, cut] = String(received).split(/\n\n(?=\[Cut at )/u)
			const fence = unfence(fenced)
			expect(fence.label).toBe('tables')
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
