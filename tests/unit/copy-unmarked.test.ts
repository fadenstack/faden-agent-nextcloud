import { readFileSync } from 'node:fs'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, markRaw, nextTick } from 'vue'
import AgentChat from '../../src/components/AgentChat.vue'
import { FadenstackAgent } from '@fadenstack/agents'
import { MarkdownPart } from '@fadenstack/ui'
import type { FetchLike } from '@fadenstack/client'
import { OpenAiFake } from '@fadenstack/testing'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { nextcloudLanguages } from '../../src/agent/strings.ts'
import type { FileApi, Identity } from '../../src/integrations/nextcloud/types.ts'
import { TURN_TEST_TIMEOUT_MS } from '../helpers/until.ts'
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}/index.php${path}` }))

/**
 * A copy or a saved chat that cannot get its AI mark. With the organisation's server, the server signs the mark's record,
 * and that request, as every request, checks the Nextcloud session first: while Nextcloud does not answer, or while the
 * server does not sign, a copy with its HTML and a saved chat are refused, and the chat says "Not copied" or "Not saved".
 * Code goes as it is. One exception: the server says that it adds no AI marks (503, code provenance_off); then
 * the copy goes without its mark, with the panel's note that names the cause. With the person's own AI this browser signs;
 * a copy that leaves without its mark gets the panel's note. Nothing leaves without its mark silently.
 */
type Mode = 'server' | 'own'
type Fault = 'signs' | 'records503' | 'recordsLost' | 'nextcloudGone' | 'throws' | 'noMarks' | 'otherCode' | 'emptyBody' | 'proxyPage'
type Kind = 'copy' | 'file' | 'code'
const serverIdentity: Identity = { userId: 'alice', binding: 'binding', enabled: true, serverUrl: 'https://faden.test', agent: 'nc', development: false }
const sharedAi = { origin: 'http://ai.lan:11434', host: 'ai.lan', model: 'qwen3:4b', kind: 'ollama', check: null }
const ownIdentity: Identity = { userId: 'alice', binding: 'binding-1', enabled: true, serverUrl: '', agent: '', development: false, aiMode: 'shared', sharedAi } as Identity
const lost = () => Object.assign(new Error('Network Error'), { code: 'ERR_NETWORK', isAxiosError: true })
const SHORT = 'The report says 3 % of the budget went to travel.'
// Above the policy's 200 tokens: the policy wants a watermark, and neither fake brings one.
const LONG = Array.from({ length: 40 }, (_, i) => `Line ${i + 1} of the report says that the budget for travel went up again this year.`).join(' ')
const CODE = 'const budget = 3'
const strings = nextcloudLanguages.en!

/** Reads a Blob as text, as a browser's FileReader does. */
function textOf(blob: Blob): Promise<string> {
	return new Promise((resolve, reject) => {
		const reader = new FileReader()
		reader.onload = () => resolve(String(reader.result))
		reader.onerror = () => reject(reader.error)
		reader.readAsText(blob)
	})
}

function fixture(mode: Mode, answer: string, policy?: Record<string, unknown>) {
	// `fault` for the signing of records, `policyFault` for the route of the organisation's policy; `check` and
	// `records`, when set, answer the session check and the signing in their place.
	const state = { fault: 'signs' as Fault, policyFault: 'signs' as Fault, check: undefined as (() => Promise<void>) | undefined, records: undefined as (() => Promise<Response>) | undefined }
	const who = mode === 'own' ? ownIdentity : serverIdentity
	const files = {
		identity: vi.fn(async () => who), select: vi.fn(), read: vi.fn(), pdf: vi.fn(), list: vi.fn(), propose: vi.fn(), approve: vi.fn(), commit: vi.fn(),
		assertIdentity: vi.fn(async () => {
			if (state.check) {
				return state.check()
			}
			if (state.fault === 'nextcloudGone') {
				throw lost()
			}
		}),
	} as unknown as FileApi
	const gateway = new FakeGateway({ agents: [{ slug: 'nc', version: 1, contract: [{ name: 'nc_read_file', risk: 'read' }] }], users: [{ email: 'alice', password: 'test', agents: ['nc'] }],
		model: () => ({ text: answer }), ...(policy ? { provenance: { policy } } : {}) })
	const ai = new OpenAiFake()
	ai.answers.push(OpenAiFake.text(answer))
	// The server's signing of a record: unavailable (503) or out of reach.
	const fetch: FetchLike = (input, init) => {
		const path = new URL(String(input)).pathname
		if (path.endsWith('/provenance/records') && state.records) {
			return state.records()
		}
		const fault = path.endsWith('/provenance/records') ? state.fault : path.endsWith('/provenance/policy') ? state.policyFault : undefined
		if (fault !== undefined) {
			if (fault === 'records503') {
				return Promise.resolve(Response.json({ error: { message: 'The provenance service is not available.', type: 'server_error' } }, { status: 503 }))
			}
			if (fault === 'recordsLost') {
				return Promise.reject(new TypeError('Failed to fetch'))
			}
			// The server with its marking module off, as its error envelope says it; and 503s that look alike.
			const off = (code: string) => Response.json({ error: { type: 'provenance_unavailable', message: 'Content provenance is not switched on here.', param: null, code } }, { status: 503 })
			if (fault === 'noMarks') {
				return Promise.resolve(off('provenance_off'))
			}
			if (fault === 'otherCode') {
				return Promise.resolve(off('provenance_unavailable'))
			}
			if (fault === 'emptyBody') {
				return Promise.resolve(new Response(null, { status: 503, headers: { 'content-type': 'application/json' } }))
			}
			if (fault === 'proxyPage') {
				return Promise.resolve(new Response('<html><body>{"error":{"code":"provenance_off"}}</body></html>', { status: 503, headers: { 'content-type': 'text/html' } }))
			}
		}
		return mode === 'own' ? ai.fetch(input, init) : gateway.fetch(input, init)
	}
	// The SDK's marking failing on its own: the chat would copy and save as it is.
	const markCopy = FadenstackAgent.prototype.markCopy
	vi.spyOn(FadenstackAgent.prototype, 'markCopy').mockImplementation(function (this: FadenstackAgent, ...args: Parameters<typeof markCopy>) {
		return state.fault === 'throws' ? Promise.reject(new Error('The marking failed.')) : markCopy.apply(this, args)
	})
	const host = new NextcloudAgent(who, files, fetch)
	// The browser's clipboard and file saving.
	const clipboard = { writeText: vi.fn(async (_text: string) => {}), write: vi.fn(async (_items: { items: Record<string, Blob> }[]) => {}) }
	Object.defineProperty(navigator, 'clipboard', { value: clipboard, configurable: true })
	vi.stubGlobal('ClipboardItem', class { constructor(readonly items: Record<string, Blob>) {} })
	const saved: Blob[] = []
	vi.stubGlobal('URL', Object.assign(class extends URL {}, { createObjectURL: (blob: Blob) => { saved.push(blob); return 'blob:saved' }, revokeObjectURL: () => {} }))
	const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
	return {
		host, state, clipboard, saved, warn,
		start: () => (mode === 'own' ? host.connectShared() : host.signIn('alice', 'test')),
		/** What the copy or save put on the clipboard or in the file, if anything; and whether it carries the AI mark. */
		act: async (kind: Kind): Promise<{ result: string, out?: string, marked?: boolean }> => {
			const writes = clipboard.write.mock.calls.length + clipboard.writeText.mock.calls.length
			const files = saved.length
			let result: string
			if (kind === 'copy') {
				const turn = host.chat.turns.at(-1)!
				await turn.copy()
				result = turn.copyRefused ? 'refused' : turn.copyStatus === strings.copied ? 'copied' : turn.copyStatus
			} else if (kind === 'code') {
				result = await host.chat.copyContent({ text: CODE, code: true })
			} else {
				await host.chat.saveChatMarkdown()
				result = saved.length > files ? 'saved' : host.chat.error ?? 'nothing'
			}
			if (kind === 'file' && saved.length > files) {
				const out = await textOf(saved.at(-1)!)
				return { result, out, marked: out.startsWith('---\n') && out !== host.chat.exportMarkdown() }
			}
			if (clipboard.write.mock.calls.length + clipboard.writeText.mock.calls.length > writes) {
				const html = clipboard.write.mock.calls.length > 0 && clipboard.write.mock.calls.at(-1)![0][0]!.items['text/html']
				const out = html ? await textOf(html) : clipboard.writeText.mock.calls.at(-1)![0]
				return { result, out, marked: out.includes('data-ai-generated') }
			}
			return { result }
		},
	}
}

afterEach(() => {
	vi.restoreAllMocks()
	vi.unstubAllGlobals()
	Reflect.deleteProperty(navigator, 'clipboard')
})

const FAULTS: Fault[] = ['signs', 'records503', 'recordsLost', 'nextcloudGone', 'throws']
const cases = (['server', 'own'] as Mode[]).flatMap((mode) => FAULTS.flatMap((fault) => (['copy', 'file', 'code'] as Kind[]).flatMap((kind) =>
	[['short', SHORT], ['long', LONG]].map(([length, answer]) => ({ mode, fault, kind, length, answer: answer! })))))

describe('a copy or a saved chat that cannot get its AI mark', () => {
	it.each(cases)('$mode mode, $fault, $kind, $length answer', async ({ mode, fault, kind, answer }) => {
		const run = fixture(mode, answer)
		try {
			await run.start()
			await run.host.send('What does the report say?')
			run.state.fault = fault
			const done = await run.act(kind)
			// Where the mark is made: the server signs in server mode, this browser with the own AI. Code has none.
			const markFails = kind !== 'code' && (mode === 'server' ? fault !== 'signs' : fault === 'throws')
			if (kind === 'code') {
				expect(done).toMatchObject({ result: 'copied', out: CODE, marked: false })
			} else if (!markFails) {
				expect(done).toMatchObject({ result: kind === 'file' ? 'saved' : 'copied', marked: true })
			} else if (mode === 'server') {
				// Refused: nothing on the clipboard and no file, and the chat says so.
				expect(done).toEqual({ result: kind === 'file' ? strings.exportRefused : 'refused' })
				if (kind === 'copy') {
					expect(run.host.chat.turns.at(-1)!.copyStatus).toBe(strings.copyRefused)
				}
				expect(run.warn.mock.calls.map((call) => String(call[0]))).toContain(`Fadenstack Agent: a ${kind === 'file' ? 'saved chat' : 'copied answer'} was refused, because its AI mark could not be signed.`)
			} else {
				// The own AI: it leaves without its mark, and the panel says so.
				expect(done).toMatchObject({ result: kind === 'file' ? 'saved' : 'copied', marked: false })
			}
			expect(run.host.copyNotes.unmarked).toBe(markFails && mode === 'own' ? 1 : 0)
			expect(JSON.stringify(run.warn.mock.calls)).not.toContain('budget')
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it.each(['records503', 'recordsLost', 'nextcloudGone', 'throws'] as Fault[])('copies and saves with the mark again with the same buttons once the server signs again, after %s', async (fault) => {
		const run = fixture('server', LONG)
		try {
			await run.start()
			await run.host.send('What does the report say?')
			run.state.fault = fault
			expect(await run.act('copy')).toEqual({ result: 'refused' })
			expect(await run.act('file')).toEqual({ result: strings.exportRefused })
			run.state.fault = 'signs'
			expect(await run.act('copy')).toMatchObject({ result: 'copied', marked: true })
			expect(await run.act('file')).toMatchObject({ result: 'saved', marked: true })
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it.each(['records503', 'recordsLost', 'nextcloudGone'] as Fault[])('logs exactly one line for each copy and saved chat refused without its signed record (%s)', async (fault) => {
		const run = fixture('server', SHORT)
		try {
			await run.start()
			await run.host.send('What does the report say?')
			run.state.fault = fault
			expect(await run.act('copy')).toEqual({ result: 'refused' })
			expect(await run.act('file')).toEqual({ result: strings.exportRefused })
			const ours = run.warn.mock.calls.map((call) => String(call[0])).filter((line) => line.startsWith('Fadenstack Agent:'))
			expect(ours).toEqual([
				'Fadenstack Agent: a copied answer was refused, because its AI mark could not be signed.',
				'Fadenstack Agent: a saved chat was refused, because its AI mark could not be signed.',
			])
			expect(run.host.copyNotes.unmarked).toBe(0)
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it('keeps the organisation\'s own refusal: a long answer without a watermark is refused, a short one is copied with its mark', async () => {
		const long = fixture('server', LONG, { on_missing: 'refuse' })
		try {
			await long.start()
			await long.host.send('What does the report say?')
			expect(await long.act('copy')).toEqual({ result: 'refused' })
			expect(long.warn.mock.calls.join('\n')).not.toContain('was refused, because its AI mark could not be signed')
		} finally { long.host.stop(); await long.host.dispose() }
		vi.restoreAllMocks()
		const short = fixture('server', SHORT, { on_missing: 'refuse' })
		try {
			await short.start()
			await short.host.send('What does the report say?')
			expect(await short.act('copy')).toMatchObject({ result: 'copied', marked: true })
		} finally { short.host.stop(); await short.host.dispose() }
	})

	it('has the AI-mark texts in every language, none falling back to English', () => {
		const en = nextcloudLanguages.en!
		for (const language of ['de', 'es', 'fr', 'zh-Hans']) {
			const words = nextcloudLanguages[language]!
			expect(words.copyRefused).not.toBe(en.copyRefused)
			expect(words.exportRefused).not.toBe(en.exportRefused)
		}
		const notes = ['No AI mark: it could not be signed. Where you use the text, say that it is AI-generated.', 'No AI mark: your organisation\'s server adds no AI marks. Where you use the text, say that it is AI-generated.']
		for (const language of ['de', 'es', 'fr', 'zh_CN']) {
			const { translations } = JSON.parse(readFileSync(`l10n/${language}.json`, 'utf8')) as { translations: Record<string, string> }
			for (const note of notes) {
				expect(translations[note], `${language}: ${note}`).toBeTruthy()
				expect(translations[note]).not.toBe(note)
			}
			expect(Object.keys(translations).filter((key) => key.startsWith('This copy has no AI mark'))).toEqual([])
		}
	})

	it('says "Not copied" and "Not saved" without naming the organisation, in five languages', () => {
		for (const language of ['en', 'de', 'es', 'fr', 'zh-Hans']) {
			const words = nextcloudLanguages[language]!
			expect(words.copyRefused).not.toMatch(/organi[sz]ation|Organisation|organización|组织/)
			expect(words.exportRefused).not.toMatch(/organi[sz]ation|Organisation|organización|组织/)
		}
	})
})

const NO_MARKS_LINE = (what: string) => `Fadenstack Agent: ${what} left without its AI mark, because the organisation's server adds no AI marks.`

