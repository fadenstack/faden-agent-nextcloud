import { afterEach, describe, expect, it, vi } from 'vitest'
import { readFileSync } from 'node:fs'
import { createApp, nextTick } from 'vue'
import { register, unregister } from '@nextcloud/l10n'
import { builtInStrings } from '@fadenstack/ui'
import type * as Client from '@fadenstack/client'
import SharedAiSettings from '../../src/components/SharedAiSettings.vue'
import { relayBase } from '../../src/integrations/nextcloud/relay.ts'
import type { SharedAiAdminView } from '../../src/integrations/nextcloud/relay.ts'
import type { ScopePolicy } from '../../src/platform/scope.ts'
import { until } from '../helpers/until.ts'

/**
 * The administrator's "Check the connection" for shared AI (F1 of the browser test on 18 Dec): on a Nextcloud address
 * the panel refuses, the check does not say that it works. It uses the panel's own rule (src/platform/scope.ts) with the
 * policy from the same answer the panel loads (GET /config), and it keeps the stored result.
 */
const { get, put, run, endpoints } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), run: vi.fn(), endpoints: [] as Client.ModelEndpoint[] }))
vi.mock('@nextcloud/axios', () => ({ default: { get, put } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `/index.php${path}` }))
vi.mock('@fadenstack/client', async (importOriginal) => {
	const real = await importOriginal<typeof Client>()
	return {
		...real,
		EndpointCheck: class extends real.EndpointCheck {
			run = run
			constructor(...args: ConstructorParameters<typeof real.EndpointCheck>) {
				super(...args)
				endpoints.push(args[0])
			}
		},
	}
})

const initial: SharedAiAdminView = { mode: 'shared', enabled: true, url: 'http://127.0.0.1:11434/v1', model: 'qwen3:8b', kind: 'ollama', parallel: 2, local: true, plainHttp: true, keySaved: false, check: null, kinds: ['ollama'], maxParallel: 8 }
const sdk = builtInStrings.en!
const REFUSED = 'The agent\'s panel needs Nextcloud on an HTTPS address. It refuses every question on this address, so the connection was not checked. '
	+ 'A development mode allows http on a localhost address, for a test on this computer only. '
	+ 'It also turns on features that are not released, so do not use it in production. '
	+ 'To turn it on for such a test: occ config:app:set fadenstack_agent development --value=1'

