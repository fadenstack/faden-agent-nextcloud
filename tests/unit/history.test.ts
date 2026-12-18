import { describe, expect, it, vi } from 'vitest'
import { FakeGateway } from '../helpers/gateway071.ts'
import { ApprovalPart } from '@fadenstack/ui'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { HISTORY_CAPABILITIES, FILE_CAPABILITIES } from '../../src/platform/catalog.ts'
import type { FileApi, HistoryPreview, Identity } from '../../src/integrations/nextcloud/types.ts'
import { TURN_TEST_TIMEOUT_MS, until } from '../helpers/until.ts'
// These tests run whole agent turns; a turn takes longer on a busy machine (tests/helpers/until.ts).
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

const action = 'a'.repeat(32)
const preview: HistoryPreview = { id: 'b'.repeat(48), digest: 'c'.repeat(64), actionId: action, direction: 'undo',
	target: '/draft.md', before: 'Generated content', content: 'Original content', expires: 9999999999 }
function fixture(historyEnabled = true, principal = true) {
	let round = 0
	const gateway = new FakeGateway({ principal, agents: [{ slug: 'nc', version: 1, contract: [{ name: 'nc_actions_undo', risk: 'destructive' }, { name: 'nc_actions_redo', risk: 'destructive' }] }],
		users: [{ email: 'alice', password: 'test', agents: ['nc'] }],
		model: () => ++round === 1 ? { toolCalls: [{ id: 'inverse', name: 'nc_actions_undo', arguments: { action_id: action } }] } : { text: 'Finished' } })
	const identity: Identity = { userId: 'alice', binding: 'native-binding', enabled: true, serverUrl: gateway.serverUrl, agent: 'nc', development: false, historyEnabled }
	const file = { id: 2, name: 'draft.md', path: '/draft.md', mime: 'text/markdown', size: 16, etag: 'revision', folder: false, permissions: 31, url: 'https://cloud.test/f/2' }
	const files: FileApi = {
		identity: vi.fn(async () => identity), assertIdentity: vi.fn(async () => {}), setCloudIdentity: vi.fn(),
		select: vi.fn(), read: vi.fn(), pdf: vi.fn(), list: vi.fn(), propose: vi.fn(), approve: vi.fn(), commit: vi.fn(),
		history: {
			list: vi.fn(async () => []), prepare: vi.fn(async () => preview), approve: vi.fn(async () => {}), cancel: vi.fn(async () => {}),
			execute: vi.fn(async () => ({ operation: 'undo', state: 'undone', actionId: action, file })),
		},
	}
	const host = new NextcloudAgent(identity, files, gateway.fetch)
	return { host, files, gateway }
}
async function pending(host: NextcloudAgent): Promise<ApprovalPart> {
	let part!: ApprovalPart
	await until(() => {
		part = host.chat.turns.flatMap(turn => [...turn.parts]).find(value => value instanceof ApprovalPart && value.isPending) as ApprovalPart
		expect(part).toBeDefined()
	}, { chat: host.chat })
	return part
}

