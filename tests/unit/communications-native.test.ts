import { describe, expect, it, vi } from 'vitest'
import { ApprovalPart, ToolCallPart, type UiStrings } from '@fadenstack/ui'
import { createApp } from 'vue'
import NextcloudApproval from '../../src/components/NextcloudApproval.vue'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { WorkspaceCoordinator } from '../../src/workspace/coordinator.ts'
import type { FileApi, Identity } from '../../src/integrations/nextcloud/types.ts'
import type { CommunicationProposal, NativeProvidersApi } from '../../src/providers/client.ts'
import type { ProviderResource } from '../../src/providers/scope.ts'
import { TURN_TEST_TIMEOUT_MS, until } from '../helpers/until.ts'
// These tests run whole agent turns; a turn takes longer on a busy machine (tests/helpers/until.ts).
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

const rev = 'a'.repeat(64)
const tools = ['nc_mail_read', 'nc_mail_save_draft', 'nc_mail_send_draft', 'nc_talk_read', 'nc_talk_send_message']
// Sending allowed in Mail and Talk, and the person's "Send for me" on (send-for-me.test.ts covers it off).
const releaseBase: Identity = { userId: 'alice', binding: 'native-session', enabled: true, agent: 'communications', serverUrl: 'https://faden.test', development: true, providerReadsEnabled: true,
	sendForMe: { available: true, on: true, mail: true, talk: true },
	scopePolicy: { version: 'test', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [], tools, sourceClasses: ['standard'], downstreamPolicy: 'unverified',
		destinationAudiences: ['unknown', 'shared'], movements: [{ source: 'standard', destination: 'unknown' }, { source: 'standard', destination: 'shared' }], developmentLoopback: true } }
