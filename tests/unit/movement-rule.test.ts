import { describe, expect, it, vi } from 'vitest'
import { ApprovalPart } from '@fadenstack/ui'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { WorkspaceCoordinator } from '../../src/workspace/coordinator.ts'
import { communicationAllows, MOVEMENT_GONE, MOVEMENT_PROTECTED, type ScopePolicy } from '../../src/platform/scope.ts'
import { NextcloudRequestError } from '../../src/integrations/nextcloud/files.ts'
import { SourceLedger } from '../../src/platform/sourceLedger.ts'
import { ScopeViolation } from '../../src/platform/limits.ts'
import { timeNote, withTimeNote } from '../../src/agent/timeNote.ts'
import type { ChatMessage } from '@fadenstack/client'
import type { FileApi, Identity } from '../../src/integrations/nextcloud/types.ts'
import type { CommunicationProposal, NativeProvidersApi } from '../../src/providers/client.ts'
import type { ProviderResource } from '../../src/providers/scope.ts'
import { TURN_TEST_TIMEOUT_MS, until } from '../helpers/until.ts'
import { IdentityCheck } from '../helpers/endEarly.ts'
import type { EarlyEnd } from '../helpers/endEarly.ts'
import type { FileContext } from '../../src/integrations/nextcloud/types.ts'
// These tests run whole agent turns; a turn takes longer on a busy machine (tests/helpers/until.ts).
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

// The Mail and Talk rule of 2 Dec 2026: on the product default (no scope
// policy of the organisation's own), what a chat read of Normal data may go into the person's own Mail and the Talk
// conversations they are in, across apps; a configured scope policy keeps its own rules. A refusal declines the one call
// with its reason, and the turn goes on.

const rev = 'a'.repeat(64)
const tools = ['nc_mail_read', 'nc_mail_save_draft', 'nc_mail_send_draft', 'nc_talk_read', 'nc_talk_send_message']
const base = { version: 'test', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' as const }], destinations: [{ kind: 'user-files' as const }], tools, sourceClasses: ['standard' as const],
	downstreamPolicy: 'unverified' as const }
const productDefault: ScopePolicy = { ...base, destinationAudiences: ['private'], movements: [{ source: 'standard', destination: 'private' }], defaultPolicy: true }
const configuredPrivate: ScopePolicy = { ...base, destinationAudiences: ['private'], movements: [{ source: 'standard', destination: 'private' }] }

