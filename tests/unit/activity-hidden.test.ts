import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick, reactive, shallowReactive } from 'vue'
import AssistantActivity from '../../src/components/AssistantActivity.vue'
import type { Runtime } from '../../src/agent/runtime.ts'

vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string, values?: Record<string, string>) => text.replace(/\{(\w+)\}/g, (_all, name: string) => values?.[name] ?? '') }))

/**
 * The activity bar sits outside the panel and names the file of the last change. While the chat is off the screen
 * (five minutes without an answer from Nextcloud), the bar is off the screen too.
 */
const mounted: (() => void)[] = []
afterEach(() => { for (const unmount of mounted.splice(0)) unmount() })

function runtime() {
	const state = shallowReactive({ host: { chat: { isBusy: false, subscribe: () => () => {} }, history: {}, stop: vi.fn() } as unknown, hidden: false })
	const workspace = { state: reactive({ phase: 'idle', latest: { outcome: 'committed', operation: 'nc_files_write', target: 'secret-report.md', message: '', view: 'refreshed' } }), dismissReceipt: vi.fn() }
	return { state, workspace } as unknown as Runtime
}

describe('the activity bar while the chat is hidden', () => {
	it('leaves the screen with the chat and comes back with it', async () => {
		const run = runtime()
		const root = document.createElement('div')
		document.body.append(root)
		const app = createApp(AssistantActivity, { runtime: run, open: true })
		app.mount(root)
		mounted.push(() => { app.unmount(); root.remove() })
		await nextTick()
		expect(root.querySelector('.fadenstack-activity')?.textContent).toContain('secret-report.md')
		run.state.hidden = true
		await nextTick()
		expect(root.querySelector('.fadenstack-activity')).toBeNull()
		expect(root.textContent).not.toContain('secret-report.md')
		run.state.hidden = false
		await nextTick()
		expect(root.querySelector('.fadenstack-activity')?.textContent).toContain('secret-report.md')
	})
})