/** Mounts the settings, answers GET /config with `scopePolicy`, clicks the check and returns its status text. */
async function check(scopePolicy: Partial<ScopePolicy> | null, kind = initial.kind, report: { usable: boolean, problems: string[] } = { usable: true, problems: [] }): Promise<string> {
	const view = { ...initial, kind }
	get.mockResolvedValue({ data: { binding: 'binding-1', scopePolicy } })
	put.mockResolvedValue({ data: { ...view, check: report } })
	if (!run.getMockImplementation()) {
		run.mockResolvedValue({ ...report, toJson: () => JSON.stringify(report) })
	}
	const root = document.createElement('div')
	document.body.append(root)
	const app = createApp(SharedAiSettings, { initial: view })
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
	vi.resetAllMocks()
	vi.unstubAllGlobals()
	endpoints.length = 0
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

describe('shared AI: the check and SGLang\'s watermark (Compliance, 18 Dec)', () => {
	it.each(['flag', 'key'])('keeps the step the relay names on the check\'s answer (%s)', async (missing) => {
		vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} })
		const answered = vi.fn(async () => new Response('{}', { headers: { 'X-Fadenstack-Watermark-Missing': missing, 'X-Watermark': 'none' } }))
		vi.stubGlobal('fetch', answered)
		const report = { usable: true, problems: [] }
		run.mockImplementation(async () => {
			// The SDK's check talks to the relay through the endpoint the page gave it.
			await endpoints.at(-1)!.fetch!(`${relayBase()}/chat/completions`, { method: 'POST', body: '{}' })
			return { ...report, toJson: () => JSON.stringify(report) }
		})
		expect(await check(null, 'sglang', report)).toBe(sdk.wizardOwnWorks)
		expect(answered).toHaveBeenCalledOnce()
		expect(put).toHaveBeenCalledWith('/index.php/apps/fadenstack_agent/config/shared-ai/check', { report, watermarkMissing: missing })
	})
	it('does not say that requests go without the mark where the relay asks for it on every request', async () => {
		vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} })
		const refused = { usable: false, problems: ['WatermarkRequestRefused', 'Failed'] }
		expect(await check(null, 'sglang', refused)).toBe(sdk.wizardProblem.Failed)
		expect(await check(null, 'vllm', refused)).toBe(sdk.wizardProblem.Failed)
		expect(put).toHaveBeenCalledWith('/index.php/apps/fadenstack_agent/config/shared-ai/check', { report: refused })
		// Where the relay asks for no mark, the SDK's own line stays.
		expect(await check(null, 'openai-compatible', refused)).toBe(sdk.wizardProblem.WatermarkRequestRefused)
	})
	/** The watermark card's text for a saved setup, as the page shows it after a check. */
	async function card(view: Partial<SharedAiAdminView>): Promise<string> {
		vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} })
		const root = document.createElement('div')
		document.body.append(root)
		const app = createApp(SharedAiSettings, { initial: { ...initial, ...view } })
		try {
			app.mount(root)
			await nextTick()
			return [...root.querySelectorAll('.notecard, [class*="notecard"]')].map((note) => note.textContent ?? '').join(' ').replace(/\s+/g, ' ')
		} finally {
			app.unmount()
			root.remove()
		}
	}
	it('puts the service\'s model list beside "Load models", and the Model field with its hint below it', async () => {
		vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} })
		const root = document.createElement('div')
		document.body.append(root)
		const app = createApp(SharedAiSettings, { initial })
		try {
			app.mount(root)
			await nextTick()
			const row = root.querySelector('.fadenstack-settings__model')!
			const inRow = (row.textContent ?? '').replace(/\s+/g, ' ')
			expect(inRow).toContain('Models on the service')
			expect(inRow).toContain('Load models')
			expect(inRow).not.toContain('The model\'s name as the service lists it')
			// Before "Load models" the list is there but greyed out, so the button keeps its place.
			expect(row.querySelector('.vs--disabled')).not.toBeNull()
			const text = (root.textContent ?? '').replace(/\s+/g, ' ')
			const order = ['Models on the service', 'Load models', 'The model\'s name as the service lists it, for example qwen3:4b.',
				'A name entered here overrides the list.', 'Answers at the same time'].map((part) => text.indexOf(part))
			expect(order.every((at) => at >= 0)).toBe(true)
			expect([...order].sort((a, b) => a - b)).toEqual(order)
		} finally {
			app.unmount()
			root.remove()
		}
	})
	it.each([
		['flag', 'because it was started without --enable-watermark.'],
		['key', 'because it runs with --enable-watermark but without a key.'],
	] as const)('names the step the last check found missing (%s), with SGLang\'s options as they are', async (missing, why) => {
		const text = await card({ kind: 'sglang', watermarkMissing: missing })
		expect(text).toContain(`SGLang adds no text watermark, ${why}`)
		expect(text).toContain('Start SGLang with --enable-watermark and --watermark-config. For --watermark-config, give a JSON file path or inline JSON.')
		expect(text).toContain('Its "key" field needs 1 to 16 hexadecimal digits. Then click "Check the connection" again.')
	})
	it('names no step without a check that found one, or for another kind of server', async () => {
		expect(await card({ kind: 'sglang', watermarkMissing: null })).not.toContain('SGLang adds no text watermark')
		expect(await card({ kind: 'vllm', watermarkMissing: 'flag' })).not.toContain('SGLang adds no text watermark')
	})
	it('names everything the agent sends to the service in the privacy line (Compliance, 18 Dec)', async () => {
		const text = await card({ kind: 'vllm' })
		expect(text).toContain('People\'s questions go to this service. So do the names of files and folders that the agent finds or lists for them. The same goes for the file contents, mails, chats, calendar entries, contacts and tasks it reads for them. Each question also carries the person\'s time zone and local time. Name the service in your privacy policy.')
	})
	it('takes the button\'s label in the page\'s language and keeps the options as they are', async () => {
		const german = JSON.parse(readFileSync('l10n/de.json', 'utf8')) as { translations: Record<string, string> }
		register('fadenstack_agent', german.translations)
		try {
			const text = await card({ kind: 'sglang', watermarkMissing: 'key' })
			expect(text).toContain('SGLang fügt kein Text-Wasserzeichen ein, weil es zwar mit --enable-watermark läuft, aber ohne Schlüssel.')
			expect(text).toContain('Darin braucht das Feld „key“ 1 bis 16 Hexadezimalziffern. Klicken Sie danach erneut auf „Verbindung prüfen“.')
		} finally {
			unregister('fadenstack_agent')
		}
	})
})