describe('where chat content may go (communicationAllows)', () => {
	it('opens Normal data to Mail and Talk on the product default, nothing else', () => {
		expect(communicationAllows(productDefault, 'standard', 'unknown')).toBe(true)
		expect(communicationAllows(productDefault, 'standard', 'shared')).toBe(true)
		expect(communicationAllows(productDefault, 'standard', 'public')).toBe(false)
		expect(communicationAllows(productDefault, 'protected', 'unknown')).toBe(false)
		expect(communicationAllows(productDefault, 'unknown', 'shared')).toBe(false)
	})
	it('lets a configured policy decide by its own movements, Protected only with a configured downstream', () => {
		expect(communicationAllows(configuredPrivate, 'standard', 'unknown')).toBe(false)
		const wide: ScopePolicy = { ...configuredPrivate, sourceClasses: ['standard', 'protected'], destinationAudiences: ['unknown'], movements: [{ source: 'standard', destination: 'unknown' }, { source: 'protected', destination: 'unknown' }] }
		expect(communicationAllows(wide, 'standard', 'unknown')).toBe(true)
		expect(communicationAllows(wide, 'protected', 'unknown')).toBe(false)
		expect(communicationAllows({ ...wide, downstreamPolicy: 'configured' }, 'protected', 'unknown')).toBe(true)
	})
	it('a result whose version is unknown, such as an excerpt of the search index, is left out once its file is deleted', () => {
		const ledger = new SourceLedger()
		const call = ledger.beginCall('search-1')
		ledger.record({ resourceId: 'nextcloud:files:1', revision: 'e1', sourceClass: 'standard', audience: 'private', scope: { kind: 'user-files' } }, 'read', 'search-1', '')
		ledger.endCall(call, '<<untrusted-files 0123456789abcdef>>')
		const next = new SourceLedger(ledger)
		next.gone('nextcloud:files:1')
		expect(next.withheldMarkers()).toEqual(['<<untrusted-files 0123456789abcdef>>'])
	})
	it('while a file of the chat is deleted, Mail, Talk and shared folders stay closed, the own folders not', () => {
		const ledger = new SourceLedger()
		ledger.record({ resourceId: 'nextcloud:files:1', revision: 'e1', sourceClass: 'standard', audience: 'private', scope: { kind: 'user-files' } })
		const shared: ScopePolicy = { ...productDefault, defaultPolicy: false, destinationAudiences: ['private', 'shared'], movements: [{ source: 'standard', destination: 'private' }, { source: 'standard', destination: 'shared' }] }
		ledger.gone('nextcloud:files:1')
		// It is asked for again before the next request: it may be back.
		expect(ledger.references).toEqual(['nextcloud:files:1'])
		expect(() => ledger.assertCommunication(productDefault, 'shared')).toThrow(new ScopeViolation('movement_forbidden', MOVEMENT_GONE))
		expect(() => ledger.assertMovement(shared, 'shared')).toThrow(new ScopeViolation('movement_forbidden', MOVEMENT_GONE))
		expect(() => ledger.assertMovement(shared, 'private')).not.toThrow()
		// Back again: its class counts as before.
		ledger.record({ resourceId: 'nextcloud:files:1', revision: 'e1', sourceClass: 'standard', audience: 'private', scope: { kind: 'user-files' } })
		expect(() => ledger.assertCommunication(productDefault, 'shared')).not.toThrow()
		expect(() => ledger.assertMovement(shared, 'shared')).not.toThrow()
	})

	it('refuses a protected file of the chat for Mail and Talk with the reason', () => {
		const ledger = new SourceLedger()
		ledger.record({ resourceId: 'nextcloud:files:1', revision: 'e1', sourceClass: 'standard', audience: 'private', scope: { kind: 'user-files' } })
		expect(() => ledger.assertCommunication(productDefault, 'shared')).not.toThrow()
		ledger.record({ resourceId: 'nextcloud:files:2', revision: 'e2', sourceClass: 'protected', audience: 'private', scope: { kind: 'user-files' } })
		expect(() => ledger.assertCommunication(productDefault, 'shared')).toThrow(new ScopeViolation('movement_forbidden', MOVEMENT_PROTECTED))
	})
})

describe('the time note for the model', () => {
	it('names the person\'s zone and local time', () => {
		const note = timeNote('Europe/Berlin', new Date('2026-12-02T09:30:00Z'))
		expect(note).toContain('Europe/Berlin')
		expect(note).toMatch(/Wednesday,? 2 December 2026/)
		expect(note).toContain('10:30')
		expect(note).toContain('GMT+01:00')
		expect(note).toContain('convert to UTC')
	})
	it('goes first into the last user message only, so the prompt\'s start stays the same', () => {
		const history: ChatMessage[] = [
			{ role: 'user', content: 'Earlier question' },
			{ role: 'assistant', content: 'Earlier answer' },
			{ role: 'user', content: [{ type: 'text', text: 'Book it for tomorrow at 10.' }, { type: 'image_url', image_url: { url: 'data:image/png;base64,AA==' } }] },
			{ role: 'assistant', content: null, tool_calls: [{ id: 'c1', type: 'function', function: { name: 'nc_calendar_read', arguments: '{}' } }] },
			{ role: 'tool', content: '[]', tool_call_id: 'c1' },
		]
		const timed = withTimeNote(history, 'NOTE')
		expect(timed.some(m => m.role === 'system')).toBe(false)
		expect(timed.slice(0, 2)).toEqual(history.slice(0, 2))
		expect(timed[2]).toEqual({ role: 'user', content: [{ type: 'text', text: 'NOTE' }, ...(history[2].content as unknown[])] })
		expect(timed.slice(3)).toEqual(history.slice(3))
		expect(history[2].content).toHaveLength(2)
		expect(withTimeNote([{ role: 'user', content: 'Hello' }], 'NOTE')).toEqual([{ role: 'user', content: [{ type: 'text', text: 'NOTE' }, { type: 'text', text: 'Hello' }] }])
		expect(withTimeNote([{ role: 'system', content: 'S' }], 'NOTE')).toEqual([{ role: 'system', content: 'S' }])
	})
	it('falls back to the browser\'s zone for an unknown one', () => {
		const note = timeNote('Mars/Olympus', new Date('2026-12-02T09:30:00Z'))
		expect(note).not.toContain('Mars')
		expect(note).toContain(Intl.DateTimeFormat().resolvedOptions().timeZone)
	})
})