async function flow(name: string, options: { unavailable?: boolean; unknown?: boolean; stopAfterFirst?: boolean; refused?: boolean; display?: { label: string, after: string }[]; release?: boolean } = {}) {
	// release: as a customer runs it, without the development option; the server names Mail and Talk as active apps.
	const identity: Identity = options.release ? { ...releaseBase, development: false, providerSections: ['mail', 'talk'] } : releaseBase
	const provider = name.startsWith('nc_mail') ? 'mail' as const : 'talk' as const
	const resource: ProviderResource = { provider, resourceId: `nextcloud:${provider}:1`, collectionId: provider === 'mail' ? '1' : 'abcd1234', revision: rev, policyVersion: 'native-policy', sourceClass: 'standard', audience: provider === 'mail' ? 'unknown' : 'shared', filename: provider === 'mail' ? '{"accountId":"1"}' : '{}' }
	const args = name === 'nc_mail_save_draft' ? { accountRef: '1', subject: 'Synthetic draft', body: 'Exact body', recipients: ['bob@example.invalid'] }
		: name === 'nc_mail_send_draft' ? { draftId: 7, expectedRevision: rev } : { roomToken: 'abcd1234', message: 'Exact message' }
	let step = 0, agent: NextcloudAgent
	const native: NativeProvidersApi = {
		capabilities: vi.fn(async () => options.unavailable ? [] : [{ provider, enabled: true, apiVersion: provider === 'mail' ? 'mail-5.13-api' : 'talk-25-v4-v1', policyVersion: 'native-policy', tools: tools.filter(t => t.startsWith(`nc_${provider}_`)), conflict: 'native', history: 'audit-only', refresh: 'child-reload', canRead: true, canWrite: true }]),
		calendarCollections: vi.fn(async () => []), calendarEvents: vi.fn(async () => []), calendarEvent: vi.fn(), calendarPropose: vi.fn(), calendarApprove: vi.fn(), calendarCommit: vi.fn(),
		communicationRead: vi.fn(async () => ({ resource, content: { revision: rev } })),
		communicationPropose: vi.fn(async (toolName, input): Promise<CommunicationProposal> => ({ id: 'b'.repeat(48), digest: 'c'.repeat(64), provider, toolName, target: 'Synthetic communication', payload: { ...input }, before: null, resource, expires: Date.now() / 1000 + 600, history: 'audit-only', limitation: 'Native last-write-wins; audit only, no Undo.', display: options.display ?? [] })),
		communicationApprove: vi.fn(async () => ({ approved: true })), communicationCancel: vi.fn(async () => ({})),
		communicationCommit: vi.fn(async () => {
			step++
			if (options.refused) throw Object.assign(new Error('Native permission revoked.'), { response: { status: 403, data: { outcome: 'not-dispatched', message: 'Native permission revoked.' } } })
			if (options.unknown) throw new Error('No native acknowledgement; inspect without resending.')
			if (options.stopAfterFirst && step === 1) agent.stop()
			const more = provider === 'mail' && step < (name === 'nc_mail_send_draft' ? 3 : 2)
			return { outcome: more ? 'running' : 'verified', continue: more, actionId: 'e'.repeat(32), provider, collectionId: resource.collectionId, target: 'Synthetic communication', mailboxId: 2, result: { draftId: 8 }, history: 'audit-only', limitation: 'Native last-write-wins.' }
		}),
	}
	const files: FileApi = { identity: async () => identity, assertIdentity: async () => {}, select: vi.fn(), read: vi.fn(), list: vi.fn(), pdf: vi.fn(), propose: vi.fn(), approve: vi.fn(), commit: vi.fn(), nativeProviders: native, scopeResource: vi.fn() }
	let round = 0
	const gateway = new FakeGateway({ serverUrl: identity.serverUrl, agents: [{ slug: identity.agent, version: 1, contract: tools.map(name => ({ name, risk: name.endsWith('_read') ? 'read' : 'destructive' })) }], users: [{ email: 'alice', password: 'test', agents: [identity.agent] }],
		model: () => ++round === 1 ? { toolCalls: [{ id: 'read', name: `nc_${provider}_read`, arguments: provider === 'mail' ? { accountId: '1' } : { roomToken: 'abcd1234' } }] }
			: round === 2 ? { toolCalls: [{ id: 'write', name, arguments: args }] } : { text: 'Finished.' } })
	const workspace = new WorkspaceCoordinator({ guard: { snapshot: () => ({ app: provider === 'mail' ? 'mail' : 'spreed', key: 'native/1', epoch: 1, editState: 'clean', reason: '' }), dispose: () => {} }, refresh: vi.fn(async () => 'refreshed') })
	const reasoning: unknown[] = []
	agent = new NextcloudAgent(identity, files, async (input, init) => {
		if (String(input).endsWith('/chat/completions')) reasoning.push(JSON.parse(String(init?.body)).reasoning_effort)
		return gateway.fetch(input, init)
	}, workspace)
	await agent.signIn('alice', 'test')
	return { agent, native, workspace, reasoning, send: agent.send('Perform this synthetic native operation', false) }
}
async function pending(agent: NextcloudAgent): Promise<ApprovalPart> {
	let part: ApprovalPart | undefined
	await until(() => {
		part = agent.chat.turns.flatMap(t => [...t.parts]).find(p => p instanceof ApprovalPart) as ApprovalPart
		expect(part?.isPending, JSON.stringify(agent.chat.turns.map(t => [...t.parts].map(p => ({ type: p.constructor.name, ...Object.fromEntries(['state', 'text', 'name', 'error'].map(k => [k, (p as unknown as Record<string, unknown>)[k]])) }))))).toBe(true)
	}, { chat: agent.chat })
	return part!
}
describe('Native Mail/Talk through published SDK governance', () => {
	it.each(tools.filter(t => !t.endsWith('_read')))('shows decision-specific consequences and retains exact limitations for %s', async name => {
		const run = await flow(name)
		const root = document.createElement('div')
		document.body.append(root)
		let app: ReturnType<typeof createApp> | undefined
		try {
			const part = await pending(run.agent)
			app = createApp(NextcloudApproval, { host: run.agent, part, strings: { allow: 'Allow', deny: 'Deny' } as UiStrings })
			app.mount(root)
			const summary = root.querySelector('dl.fadenstack-file-fields + p')?.textContent ?? ''
			expect(summary).toContain('Native last-write-wins')
			expect(summary).toContain('no Undo')
			expect(summary).toContain(name === 'nc_mail_save_draft' ? 'no email is sent' : name === 'nc_mail_send_draft' ? 'SMTP acceptance does not confirm delivery' : 'Normal Talk notifications')
			expect(root.querySelector('details p')?.textContent).toBe(part.request.arguments.limitation)
			if (name === 'nc_talk_send_message') expect(summary).not.toContain('SMTP')
			expect(run.native.communicationCommit).not.toHaveBeenCalled()
		} finally { app?.unmount(); root.remove(); run.agent.stop(); await run.send; await run.agent.dispose() }
	})
	it('names every recipient, the final body with its AI line and the AI marks before Allow', async () => {
		const display = [
			{ label: 'Account / From', after: 'Alice Example <alice@example.test> (account 1)' },
			{ label: 'To / Cc / Bcc', after: 'To: bob@example.test\nCc: Carol <carol@partner.test>\nBcc: eve@elsewhere.test' },
			{ label: 'Subject / body', after: 'Plan\n\nThis message was drafted with AI on behalf of Alice Example.\n\nHi all' },
			{ label: 'AI line', after: 'First line of the body: This message was drafted with AI on behalf of Alice Example.' },
			{ label: 'AI marks', after: 'Edit kind generated. X-AI-Generated: 1 (Mail\'s AI flag). Signed AI record 0f8fad5b-d9cb-469f-a165-70867728950e in the HTML part.' },
		]
		const run = await flow('nc_mail_save_draft', { display })
		const root = document.createElement('div')
		document.body.append(root)
		let app: ReturnType<typeof createApp> | undefined
		try {
			const part = await pending(run.agent)
			app = createApp(NextcloudApproval, { host: run.agent, part, strings: { allow: 'Allow', deny: 'Deny' } as UiStrings })
			app.mount(root)
			const rows = Object.fromEntries([...root.querySelectorAll('.fadenstack-field-row')].map(row => [row.querySelector('dt')?.textContent, row.querySelector('dd')?.textContent?.trim()]))
			expect(rows['To / Cc / Bcc']).toBe('To: bob@example.test\nCc: Carol <carol@partner.test>\nBcc: eve@elsewhere.test')
			expect(rows['Subject / body']).toContain('This message was drafted with AI on behalf of Alice Example.')
			expect(rows['AI marks']).toContain('X-AI-Generated: 1')
			expect(run.native.communicationApprove).not.toHaveBeenCalled()
		} finally { app?.unmount(); root.remove(); run.agent.stop(); await run.send; await run.agent.dispose() }
	})
	it.each(tools.filter(t => !t.endsWith('_read')))('commits the bounded native stages for %s with the general experimental gate off', async name => {
		const run = await flow(name)
		try {
			const part = await pending(run.agent)
			expect(run.native.communicationCommit).not.toHaveBeenCalled()
			expect(part.request).toMatchObject({ canAllowAlways: false, canAllowForSession: false })
			await run.agent.approve(part); await run.send
			expect(run.reasoning.length).toBeGreaterThan(0)
			expect(run.reasoning.every(value => value === 'none')).toBe(true)
			expect(run.native.communicationApprove).toHaveBeenCalledTimes(1)
			expect(run.native.communicationCommit).toHaveBeenCalledTimes(name === 'nc_mail_save_draft' ? 2 : name === 'nc_mail_send_draft' ? 3 : 1)
			expect(vi.mocked(run.native.communicationCommit!).mock.calls.map(call => call[2])).toEqual(name === 'nc_mail_save_draft' ? [0, 1] : name === 'nc_mail_send_draft' ? [0, 1, 2] : [0])
			expect(run.workspace.state.latest).toMatchObject({ outcome: 'committed', view: 'refreshed' })
		} finally { run.agent.stop(); await run.agent.dispose() }
	})
	it.each(tools.filter(t => !t.endsWith('_read')))('commits %s without the development option when the server names Mail and Talk (released apps)', async name => {
		const run = await flow(name, { release: true })
		try {
			const part = await pending(run.agent)
			expect(run.native.communicationCommit).not.toHaveBeenCalled()
			await run.agent.approve(part); await run.send
			expect(run.native.communicationApprove).toHaveBeenCalledTimes(1)
			expect(run.native.communicationCommit).toHaveBeenCalledTimes(name === 'nc_mail_save_draft' ? 2 : name === 'nc_mail_send_draft' ? 3 : 1)
			expect(run.workspace.state.latest).toMatchObject({ outcome: 'committed', view: 'refreshed' })
		} finally { run.agent.stop(); await run.agent.dispose() }
	})
	it.each(['deny', 'stop', 'payload-change', 'audience-change'])('dispatches nothing after %s', async decision => {
		const run = await flow('nc_mail_save_draft')
		try {
			const part = await pending(run.agent)
			if (decision === 'deny') await run.agent.deny(part)
			else if (decision === 'stop') run.agent.stop()
			else { part.request.arguments[decision === 'payload-change' ? 'content' : 'nativeAudience'] = 'tampered'; await expect(run.agent.approve(part)).rejects.toThrow('proposal changed'); await run.agent.deny(part) }
			await run.send; expect(run.native.communicationCommit).not.toHaveBeenCalled(); expect(run.native.communicationCancel).toHaveBeenCalled()
		} finally { run.agent.stop(); await run.agent.dispose() }
	})
	it.each([{ unknown: true }, { stopAfterFirst: true }])('never repeats an uncertain or stopped stage: %j', async options => {
		const run = await flow('nc_mail_send_draft', options)
		try {
			await run.agent.approve(await pending(run.agent)); await run.send.catch(() => {})
			expect(run.native.communicationCommit).toHaveBeenCalledTimes(1)
			expect(run.native.communicationCancel).toHaveBeenCalled()
			if (options.unknown) {
				expect(run.reasoning).toHaveLength(2)
				expect(run.agent.chat.turns.flatMap(t => [...t.parts]).map(p => (p as unknown as { text?: string }).text ?? '').join(' ')).toContain('partial or unknown')
			}
		}
		finally { run.agent.stop(); await run.agent.dispose() }
	})
	it('does not offer an unavailable native provider', async () => {
		const run = await flow('nc_talk_send_message', { unavailable: true })
		try { await run.send.catch(() => {}); expect(run.native.communicationPropose).not.toHaveBeenCalled(); expect(run.native.communicationCommit).not.toHaveBeenCalled() }
		finally { run.agent.stop(); await run.agent.dispose() }
	})
	it('keeps a native denial distinct from unknown completion', async () => {
		const run = await flow('nc_talk_send_message', { refused: true })
		try { await run.agent.approve(await pending(run.agent)); await run.send.catch(() => {}); expect(run.native.communicationCommit).toHaveBeenCalledTimes(1); expect(run.workspace.state.latest).toMatchObject({ outcome: 'not_dispatched', view: 'unchanged' }); expect(run.agent.chat.turns.flatMap(t => [...t.parts]).find(p => p instanceof ToolCallPart && p.name === 'nc_talk_send_message')).toMatchObject({ state: 'failed' }) }
		finally { run.agent.stop(); await run.agent.dispose() }
	})
})