describe('governed history integration', () => {
	it('says the organisation turned the agent off instead of listing the actions that still load (rc21 live run)', async () => {
		const { host, files, gateway } = fixture()
		const off = Object.assign(new Error('Your organisation turned this agent off.'), { response: { status: 403, data: { message: 'Your organisation turned this agent off.' } } })
		const development = new NextcloudAgent({ ...host.config, development: true }, {
			...files, history: { ...files.history!, list: vi.fn(async () => { throw off }) },
			nativeProviders: { actions: vi.fn(async () => [{ id: 'provider-action', createdAt: 1, provider: 'tables', auditOnly: true }]) } as unknown as FileApi['nativeProviders'],
		}, gateway.fetch)
		await host.dispose()
		try {
			await development.signIn('alice', 'test')
			await development.refreshHistory(new AbortController().signal)
			expect(development.history.error).toBe('Your organisation turned this agent off.')
			expect(development.history.items).toEqual([])
		} finally { await development.dispose() }
	})
	it.each([
		['the development option', { development: true }, true],
		['released apps on (the server names them)', { providerSections: ['calendar', 'mail'] }, true],
		['no other app on', { providerSections: [] }, false],
	])("lists the other apps' recorded actions with %s", async (_name, extra, listed) => {
		const { host, files, gateway } = fixture(false)
		const actions = vi.fn(async () => [{ id: 'f'.repeat(32), name: 'nc_calendar_create', target: 'Event', state: 'committed', eligible: 'none', version: 1, createdAt: 1, provider: 'calendar', auditOnly: true }])
		const agent = new NextcloudAgent({ ...host.config, ...extra }, { ...files, nativeProviders: { actions } as unknown as FileApi['nativeProviders'] }, gateway.fetch)
		await host.dispose()
		try {
			await agent.signIn('alice', 'test')
			expect(agent.historyAvailable).toBe(listed)
			await agent.refreshHistory(new AbortController().signal)
			expect(agent.history.items.map(item => item.provider)).toEqual(listed ? ['calendar'] : [])
			expect(actions).toHaveBeenCalledTimes(listed ? 1 : 0)
		} finally { await agent.dispose() }
	})
	it('loads only coarse availability notices alongside the active history', async () => {
		const { host, files } = fixture()
		await host.signIn('alice', 'test')
		const status = { unavailableCount: 2, earlierScopeCount: 3, earlierContentExpiresBy: 1900000000 }
		files.history!.availability = vi.fn(async () => status)
		await host.refreshHistory(new AbortController().signal)
		expect(host.history.availability).toEqual(status)
		expect(files.history!.availability).toHaveBeenCalledOnce()
		await host.dispose()
		expect(host.history.availability).toBeUndefined()
	})
	it('retains the legacy nine tools and requires individual approval for all history effects', () => {
		expect(FILE_CAPABILITIES).toHaveLength(9)
		expect(HISTORY_CAPABILITIES.map(value => [value.name, value.risk, value.individualApproval])).toEqual([
			['nc_actions_undo', 'destructive', true], ['nc_actions_redo', 'destructive', true],
			['nc_actions_reconcile', 'destructive', true],
			['nc_actions_revalidate', 'destructive', true],
		])
	})
	it('does not register history tools when the administrator has not enabled them', async () => {
		const { host, files } = fixture(false)
		await host.signIn('alice', 'test')
		expect(host.historyAvailable).toBe(false)
		expect(host.agent.find('nc_actions_undo')).toBeUndefined()
		expect(files.setCloudIdentity).not.toHaveBeenCalled()
		await host.dispose()
	})
	it('requires an exact native preview and native approval before the SDK dispatches an inverse', async () => {
		const { host, files } = fixture()
		await host.signIn('alice', 'test')
		expect(files.setCloudIdentity).toHaveBeenCalledWith(expect.any(Function))
		const sending = host.send('Undo the recorded file change', false)
		const part = await pending(host)
		expect(part.request.arguments).toMatchObject({ action_id: action, historyPreviewId: preview.id, digest: preview.digest, target: preview.target, before: preview.before, content: preview.content })
		expect(part.request.canAllowAlways).toBe(false)
		expect(part.request.canAllowForSession).toBe(false)
		expect(files.history!.execute).not.toHaveBeenCalled()
		await host.approve(part)
		await sending
		expect(files.history!.approve).toHaveBeenCalledWith(preview, expect.any(AbortSignal))
		expect(files.history!.execute).toHaveBeenCalledWith(preview, expect.any(AbortSignal))
		expect(files.commit).not.toHaveBeenCalled()
		await host.dispose()
	})
	it.each(['deny', 'stop'] as const)('%s during approval never dispatches and releases the unused preview', async answer => {
		const { host, files } = fixture()
		await host.signIn('alice', 'test')
		const sending = host.send('Undo the action', false)
		const part = await pending(host)
		if (answer === 'deny') part.deny()
		else host.stop()
		await sending
		expect(files.history!.approve).not.toHaveBeenCalled()
		expect(files.history!.execute).not.toHaveBeenCalled()
		expect(files.history!.cancel).toHaveBeenCalledWith(preview, expect.any(AbortSignal))
		expect(host.chat.isBusy).toBe(false)
		await host.dispose()
	})
	it('refuses substituted action or direction even with a pending approved-preview call ID', async () => {
		const { host, files } = fixture()
		await host.signIn('alice', 'test')
		const sending = host.send('Undo the action', false)
		const part = await pending(host)
		const call = { callId: part.request.callId, signal: new AbortController().signal } as Parameters<NextcloudAgent['reverse']>[2]
		await expect(host.reverse('redo', action, call)).rejects.toThrow('No matching')
		await expect(host.reverse('undo', 'd'.repeat(32), call)).rejects.toThrow('No matching')
		expect(files.history!.execute).not.toHaveBeenCalled()
		part.deny()
		await sending
		await host.dispose()
	})
	it.each([false, true])('keeps explicit controls unavailable without an authenticated server principal (native History=%s)', async enabled => {
		const { host, files, gateway } = fixture(enabled, false)
		await host.signIn('alice', 'test')
		expect(typeof host.chat.invokeTool).toBe('function')
		expect(host.historyCommandsAvailable).toBe(false)
		await expect(host.invokeHistory('undo', action)).rejects.toThrow('unavailable')
		expect(files.history!.prepare).not.toHaveBeenCalled()
		expect(gateway.modelCalls).toHaveLength(0)
		await host.dispose()
	})
})