/** A chat that reads Mail, then posts in Talk (two apps), as a customer runs it: release, Mail and Talk turned on. */
async function crossApp(scopePolicy: ScopePolicy) {
	const identity: Identity = { userId: 'alice', binding: 'native-session', enabled: true, agent: 'communications', serverUrl: 'https://faden.test', development: false,
		providerReadsEnabled: true, providerSections: ['mail', 'talk'], sendForMe: { available: true, on: true, mail: true, talk: true }, scopePolicy: { ...scopePolicy, developmentLoopback: true } }
	const resources: Record<'mail' | 'talk', ProviderResource> = {
		mail: { provider: 'mail', resourceId: 'nextcloud:mail:1', collectionId: '1', revision: rev, policyVersion: 'native-policy', sourceClass: 'standard', audience: 'unknown', filename: '{"accountId":"1"}' },
		talk: { provider: 'talk', resourceId: 'nextcloud:talk:1', collectionId: 'abcd1234', revision: rev, policyVersion: 'native-policy', sourceClass: 'standard', audience: 'shared', filename: '{}' },
	}
	const native: NativeProvidersApi = {
		capabilities: vi.fn(async () => (['mail', 'talk'] as const).map(provider => ({ provider, enabled: true, apiVersion: provider === 'mail' ? 'mail-5.13-api' : 'talk-25-v4-v1', policyVersion: 'native-policy',
			tools: tools.filter(t => t.startsWith(`nc_${provider}_`)), conflict: 'native' as const, history: 'audit-only' as const, refresh: 'child-reload' as const, canRead: true, canWrite: true }))),
		calendarCollections: vi.fn(async () => []), calendarEvents: vi.fn(async () => []), calendarEvent: vi.fn(), calendarPropose: vi.fn(), calendarApprove: vi.fn(), calendarCommit: vi.fn(),
		communicationRead: vi.fn(async (provider: 'mail' | 'talk') => ({ resource: resources[provider], content: { revision: rev } })),
		communicationPropose: vi.fn(async (toolName, input): Promise<CommunicationProposal> => ({ id: 'b'.repeat(48), digest: 'c'.repeat(64), provider: 'talk', toolName, target: 'Talk: Project Alpha', payload: { ...input },
			before: null, resource: resources.talk, expires: Date.now() / 1000 + 600, history: 'audit-only', limitation: 'Native last-write-wins; audit only, no Undo.', display: [] })),
		communicationApprove: vi.fn(async () => ({ approved: true })), communicationCancel: vi.fn(async () => ({})), communicationCommit: vi.fn(),
	}
	const files: FileApi = { identity: async () => identity, assertIdentity: async () => {}, select: vi.fn(), read: vi.fn(), list: vi.fn(), pdf: vi.fn(), propose: vi.fn(), approve: vi.fn(), commit: vi.fn(), nativeProviders: native, scopeResource: vi.fn() }
	let round = 0, followUp = ''
	const gateway = new FakeGateway({ serverUrl: identity.serverUrl, agents: [{ slug: identity.agent, version: 1, contract: tools.map(name => ({ name, risk: name.endsWith('_read') ? 'read' : 'destructive' })) }],
		users: [{ email: 'alice', password: 'test', agents: [identity.agent] }],
		model: request => {
			if (++round === 1) {
				return { toolCalls: [{ id: 'read-mail', name: 'nc_mail_read', arguments: { accountId: '1' } }] }
			}
			if (round === 2) {
				return { toolCalls: [{ id: 'post', name: 'nc_talk_send_message', arguments: { roomToken: 'abcd1234', message: 'The dates are 12 and 26 January.' } }] }
			}
			followUp = JSON.stringify(request.messages)
			return { text: 'Done.' }
		} })
	const workspace = new WorkspaceCoordinator({ guard: { snapshot: () => ({ app: 'files', key: 'files/1', epoch: 1, editState: 'clean', reason: '' }), dispose: () => {} }, refresh: vi.fn(async () => 'refreshed') })
	const agent = new NextcloudAgent(identity, files, gateway.fetch, workspace)
	await agent.signIn('alice', 'test')
	const send = agent.send('Tell the team in Talk what Jordan wrote.', false)
	return { agent, native, send, followUp: () => followUp }
}

