import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Identity } from '../../src/integrations/nextcloud/types.ts'

/**
 * The 15 s session check when Nextcloud does not answer: a lost request, a short Wi-Fi drop or a laptop that wakes before
 * its network is back. The chat stays and the check comes again; an answer that says the session or the setup changed
 * clears the panel as before.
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

const initial: Identity = { userId: 'alice', binding: 'native-session', enabled: true, serverUrl: 'https://faden.test', agent: 'nc', development: false } as Identity
// What axios gives without an answer, and what a proxy answers in Nextcloud's place.
const lost = () => Object.assign(new Error('Network Error'), { code: 'ERR_NETWORK', isAxiosError: true })
const timedOut = () => Object.assign(new Error('timeout of 10000ms exceeded'), { code: 'ECONNABORTED', isAxiosError: true })
const status = (code: number, message = 'Failed') => Object.assign(new Error(`Request failed with status code ${code}`), { isAxiosError: true, response: { status: code, data: { message } } })

function started() {
	const runtime = createRuntime(initial)
	const host = runtime.ensure()
	runtime.connected()
	return { runtime, host }
}

beforeEach(() => {
	vi.useFakeTimers()
})
afterEach(() => {
	window.dispatchEvent(new Event('pagehide'))
	vi.useRealTimers()
	vi.resetAllMocks()
})

describe('the session check without an answer from Nextcloud', () => {
	it.each([['no answer', lost], ['a time-out', timedOut], ['502', () => status(502)], ['503', () => status(503)], ['504', () => status(504)]])(
		'keeps the chat and its sources after %s', async (_name, error) => {
			const { runtime, host } = started()
			get.mockRejectedValue(error())
			await runtime.verify()
			expect(runtime.state.host).toBe(host)
			expect(host.dispose).not.toHaveBeenCalled()
			expect([runtime.state.signedIn, runtime.state.error, runtime.state.reload, runtime.state.unreachable]).toEqual([true, '', false, true])
		})

	it('checks again after 3 s, then at the usual pace, and goes on after three lost checks and a good one', async () => {
		const { runtime, host } = started()
		get.mockRejectedValue(lost())
		await vi.advanceTimersByTimeAsync(15000)
		expect(get).toHaveBeenCalledTimes(1)
		await vi.advanceTimersByTimeAsync(3000)
		expect(get).toHaveBeenCalledTimes(2)
		// The second lost check brings no new quick check: the next one comes with the 15 s pace.
		await vi.advanceTimersByTimeAsync(11999)
		expect(get).toHaveBeenCalledTimes(2)
		await vi.advanceTimersByTimeAsync(1)
		expect(get).toHaveBeenCalledTimes(3)
		get.mockResolvedValue({ data: initial })
		await vi.advanceTimersByTimeAsync(15000)
		expect(get).toHaveBeenCalledTimes(4)
		expect(runtime.state.host).toBe(host)
		expect([runtime.state.signedIn, runtime.state.unreachable]).toEqual([true, false])
		// After a good check, the next lost one gets its quick check again.
		get.mockRejectedValue(lost())
		await vi.advanceTimersByTimeAsync(15000 + 3000)
		expect(get).toHaveBeenCalledTimes(6)
		expect(runtime.state.host).toBe(host)
	})

	it('clears when the answer after a lost check names another user', async () => {
		const { runtime, host } = started()
		get.mockRejectedValueOnce(lost()).mockResolvedValue({ data: { ...initial, userId: 'bob' } })
		await runtime.verify()
		expect(runtime.state.host).toBe(host)
		await vi.advanceTimersByTimeAsync(3000)
		expect(runtime.state.host).toBeUndefined()
		expect(host.dispose).toHaveBeenCalledOnce()
		expect([runtime.state.signedIn, runtime.state.reload, runtime.state.unreachable]).toEqual([false, true, false])
		expect(runtime.state.error).toBe('The agent\'s configuration or your Nextcloud session changed. Reload the page to continue.')
	})

	it.each([[401, 'Current user is not logged in'], [403, 'CSRF check failed'], [500, 'Internal Server Error']])('clears on %s as before', async (code, message) => {
		const { runtime, host } = started()
		get.mockRejectedValue(status(code, message))
		await runtime.verify()
		expect(runtime.state.host).toBeUndefined()
		expect(host.dispose).toHaveBeenCalledOnce()
		expect([runtime.state.signedIn, runtime.state.reload, runtime.state.error]).toEqual([false, false, message])
	})

	it('keeps the chat when the tab wakes up before the network is back, and goes on once it is', async () => {
		const { runtime, host } = started()
		get.mockRejectedValue(lost())
		document.dispatchEvent(new Event('visibilitychange'))
		await vi.advanceTimersByTimeAsync(0)
		expect(get).toHaveBeenCalledTimes(1)
		expect([runtime.state.host === host, runtime.state.unreachable]).toEqual([true, true])
		get.mockResolvedValue({ data: initial })
		document.dispatchEvent(new Event('visibilitychange'))
		await vi.advanceTimersByTimeAsync(0)
		expect([runtime.state.host === host, runtime.state.signedIn, runtime.state.unreachable]).toEqual([true, true, false])
	})
})

describe('five minutes without a good check', () => {
	const LIMIT = 5 * 60 * 1000
	const MINUTE = 60 * 1000

	it('keeps the chat with a small line before the limit, then takes it off the screen and keeps it in memory', async () => {
		const { runtime, host } = started()
		get.mockRejectedValue(lost())
		await vi.advanceTimersByTimeAsync(LIMIT - 1)
		expect([runtime.state.unreachable, runtime.state.hidden]).toEqual([true, false])
		await vi.advanceTimersByTimeAsync(1)
		expect([runtime.state.unreachable, runtime.state.hidden]).toEqual([true, true])
		expect(runtime.state.host).toBe(host)
		expect(host.dispose).not.toHaveBeenCalled()
		expect([runtime.state.signedIn, runtime.state.error, runtime.state.reload]).toEqual([true, '', false])
		// A good check for the same person and setup shows it again.
		get.mockResolvedValue({ data: initial })
		await vi.advanceTimersByTimeAsync(15000)
		expect([runtime.state.host === host, runtime.state.unreachable, runtime.state.hidden]).toEqual([true, false, false])
	})

	it('takes Nextcloud\'s maintenance mode, a 503, as no answer', async () => {
		const { runtime, host } = started()
		get.mockRejectedValue(status(503, 'Service Unavailable'))
		await vi.advanceTimersByTimeAsync(LIMIT)
		expect([runtime.state.host === host, runtime.state.unreachable, runtime.state.hidden]).toEqual([true, true, true])
	})

	it('measures the time by the clock: after a sleep of an hour the chat leaves the screen on waking, before the check answers', async () => {
		const { runtime, host } = started()
		let answer!: (value: unknown) => void
		get.mockReturnValue(new Promise((resolve) => { answer = resolve }))
		// The clock moves on while the timers sleep, as on a laptop with its lid closed.
		vi.setSystemTime(Date.now() + 60 * MINUTE)
		document.dispatchEvent(new Event('visibilitychange'))
		await vi.advanceTimersByTimeAsync(0)
		expect([runtime.state.host === host, runtime.state.hidden]).toEqual([true, true])
		answer({ data: initial })
		await vi.advanceTimersByTimeAsync(0)
		expect([runtime.state.host === host, runtime.state.signedIn, runtime.state.unreachable, runtime.state.hidden]).toEqual([true, true, false, false])
	})

	it('keeps the chat off the screen after waking while Nextcloud still does not answer', async () => {
		const { runtime, host } = started()
		get.mockRejectedValue(lost())
		vi.setSystemTime(Date.now() + 6 * MINUTE)
		document.dispatchEvent(new Event('visibilitychange'))
		await vi.advanceTimersByTimeAsync(0)
		expect([runtime.state.host === host, runtime.state.unreachable, runtime.state.hidden]).toEqual([true, true, true])
		expect(host.dispose).not.toHaveBeenCalled()
	})

	it('takes the chat off the screen when the clock is set back before the last good check, and keeps it off', async () => {
		const { runtime, host } = started()
		get.mockRejectedValue(lost())
		await vi.advanceTimersByTimeAsync(MINUTE)
		vi.setSystemTime(Date.now() - 60 * MINUTE)
		await vi.advanceTimersByTimeAsync(1000)
		expect([runtime.state.host === host, runtime.state.hidden]).toEqual([true, true])
		await vi.advanceTimersByTimeAsync(30 * MINUTE)
		expect(runtime.state.hidden).toBe(true)
		get.mockResolvedValue({ data: initial })
		await vi.advanceTimersByTimeAsync(15000)
		expect([runtime.state.host === host, runtime.state.hidden, runtime.state.unreachable]).toEqual([true, false, false])
	})

	it('counts the five minutes by the steady clock too: a clock set back by a few minutes does not stretch them', async () => {
		const { runtime } = started()
		get.mockRejectedValue(lost())
		await vi.advanceTimersByTimeAsync(4 * MINUTE)
		// The wall clock now says one minute since the last good check, the steady clock four.
		vi.setSystemTime(Date.now() - 3 * MINUTE)
		await vi.advanceTimersByTimeAsync(MINUTE - 1000)
		expect(runtime.state.hidden).toBe(false)
		await vi.advanceTimersByTimeAsync(1000)
		expect(runtime.state.hidden).toBe(true)
	})

	it('notices waking with the tab in front within a second, without a visibilitychange, and checks at once', async () => {
		const { runtime, host } = started()
		get.mockRejectedValue(lost())
		vi.setSystemTime(Date.now() + 8 * 60 * MINUTE)
		await vi.advanceTimersByTimeAsync(1000)
		expect([runtime.state.host === host, runtime.state.hidden, runtime.state.unreachable]).toEqual([true, true, true])
		expect(get).toHaveBeenCalledTimes(1)
	})

	it('brings the chat back right after waking when Nextcloud answers the check on waking', async () => {
		const { runtime, host } = started()
		get.mockResolvedValue({ data: initial })
		vi.setSystemTime(Date.now() + 8 * 60 * MINUTE)
		await vi.advanceTimersByTimeAsync(1000)
		expect(get).toHaveBeenCalledTimes(1)
		expect([runtime.state.host === host, runtime.state.hidden, runtime.state.unreachable]).toEqual([true, false, false])
	})

	it('starts the five minutes again with each good check', async () => {
		const { runtime } = started()
		get.mockRejectedValue(lost())
		await vi.advanceTimersByTimeAsync(4 * MINUTE)
		get.mockResolvedValue({ data: initial })
		await vi.advanceTimersByTimeAsync(15000)
		get.mockRejectedValue(lost())
		await vi.advanceTimersByTimeAsync(4 * MINUTE)
		expect([runtime.state.unreachable, runtime.state.hidden]).toEqual([true, false])
	})

	it.each([
		['another person', () => get.mockResolvedValue({ data: { ...initial, userId: 'bob' } }), true],
		['changed settings', () => get.mockResolvedValue({ data: { ...initial, agent: 'other' } }), true],
		['a 401', () => get.mockRejectedValue(status(401, 'Current user is not logged in')), false],
	] as const)('clears the chat off the screen for %s', async (_name, answer, reload) => {
		const { runtime, host } = started()
		get.mockRejectedValue(lost())
		await vi.advanceTimersByTimeAsync(LIMIT)
		expect(runtime.state.hidden).toBe(true)
		answer()
		await vi.advanceTimersByTimeAsync(15000)
		expect(runtime.state.host).toBeUndefined()
		expect(host.dispose).toHaveBeenCalledOnce()
		expect([runtime.state.signedIn, runtime.state.hidden, runtime.state.unreachable, runtime.state.reload]).toEqual([false, false, false, reload])
	})
})
