import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Identity } from '../../src/integrations/nextcloud/types.ts'

/**
 * A panel opened before the administrator saves another model, address or kind of server (F-UI1, 19 Dec): the panel's
 * setup comes from the page load, so starting again from it fails the same way. The runtime stops once and asks for a
 * reload, and does not clear a new start every 15 s.
 */
const { get } = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, post: vi.fn(), put: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `/index.php${path}`, generateRemoteUrl: (path: string) => `/remote.php/${path}` }))
vi.mock('../../src/agent/createAgent.ts', () => ({
	NextcloudAgent: class { chat = {}; dispose = vi.fn(async () => {}) },
}))
vi.mock('../../src/workspace/nativeWorkspace.ts', () => ({ NativeWorkspace: class {} }))
vi.mock('../../src/workspace/coordinator.ts', () => ({ WorkspaceCoordinator: class { dispose() {} } }))
vi.mock('../../src/workspace/filesRefresh.ts', () => ({ refreshFiles: vi.fn() }))
vi.mock('../../src/workspace/engineSurface.ts', () => ({ currentEngineSurface: () => undefined }))

const { createRuntime } = await import('../../src/agent/runtime.ts')

const initial: Identity = {
	userId: 'alice', binding: 'native-session', enabled: true, serverUrl: '', agent: '', development: false, aiMode: 'shared',
	sharedAi: { origin: 'https://ai.example.com', host: 'ai.example.com', model: 'qwen3:4b', kind: 'openrouter', check: null },
} as Identity

beforeEach(() => {
	vi.useFakeTimers()
})
afterEach(() => {
	vi.useRealTimers()
	vi.resetAllMocks()
})

describe('the panel after the administrator saves another model', () => {
	it('stops once with a reload, instead of being cleared again every 15 s', async () => {
		const runtime = createRuntime(initial)
		runtime.ensure()
		runtime.connected()
		get.mockResolvedValue({ data: { ...initial, sharedAi: { ...initial.sharedAi!, model: 'qwen3:14b' } } })
		await runtime.verify()
		expect(runtime.state.reload).toBe(true)
		expect(runtime.state.signedIn).toBe(false)
		expect(runtime.state.host).toBeUndefined()
		expect(runtime.state.error).toBe('The agent\'s configuration or your Nextcloud session changed. Reload the page to continue.')
		// A new start from the page-load setup is not taken for a connection, and the 15 s check stops.
		runtime.ensure()
		runtime.connected()
		expect(runtime.state.signedIn).toBe(false)
		await vi.advanceTimersByTimeAsync(45000)
		expect(get).toHaveBeenCalledOnce()
		window.dispatchEvent(new Event('pagehide'))
	})
	it('keeps the panel when nothing changed, and clears without a reload on another error', async () => {
		const runtime = createRuntime(initial)
		runtime.ensure()
		runtime.connected()
		get.mockResolvedValue({ data: initial })
		await vi.advanceTimersByTimeAsync(15000)
		expect(get).toHaveBeenCalledOnce()
		expect(runtime.state.signedIn).toBe(true)
		get.mockRejectedValue(Object.assign(new Error('Request failed with status code 401'), { response: { status: 401, data: { message: 'Current user is not logged in' } } }))
		await runtime.verify()
		expect(runtime.state.reload).toBe(false)
		expect(runtime.state.host).toBeUndefined()
		expect(runtime.state.error).toBe('Current user is not logged in')
		window.dispatchEvent(new Event('pagehide'))
	})
})