describe('a chat across Mail and Talk', () => {
	it('on the product default, what the chat read in Mail goes to the Talk card', async () => {
		const run = await crossApp(productDefault)
		try {
			await until(() => expect(run.agent.chat.turns[0].parts.some(p => p instanceof ApprovalPart && p.isPending)).toBe(true), { chat: run.agent.chat })
			expect(run.native.communicationPropose).toHaveBeenCalledTimes(1)
			expect(run.native.communicationCommit).not.toHaveBeenCalled()
		} finally { run.agent.stop(); await run.send; await run.agent.dispose() }
	})
	it('under a configured policy, the post is declined with its reason and the turn goes on', async () => {
		const run = await crossApp(configuredPrivate)
		try {
			await run.send
			expect(run.agent.chat.turns[0].state).toBe('completed')
			expect(run.agent.chat.turns[0].parts.some(p => p instanceof ApprovalPart)).toBe(false)
			expect(run.followUp()).toContain("'nc_talk_send_message' was declined by the app (Cross-collection source movement needs a separately certified audience policy.")
			expect(run.native.communicationCommit).not.toHaveBeenCalled()
		} finally { await run.agent.dispose() }
	})
})

/**
 * A chat that read a protected file, under a policy of the organisation's own that lets Normal data into Talk: a
 * Fadenstack server set up for protected data, and the person may post in Talk.
 */
async function protectedChat(sourceClass: 'standard' | 'protected' = 'protected') {
	const policy: ScopePolicy = { ...base, tools: ['nc_read_file', 'nc_talk_send_message'], sourceClasses: ['standard', 'protected'], downstreamPolicy: 'configured',
		destinationAudiences: ['shared'], movements: [{ source: 'standard', destination: 'shared' }] }
	const identity: Identity = { userId: 'alice', binding: 'native-session', enabled: true, agent: 'nc', serverUrl: 'https://faden.test', development: false,
		providerReadsEnabled: true, providerSections: ['talk'], sendForMe: { available: true, on: true, mail: false, talk: true }, scopePolicy: { ...policy, developmentLoopback: true } }
	const talk: ProviderResource = { provider: 'talk', resourceId: 'nextcloud:talk:1', collectionId: 'abcd1234', revision: rev, policyVersion: 'native-policy', sourceClass: 'standard', audience: 'shared', filename: '{}' }
	const native: NativeProvidersApi = {
		capabilities: vi.fn(async () => [{ provider: 'talk' as const, enabled: true, apiVersion: 'talk-25-v4-v1', policyVersion: 'native-policy', tools: ['nc_talk_send_message'], conflict: 'native' as const,
			history: 'audit-only' as const, refresh: 'child-reload' as const, canRead: true, canWrite: true }]),
		calendarCollections: vi.fn(async () => []), calendarEvents: vi.fn(async () => []), calendarEvent: vi.fn(), calendarPropose: vi.fn(), calendarApprove: vi.fn(), calendarCommit: vi.fn(),
		communicationRead: vi.fn(),
		communicationPropose: vi.fn(async (toolName, input): Promise<CommunicationProposal> => ({ id: 'b'.repeat(48), digest: 'c'.repeat(64), provider: 'talk', toolName, target: 'Talk: Project Alpha', payload: { ...input },
			before: null, resource: talk, expires: Date.now() / 1000 + 600, history: 'audit-only', limitation: 'Native last-write-wins; audit only, no Undo.', display: [] })),
		communicationApprove: vi.fn(async () => ({ approved: true })), communicationCancel: vi.fn(async () => ({})), communicationCommit: vi.fn(),
	}
	const context: FileContext = { id: 'ctx-2', parentId: 1, expires: 9999999999,
		file: { id: 2, name: 'salaries.md', path: '/salaries.md', etag: 'etag-1', mime: 'text/markdown', size: 14, folder: false, permissions: 31, url: 'https://cloud.test/f/2' } }
	const check = new IdentityCheck()
	// The person deletes the file: its check answers that it is gone.
	let deleted = false
	const files: FileApi = { identity: async () => identity, assertIdentity: check.run, select: vi.fn(async () => context),
		read: vi.fn(async () => ({ file: context.file, text: 'SALARY-TABLE-1', partial: false, totalCharacters: 14, processedCharacters: 14 })),
		list: vi.fn(), pdf: vi.fn(), propose: vi.fn(), approve: vi.fn(), commit: vi.fn(), nativeProviders: native,
		scopeResource: vi.fn(async (resourceId: string) => {
			if (deleted) {
				throw new NextcloudRequestError(410, 'The file was deleted.')
			}
			return { resourceId, revision: 'etag-1', sourceClass, audience: 'private' as const, scope: { kind: 'user-files' as const } }
		}) }
	let script: { toolCalls: { id: string, name: string, arguments: Record<string, unknown> }[] }[] = [], followUp = ''
	const gateway = new FakeGateway({ serverUrl: identity.serverUrl, agents: [{ slug: 'nc', version: 1, contract: [{ name: 'nc_read_file', risk: 'read' }, { name: 'nc_talk_send_message', risk: 'destructive' }] }],
		users: [{ email: 'alice', password: 'test', agents: ['nc'] }],
		model: (request) => {
			const step = script.shift()
			if (step) {
				return step
			}
			followUp = JSON.stringify(request.messages)
			return { text: 'Done.' }
		} })
	const workspace = new WorkspaceCoordinator({ guard: { snapshot: () => ({ app: 'files', key: 'files/1', epoch: 1, editState: 'clean', reason: '' }), dispose: () => {} }, refresh: vi.fn(async () => 'refreshed') })
	const agent = new NextcloudAgent(identity, files, gateway.fetch, workspace)
	await agent.signIn('alice', 'test')
	agent.offerSelection((await agent.selection.select(2))!)
	script = [{ toolCalls: [{ id: 'read-1', name: 'nc_read_file', arguments: {} }] }]
	await agent.send('Read the salaries')
	return { agent, native, check, followUp: () => followUp, delete: () => { deleted = true }, post: () => { script = [{ toolCalls: [{ id: 'post-' + Math.random().toString(36).slice(2, 8), name: 'nc_talk_send_message', arguments: { roomToken: 'abcd1234', message: 'Hello team.' } }] }] } }
}

