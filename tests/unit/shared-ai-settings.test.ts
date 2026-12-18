import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp } from 'vue'
import { builtInStrings } from '@fadenstack/ui'
import type * as Client from '@fadenstack/client'
import SharedAiSettings from '../../src/components/SharedAiSettings.vue'
import type { SharedAiAdminView } from '../../src/integrations/nextcloud/relay.ts'
import type { ScopePolicy } from '../../src/platform/scope.ts'
import { until } from '../helpers/until.ts'

/**
 * The administrator's "Check the connection" for shared AI (F1 of the browser test on 18 Dec): on a Nextcloud address
 * the panel refuses, the check does not say that it works. It uses the panel's own rule (src/platform/scope.ts) with the
 * policy from the same answer the panel loads (GET /config), and it keeps the stored result.
 */
const { get, put, run } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), run: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, put } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `/index.php${path}` }))
vi.mock('@fadenstack/client', async (importOriginal) => {
	const real = await importOriginal<typeof Client>()
	return { ...real, EndpointCheck: class extends real.EndpointCheck { run = run } }
})

const initial: SharedAiAdminView = { mode: 'shared', enabled: true, url: 'http://127.0.0.1:11434/v1', model: 'qwen3:8b', kind: 'ollama', parallel: 2, local: true, plainHttp: true, keySaved: false, check: null, kinds: ['ollama'], maxParallel: 8 }
const sdk = builtInStrings.en!
const REFUSED = 'The agent\'s panel needs Nextcloud on an HTTPS address. It refuses every question on this address, so the connection was not checked. '
	+ 'A development mode allows http on a localhost address, for a test on this computer only. '
	+ 'It also turns on features that are not released, so do not use it in production. '
	+ 'To turn it on for such a test: occ config:app:set fadenstack_agent development --value=1'

/** Mounts the settings, answers GET /config with `scopePolicy`, clicks the check and returns its status text. */
async function check(scopePolicy: Partial<ScopePolicy> | null): Promise<string> {
	get.mockResolvedValue({ data: { binding: 'binding-1', scopePolicy } })
	put.mockResolvedValue({ data: { ...initial, check: { usable: true, problems: [] } } })
	run.mockResolvedValue({ usable: true, problems: [], toJson: () => JSON.stringify({ usable: true, problems: [] }) })
	const root = document.createElement('div')
	document.body.append(root)
	const app = createApp(SharedAiSettings, { initial })
	try {
		app.mount(root)
		const button = [...root.querySelectorAll('button')].find((item) => item.textContent?.trim() === 'Check the connection')
		expect(button?.disabled).toBe(false)
		button!.click()
		const status = () => root.querySelector('[role="status"]')?.textContent?.trim() ?? ''
		return await until(() => {
			expect(['', sdk.wizardOwnChecking]).not.toContain(status())
			return status()
		})
	} finally {
		app.unmount()
		root.remove()
	}
}

afterEach(() => {
	vi.clearAllMocks()
	vi.unstubAllGlobals()
})

describe('shared AI: the administrator\'s connection check', () => {
	it('runs on the jsdom page, a plain-http localhost address', () => {
		expect(location.origin).toBe('http://localhost:3000')
	})
	it('does not say that it works where the panel refuses the Nextcloud address, and keeps the stored result', async () => {
		vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} })
		const text = await check({ version: 'shared-1', developmentLoopback: false })
		expect(text).toBe(REFUSED)
		expect(text).not.toBe(sdk.wizardOwnWorks)
		expect(text).not.toContain('configured HTTPS origin')
		expect(run).not.toHaveBeenCalled()
		expect(put).not.toHaveBeenCalled()
	})
	it.each([
		['the development switch allows this localhost address', { version: 'shared-1', developmentLoopback: true }],
		['the panel builds no scope without a policy', null],
	])('checks the connection as before where %s', async (_case, scopePolicy) => {
		vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} })
		expect(await check(scopePolicy)).toBe(sdk.wizardOwnWorks)
		expect(run).toHaveBeenCalledOnce()
		expect(put).toHaveBeenCalledWith('/index.php/apps/fadenstack_agent/config/shared-ai/check', { report: { usable: true, problems: [] } })
	})
})
