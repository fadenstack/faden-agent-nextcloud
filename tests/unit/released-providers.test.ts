import { describe, expect, it, vi } from 'vitest'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent, toolSection } from '../../src/agent/createAgent.ts'
import type { NativeProvidersApi } from '../../src/providers/client.ts'
import type { ProviderCapability } from '../../src/providers/registry.ts'
import type { FileApi, Identity } from '../../src/integrations/nextcloud/types.ts'
import type { PublishedTool, ScopePolicy } from '../../src/platform/scope.ts'
import { TURN_TEST_TIMEOUT_MS } from '../helpers/until.ts'
// These tests run whole agent turns; a turn takes longer on a busy machine (tests/helpers/until.ts).
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}${path}` }))
vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'test-csrf' }))
vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

// The server's providerSections decides which apps' tools the agent offers; the development option is off here.
const calendarTools = ['nc_calendar_list', 'nc_calendar_read', 'nc_calendar_create', 'nc_calendar_patch', 'nc_calendar_delete']
const tasksTools = ['nc_tasks_read', 'nc_tasks_create', 'nc_tasks_patch', 'nc_tasks_delete']
const mailTools = ['nc_mail_read', 'nc_mail_save_draft', 'nc_mail_send_draft']
const published: PublishedTool[] = [...calendarTools, ...tasksTools, ...mailTools].map(name => ({ name, risk: name.endsWith('_read') || name.endsWith('_list') ? 'read' : 'destructive' }))

const policy: ScopePolicy = {
	version: 'released-1', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [],
	tools: [...calendarTools, ...tasksTools, ...mailTools], sourceClasses: ['standard'], downstreamPolicy: 'unverified',
	// The test page is jsdom's http://localhost; the other agent tests allow it the same way.
	destinationAudiences: [], movements: [], developmentLoopback: true,
}

const capability = (provider: string, tools: string[]): ProviderCapability => ({
	provider: provider as ProviderCapability['provider'], apiVersion: 'v1', policyVersion: 'native-1', enabled: true, tools,
	conflict: 'conditional', history: 'audit-only', refresh: 'manual', canRead: true, canWrite: true,
})

function native(): NativeProvidersApi {
	return {
		capabilities: vi.fn(async () => [capability('calendar', calendarTools), capability('tasks', [...tasksTools, 'nc_calendar_list']), capability('mail', mailTools)]),
		calendarCollections: vi.fn(async () => []), calendarEvents: vi.fn(async () => []), calendarEvent: vi.fn(),
		calendarPropose: vi.fn(), calendarApprove: vi.fn(), calendarCommit: vi.fn(),
		communicationPropose: vi.fn(),
	} as unknown as NativeProvidersApi
}

async function offered(sections: string[] | undefined, development = false): Promise<string[]> {
	const identity: Identity = { userId: 'alice', binding: 'released', enabled: true, serverUrl: 'https://faden.test', agent: 'released-agent',
		development, providerReadsEnabled: true, providerSections: sections, scopePolicy: policy }
	const gateway = new FakeGateway({
		agents: [{ slug: 'released-agent', version: 1, contract: published }],
		users: [{ email: 'alice', password: 'test', agents: ['released-agent'] }],
	})
	const nativeApi = native()
	const files = {
		identity: vi.fn(async () => identity), assertIdentity: vi.fn(async () => {}), select: vi.fn(), read: vi.fn(), pdf: vi.fn(), list: vi.fn(),
		propose: vi.fn(), approve: vi.fn(), commit: vi.fn(), scopeResource: vi.fn(), nativeProviders: nativeApi,
		tasks: {}, contacts: {}, calendar: {}, mail: {}, talk: {},
	} as unknown as FileApi
	const host = new NextcloudAgent(identity, files, gateway.fetch)
	try {
		await host.signIn('alice', 'test')
		// The tools the started SDK agent runs: what any turn can offer at most.
		return host.agent.tools.map(tool => tool.name).filter(name => name.startsWith('nc_'))
	} finally {
		host.stop()
		await host.dispose()
	}
}

describe('released apps: the agent registers only the tools of the apps the server names', () => {
	it('maps a tool to its app', () => {
		expect(toolSection('nc_calendar_list')).toBe('calendar')
		expect(toolSection('nc_n8n_execute')).toBe('n8n')
	})

	it('offers Calendar and nothing of Mail or Tasks when only Calendar is active', async () => {
		const tools = await offered(['calendar'])
		expect(tools).toEqual(expect.arrayContaining(['nc_calendar_list', 'nc_calendar_read']))
		expect(tools.filter(name => ['tasks', 'mail'].includes(toolSection(name)))).toEqual([])
	})

	it('offers the calendar list but not calendar reads when only Tasks is active', async () => {
		const tools = await offered(['tasks'])
		expect(tools).toContain('nc_calendar_list')
		expect(tools).not.toContain('nc_calendar_read')
		expect(tools.filter(name => toolSection(name) === 'mail')).toEqual([])
	})

	it('offers no other app when the server names none, even with the read switch on', async () => {
		const tools = await offered([])
		expect(tools.filter(name => ['calendar', 'tasks', 'mail'].includes(toolSection(name)))).toEqual([])
	})

	it('falls back to the development option when an older server sends no list', async () => {
		expect((await offered(undefined, false)).filter(name => toolSection(name) === 'calendar')).toEqual([])
		expect(await offered(undefined, true)).toContain('nc_calendar_read')
	})
})