describe('shared AI: a first setup and the Model field', () => {
	const ADDRESS = 'https://ai.example.com/v1'
	const firstSetup: SharedAiAdminView = { mode: 'server', enabled: false, url: '', model: '', kind: 'openai-compatible', parallel: 3, local: false, plainHttp: false, keySaved: false, check: null, kinds: ['openai-compatible', 'ollama'], maxParallel: 50 }

	/** Mounts the settings page with `view` and hands its root to `body`. */
	async function page(view: SharedAiAdminView, body: (root: HTMLElement) => Promise<void>): Promise<void> {
		vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} })
		const root = document.createElement('div')
		document.body.append(root)
		const app = createApp(SharedAiSettings, { initial: view })
		try {
			app.mount(root)
			await nextTick()
			await body(root)
		} finally {
			app.unmount()
			root.remove()
		}
	}
	/** The input a label names, as the browser ties them together. */
	function field(root: HTMLElement, label: string): HTMLInputElement {
		const tag = [...root.querySelectorAll('label')].find((item) => item.textContent?.trim() === label)
		const input = tag?.htmlFor ? document.getElementById(tag.htmlFor) : null
		expect(input, label).toBeInstanceOf(HTMLInputElement)
		return input as HTMLInputElement
	}
	async function type(input: HTMLInputElement, value: string): Promise<void> {
		input.value = value
		input.dispatchEvent(new Event('input'))
		await nextTick()
	}
	function button(root: HTMLElement, text: string): HTMLButtonElement | undefined {
		return [...root.querySelectorAll('button')].find((item) => item.textContent?.trim() === text)
	}
	/** Submits as the browser does: requestSubmit() refuses while a required field is empty. */
	async function submit(root: HTMLElement): Promise<void> {
		root.querySelector('form')!.requestSubmit()
		// The page sends at once; then it says "Saved." with the server's answer in place.
		expect(put).toHaveBeenCalledOnce()
		await until(() => expect(root.querySelector('[role="status"]')?.textContent).toContain('Saved.'))
	}

	it('saves a first setup with the integration off without a model, and sends model \'\' with the address', async () => {
		await page(firstSetup, async (root) => {
			expect(field(root, 'Model').required).toBe(false)
			await type(field(root, 'AI service address'), ADDRESS)
			put.mockResolvedValue({ data: { ...firstSetup, mode: 'shared', url: ADDRESS } })
			await submit(root)
			expect(put).toHaveBeenCalledWith('/index.php/apps/fadenstack_agent/config/shared-ai', expect.objectContaining({ mode: 'shared', enabled: false, url: ADDRESS, model: '' }))
		})
	})
	it('lets "Load models" be clicked after that first save', async () => {
		await page(firstSetup, async (root) => {
			expect(button(root, 'Load models')?.disabled).toBe(true)
			await type(field(root, 'AI service address'), ADDRESS)
			put.mockResolvedValue({ data: { ...firstSetup, mode: 'shared', url: ADDRESS } })
			await submit(root)
			expect(button(root, 'Load models')?.disabled).toBe(false)
		})
	})
	it('requires the model while the integration is on, so the browser does not send the form without one', async () => {
		await page(firstSetup, async (root) => {
			await type(field(root, 'AI service address'), ADDRESS)
			field(root, 'Enable integration').click()
			await nextTick()
			expect(field(root, 'Model').required).toBe(true)
			expect(root.querySelector('form')!.checkValidity()).toBe(false)
		})
	})
	it('shows a saved own AI setup of version 0.2.0 as it is, saves it unchanged and keeps its check', async () => {
		const saved: SharedAiAdminView = { ...initial, check: { contextLength: 32768, toolCalls: true } }
		await page(saved, async (root) => {
			expect(field(root, 'AI service address').value).toBe(saved.url)
			expect(field(root, 'Model').value).toBe(saved.model)
			expect(field(root, 'Model').required).toBe(true)
			put.mockResolvedValue({ data: saved })
			await submit(root)
			expect(put).toHaveBeenCalledWith('/index.php/apps/fadenstack_agent/config/shared-ai', { mode: 'shared', enabled: true, url: saved.url, model: saved.model, kind: saved.kind, parallel: saved.parallel, local: saved.local, plainHttp: saved.plainHttp })
			expect(root.querySelector('.fadenstack-settings__check')?.textContent).toContain(`Context length: ${(32768).toLocaleString()} tokens`)
		})
	})
})