describe('the organisation\'s server adds no AI marks', () => {
	it.each([['copy', SHORT], ['copy', LONG], ['file', SHORT], ['file', LONG], ['code', SHORT]] as [Kind, string][])('lets a %s go without its mark, with the note that names the cause', async (kind, answer) => {
		const run = fixture('server', answer)
		try {
			await run.start()
			await run.host.send('What does the report say?')
			run.state.fault = 'noMarks'
			const done = await run.act(kind)
			if (kind === 'code') {
				expect(done).toMatchObject({ result: 'copied', out: CODE, marked: false })
				expect(run.host.copyNotes.unmarked).toBe(0)
				return
			}
			expect(done).toMatchObject({ result: kind === 'file' ? 'saved' : 'copied', marked: false })
			expect(run.host.copyNotes).toEqual({ unmarked: 1, cause: 'server' })
			expect(run.warn.mock.calls.map((call) => String(call[0]))).toEqual([NO_MARKS_LINE(kind === 'file' ? 'a saved chat' : 'a copied answer')])
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it.each(['otherCode', 'emptyBody', 'proxyPage', 'records503', 'recordsLost'] as Fault[])('refuses as before for any other answer to the signing: %s', async (fault) => {
		const run = fixture('server', SHORT)
		try {
			await run.start()
			await run.host.send('What does the report say?')
			run.state.fault = fault
			expect(await run.act('copy')).toEqual({ result: 'refused' })
			expect(await run.act('file')).toEqual({ result: strings.exportRefused })
			expect(run.host.copyNotes.unmarked).toBe(0)
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it('asks the server anew for each copy: no marks, marks again, no marks', async () => {
		const run = fixture('server', SHORT)
		try {
			await run.start()
			await run.host.send('What does the report say?')
			run.state.fault = 'noMarks'
			expect(await run.act('copy')).toMatchObject({ result: 'copied', marked: false })
			run.state.fault = 'signs'
			expect(await run.act('copy')).toMatchObject({ result: 'copied', marked: true })
			expect(await run.act('file')).toMatchObject({ result: 'saved', marked: true })
			expect(run.host.copyNotes.unmarked).toBe(1)
			run.state.fault = 'records503'
			expect(await run.act('copy')).toEqual({ result: 'refused' })
			run.state.fault = 'noMarks'
			expect(await run.act('file')).toMatchObject({ result: 'saved', marked: false })
			expect(run.host.copyNotes).toEqual({ unmarked: 2, cause: 'server' })
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it('lets a copy go with the note when its policy was "refuse" before the server stopped adding marks, as the SDK does', async () => {
		const run = fixture('server', SHORT, { on_missing: 'refuse' })
		try {
			await run.start()
			await run.host.send('What does the report say?')
			expect(await run.act('copy')).toMatchObject({ result: 'copied', marked: true })
			run.state.fault = 'noMarks'
			expect(await run.act('copy')).toMatchObject({ result: 'copied', marked: false })
			expect(run.host.copyNotes).toMatchObject({ unmarked: 1, cause: 'server' })
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it('after the rule "refuse", then "adds no AI marks": a copy and a saved chat go, with one message each, the panel\'s note', async () => {
		const run = fixture('server', SHORT, { on_missing: 'refuse' })
		try {
			await run.start()
			await run.host.send('What does the report say?')
			expect(await run.act('copy')).toMatchObject({ result: 'copied', marked: true })
			run.state.fault = 'noMarks'
			expect(await run.act('copy')).toMatchObject({ result: 'copied', marked: false })
			expect(run.host.chat.turns.at(-1)!.copyStatus).toBe(strings.copied)
			expect(await run.act('file')).toMatchObject({ result: 'saved', marked: false })
			expect(run.host.chat.error).toBeFalsy()
			expect(run.host.copyNotes).toMatchObject({ unmarked: 2, cause: 'server' })
			const ours = run.warn.mock.calls.map((call) => String(call[0])).filter((line) => line.startsWith('Fadenstack Agent:'))
			expect(ours).toEqual([
				'Fadenstack Agent: a copied answer left without its AI mark, because the organisation\'s server adds no AI marks.',
				'Fadenstack Agent: a saved chat left without its AI mark, because the organisation\'s server adds no AI marks.',
			])
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it('does not let a copy go on the answer to another copy, when its own session check fails first', async () => {
		const run = fixture('server', SHORT)
		try {
			await run.start()
			await run.host.send('What does the report say?')
			const sleep = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms))
			const noMarks = () => Response.json({ error: { type: 'provenance_unavailable', message: 'Content provenance is not switched on here.', param: null, code: 'provenance_off' } }, { status: 503 })
			// While the first copy's signing waits for its answer ("adds no AI marks"), the session check of the second
			// copy's signing gets no answer, after a while: by then the first copy is done, its answer in hand.
			let waiting = false
			let left!: () => void
			const firstLeft = new Promise<void>((resolve) => {
				left = resolve
			})
			run.state.check = async () => {
				if (waiting) {
					await sleep(120)
					throw lost()
				}
			}
			run.state.records = async () => {
				waiting = true
				left()
				await sleep(30)
				waiting = false
				return noMarks()
			}
			const copy = () => run.host.agent.markCopy({ text: SHORT, html: `<p>${SHORT}</p>` })
			const one = copy()
			await firstLeft
			const [first, second] = await Promise.all([one, copy()])
			expect(first).toMatchObject({ marked: false })
			expect(first.refused).not.toBe(true)
			expect(second).toMatchObject({ marked: false, refused: true })
			expect(run.host.copyNotes.unmarked).toBe(1)
		} finally { run.state.check = undefined; run.host.stop(); await run.host.dispose() }
	})

	it('leaves the own AI as it is: this browser signs', async () => {
		const run = fixture('own', SHORT)
		try {
			await run.start()
			await run.host.send('What does the report say?')
			run.state.fault = 'noMarks'
			expect(await run.act('copy')).toMatchObject({ result: 'copied', marked: true })
			expect(await run.act('file')).toMatchObject({ result: 'saved', marked: true })
			expect(run.host.copyNotes.unmarked).toBe(0)
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it('shows the note with its cause in the panel, and the own AI\'s note with its own', async () => {
		const run = fixture('server', SHORT)
		const root = document.createElement('div')
		document.body.append(root)
		const app = createApp(AgentChat, { host: markRaw(run.host) })
		app.mount(root)
		try {
			await run.start()
			await run.host.send('What does the report say?')
			await nextTick()
			expect(root.querySelector('.fadenstack-copy-note')).toBeNull()
			run.state.fault = 'noMarks'
			await run.act('copy')
			await nextTick()
			const note = root.querySelector<HTMLElement>('.fadenstack-copy-note')!
			expect(note.getAttribute('role')).toBe('alert')
			expect(note.textContent).toContain('No AI mark: your organisation\'s server adds no AI marks.')
			expect(note.textContent).not.toContain('it could not be signed')
			run.host.copyNotes.cause = 'browser'
			run.host.copyNotes.unmarked++
			await nextTick()
			expect(root.querySelector('.fadenstack-copy-note')!.textContent).toContain('No AI mark: it could not be signed.')
		} finally { app.unmount(); root.remove(); run.host.stop(); await run.host.dispose() }
	})
})

describe('the organisation\'s policy "refuse", never read because its route fails from the start', () => {
	it.each([
		['503', 'records503'], ['no connection', 'recordsLost'],
	].flatMap(([name, fault]) => [['short', SHORT], ['long', LONG]].map(([length, answer]) => [name, length, fault as Fault, answer!] as const)))('refuses the copy and the saved chat with %s, %s answer, and the clipboard stays empty', async (_name, _length, fault, answer) => {
		const run = fixture('server', answer, { on_missing: 'refuse' })
		run.state.policyFault = fault
		try {
			await run.start()
			await run.host.send('What does the report say?')
			run.state.fault = fault
			expect(await run.act('copy')).toEqual({ result: 'refused' })
			expect(await run.act('file')).toEqual({ result: strings.exportRefused })
			expect(run.clipboard.write).not.toHaveBeenCalled()
			expect(run.clipboard.writeText).not.toHaveBeenCalled()
			expect(run.saved).toHaveLength(0)
			expect(run.host.copyNotes.unmarked).toBe(0)
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it.each([['short', SHORT], ['long', LONG]])('lets the copy and the saved chat go with the note when both routes say the server adds no AI marks, %s answer', async (_length, answer) => {
		const run = fixture('server', answer, { on_missing: 'refuse' })
		run.state.policyFault = 'noMarks'
		try {
			await run.start()
			await run.host.send('What does the report say?')
			run.state.fault = 'noMarks'
			expect(await run.act('copy')).toMatchObject({ result: 'copied', marked: false })
			expect(await run.act('file')).toMatchObject({ result: 'saved', marked: false })
			expect(run.host.copyNotes).toEqual({ unmarked: 2, cause: 'server' })
		} finally { run.host.stop(); await run.host.dispose() }
	})
})

/** A browser's IndexedDB that names each database opened and opens none: what the panel would keep, it cannot. */
function recordingIndexedDb(opened: string[]) {
	const request = (fail: boolean) => {
		const r: { error: DOMException | null, result: unknown, onsuccess: ((event: unknown) => void) | null, onerror: ((event: unknown) => void) | null, onblocked: ((event: unknown) => void) | null, onupgradeneeded: ((event: unknown) => void) | null } =
			{ error: null, result: undefined, onsuccess: null, onerror: null, onblocked: null, onupgradeneeded: null }
		setTimeout(() => {
			if (fail) {
				r.error = new DOMException('The browser did not open the database.', 'UnknownError')
				r.onerror?.({})
			} else {
				r.onsuccess?.({ oldVersion: 0 })
			}
		}, 0)
		return r
	}
	return {
		open: (name: string) => {
			opened.push(name)
			return request(true)
		},
		deleteDatabase: () => request(false),
		databases: async () => [],
	}
}

describe('the own AI, when this browser cannot sign a copy', () => {
	it('lets the copy and the saved chat go with one message, the panel\'s note: the button says "Copied", the chat shows no error', async () => {
		const run = fixture('own', SHORT)
		try {
			await run.start()
			await run.host.send('What does the report say?')
			vi.spyOn(crypto.subtle, 'generateKey').mockRejectedValue(new Error('WebCrypto unavailable'))
			expect(await run.act('copy')).toMatchObject({ result: 'copied', marked: false })
			expect(run.host.chat.turns.at(-1)!.copyStatus).toBe(strings.copied)
			expect(await run.act('file')).toMatchObject({ result: 'saved', marked: false })
			expect(run.host.chat.error).toBeFalsy()
			expect(run.host.copyNotes).toMatchObject({ unmarked: 2, cause: 'browser' })
			const ours = run.warn.mock.calls.map((call) => String(call[0])).filter((line) => line.startsWith('Fadenstack Agent:'))
			expect(ours).toEqual([
				'Fadenstack Agent: a copied answer left without its AI mark, because this browser could not sign it.',
				'Fadenstack Agent: a saved chat left without its AI mark, because this browser could not sign it.',
			])
		} finally { run.host.stop(); await run.host.dispose() }
	})
})

describe('the organisation\'s marking rule, kept for this panel only', () => {
	it.each(['server', 'own'] as Mode[])('%s mode: no database for the marking rule is made or written, after a copy, a saved chat and a sign-out', async (mode) => {
		const opened: string[] = []
		vi.stubGlobal('indexedDB', recordingIndexedDb(opened))
		const run = fixture(mode, SHORT)
		try {
			await run.start()
			await run.host.send('What does the report say?')
			await run.act('copy')
			await run.act('file')
		} finally { run.host.stop(); await run.host.dispose() }
		expect(opened.filter((name) => name.startsWith('fadenstack-provenance-policy'))).toEqual([])
	})

	it.each(['records503', 'recordsLost'] as Fault[])('refuses a copy and a saved chat without their signed record, when no rule was ever read (%s)', async (fault) => {
		const run = fixture('server', SHORT)
		try {
			// The organisation's rule never comes: its route fails from the start, and nothing was kept before.
			run.state.policyFault = fault
			await run.start()
			await run.host.send('What does the report say?')
			run.state.fault = fault
			expect(await run.act('copy')).toEqual({ result: 'refused' })
			expect(await run.act('file')).toEqual({ result: strings.exportRefused })
			expect(run.host.copyNotes.unmarked).toBe(0)
		} finally { run.host.stop(); await run.host.dispose() }
	})
})

describe('the server answers a signing, but without a valid record', () => {
	it.each([
		['JSON without a record', () => Response.json({ signed: true })],
		['a record without a valid id', () => Response.json({ record: { id: 'not-a-record' }, signature: 'x', timestamp: null })],
		['a page in HTML', () => new Response('<html><body>Please sign in.</body></html>', { status: 200, headers: { 'content-type': 'text/html' } })],
	])('refuses the copy and the saved chat, with one console line each: %s', async (_name, answer) => {
		const run = fixture('server', SHORT)
		try {
			await run.start()
			await run.host.send('What does the report say?')
			run.state.records = async () => answer()
			expect(await run.act('copy')).toEqual({ result: 'refused' })
			expect(await run.act('file')).toEqual({ result: strings.exportRefused })
			const ours = run.warn.mock.calls.map((call) => String(call[0])).filter((line) => line.startsWith('Fadenstack Agent:'))
			expect(ours).toEqual([
				'Fadenstack Agent: a copied answer was refused, because its AI mark could not be signed.',
				'Fadenstack Agent: a saved chat was refused, because its AI mark could not be signed.',
			])
			expect(run.host.copyNotes.unmarked).toBe(0)
		} finally { run.host.stop(); await run.host.dispose() }
	})
})

describe('a table saved as CSV, which cannot carry the mark', () => {
	// Long enough to need its record: a very small table is exempt and would go either way.
	const TABLE = [
		'| Month | Travel | Note |', '|---|---|---|',
		...Array.from({ length: 40 }, (_, i) => `| ${i + 1} | ${100 + i} | The budget for travel went up again in month ${i + 1}. |`),
	].join('\n')

	/** Clicks the chat's own "Download CSV" button under the table, and waits for its save; the CSV saved, if any. */
	async function saveCsv(run: ReturnType<typeof fixture>, root: HTMLElement): Promise<string | undefined> {
		const before = run.saved.length
		const button = [...root.querySelectorAll<HTMLButtonElement>('button')].find((b) => b.getAttribute('aria-label') === run.host.chat.strings.downloadCsv)
		expect(button).toBeDefined()
		const saving: Promise<string>[] = []
		const download = MarkdownPart.prototype.downloadTableCsv
		const spy = vi.spyOn(MarkdownPart.prototype, 'downloadTableCsv').mockImplementation(function (this: MarkdownPart, ...args: Parameters<typeof download>) {
			const result = download.apply(this, args)
			saving.push(result)
			return result
		})
		try {
			button!.click()
			expect(saving).toHaveLength(1)
			const result = await saving[0]!
			expect(result).toBe(run.saved.length > before ? 'saved' : 'refused')
		} finally { spy.mockRestore() }
		return run.saved.length > before ? textOf(run.saved.at(-1)!) : undefined
	}

	async function withPanel(mode: Mode, body: (run: ReturnType<typeof fixture>, root: HTMLElement) => Promise<void>) {
		const run = fixture(mode, TABLE)
		const root = document.createElement('div')
		document.body.append(root)
		const app = createApp(AgentChat, { host: markRaw(run.host) })
		app.mount(root)
		try {
			await run.start()
			await run.host.send('Show the budget as a table.')
			await nextTick()
			await body(run, root)
		} finally { app.unmount(); root.remove(); run.host.stop(); await run.host.dispose() }
	}
	const ours = (run: ReturnType<typeof fixture>) => run.warn.mock.calls.map((call) => String(call[0])).filter((line) => line.startsWith('Fadenstack Agent:'))

	it.each(['server', 'own'] as Mode[])('%s mode: goes as it is with its signed record, without a note or a console line', (mode) => withPanel(mode, async (run, root) => {
		const csv = await saveCsv(run, root)
		expect(csv).toContain('Month,Travel,Note')
		expect(csv).toContain('The budget for travel went up again in month 40.')
		expect(run.host.copyNotes.unmarked).toBe(0)
		expect(ours(run)).toEqual([])
	}))

	it.each(['records503', 'recordsLost', 'nextcloudGone'] as Fault[])('server mode: is refused without its signed record, with one console line (%s)', (fault) => withPanel('server', async (run, root) => {
		run.state.fault = fault
		expect(await saveCsv(run, root)).toBeUndefined()
		expect(run.host.copyNotes.unmarked).toBe(0)
		expect(ours(run)).toEqual(['Fadenstack Agent: a saved table was refused, because its AI mark could not be signed.'])
	}))

	it('server mode: is refused when the marking gives no record for it', () => withPanel('server', async (run, root) => {
		const markCopy = vi.mocked(FadenstackAgent.prototype.markCopy).getMockImplementation()!
		vi.mocked(FadenstackAgent.prototype.markCopy).mockImplementation(async function (this: FadenstackAgent, ...args: Parameters<typeof markCopy>) {
			const { recordId: _recordId, ...marked } = await markCopy.apply(this, args)
			return marked
		})
		expect(await saveCsv(run, root)).toBeUndefined()
		expect(ours(run)).toEqual(['Fadenstack Agent: a saved table was refused, because its AI mark could not be signed.'])
	}))

	it('server mode: goes with the panel\'s note when the server adds no AI marks', () => withPanel('server', async (run, root) => {
		run.state.fault = 'noMarks'
		expect(await saveCsv(run, root)).toContain('Month,Travel,Note')
		expect(run.host.copyNotes).toMatchObject({ unmarked: 1, cause: 'server' })
		expect(ours(run)).toEqual(['Fadenstack Agent: a saved table left without its AI mark, because the organisation\'s server adds no AI marks.'])
	}))

	it('own mode: goes with the panel\'s note when this browser cannot sign it', () => withPanel('own', async (run, root) => {
		vi.spyOn(crypto.subtle, 'generateKey').mockRejectedValue(new Error('WebCrypto unavailable'))
		expect(await saveCsv(run, root)).toContain('Month,Travel,Note')
		expect(run.host.copyNotes).toMatchObject({ unmarked: 1, cause: 'browser' })
		expect(ours(run)).toEqual(['Fadenstack Agent: a saved table left without its AI mark, because this browser could not sign it.'])
	}))
})