describe('a chat opened again, under a policy of the organisation\'s own', () => {
	it.each<EarlyEnd>(['a request that is lost at once', 'Stop at once', 'a connection error of the workflow view'])('%s: a protected file of the chat keeps Talk closed', async (end) => {
		const run = await protectedChat()
		let sending: Promise<void> | undefined
		try {
			const first = run.agent.chat.currentSessionId!
			run.agent.chat.newChat()
			await run.agent.send('Hello', false)
			await run.agent.chat.openSession(first)
			await run.check.endEarly(run.agent, 'And now?', end)
			run.post()
			const earlier = run.agent.chat.turns.length
			sending = run.agent.send('Tell the team in Talk.', false)
			const turn = () => run.agent.chat.turns[earlier]
			await until(() => expect(turn()?.state === 'completed' || turn()?.parts.some((p) => p instanceof ApprovalPart && p.isPending)).toBe(true), { chat: run.agent.chat })
			expect(turn()!.parts.some((p) => p instanceof ApprovalPart)).toBe(false)
			expect(run.followUp()).toContain(MOVEMENT_PROTECTED)
			expect(run.native.communicationCommit).not.toHaveBeenCalled()
		} finally { run.agent.stop(); await sending?.catch(() => {}); await run.agent.dispose() }
	})
})

describe('a chat whose file was deleted, under a policy of the organisation\'s own', () => {
	it('a post in Talk is declined with the reason, and the answer goes on', async () => {
		const run = await protectedChat('standard')
		let sending: Promise<void> | undefined
		try {
			run.delete()
			run.post()
			const earlier = run.agent.chat.turns.length
			sending = run.agent.send('Tell the team in Talk.', false)
			const turn = () => run.agent.chat.turns[earlier]
			await until(() => expect(turn()?.state === 'completed' || turn()?.parts.some((p) => p instanceof ApprovalPart && p.isPending)).toBe(true), { chat: run.agent.chat })
			expect(turn()!.parts.some((p) => p instanceof ApprovalPart)).toBe(false)
			expect(run.followUp()).toContain(MOVEMENT_GONE)
			expect(run.native.communicationCommit).not.toHaveBeenCalled()
		} finally { run.agent.stop(); await sending?.catch(() => {}); await run.agent.dispose() }
	})
})
