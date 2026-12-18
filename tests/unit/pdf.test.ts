import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import type { getDocument } from 'pdfjs-dist'
import { extractPdfWith, type OwnPdfWorker } from '../../src/integrations/nextcloud/pdf-core.ts'
import type * as PdfEntry from '../../src/integrations/nextcloud/pdf.ts'

// A stand-in for PDF.js and its worker, and a stand-in clock. No real PDF and no real worker runs here.
const ports = vi.hoisted(() => ({ workers: [] as StandInWorker[], documents: [] as { worker: unknown }[], answer: undefined as undefined | (() => Promise<unknown>) }))
interface StandInWorker { url: string; options: unknown; terminate: ReturnType<typeof vi.fn>; emit(type: string): void }
vi.mock('pdfjs-dist/build/pdf.worker.min.mjs?url', () => ({ default: '/apps/fadenstack_agent/js/pdf.worker.mjs' }))
vi.mock('pdfjs-dist', () => ({
	PDFWorker: { create: ({ port }: { port: unknown }) => ({ port, destroy: vi.fn() }) },
	getDocument: (source: { worker: unknown }) => {
		ports.documents.push(source)
		return { promise: ports.answer!(), destroy: () => new Promise(() => {}) }
	},
}))

const never = () => new Promise<never>(() => {})
const bytes = () => new Uint8Array([37, 80, 68, 70])
function document(pages: string[]) {
	return { numPages: pages.length, getPage: async (page: number) => ({ getTextContent: async () => ({ items: [{ str: pages[page - 1]!, hasEOL: true }] }), cleanup: vi.fn() }) }
}
/** PDF.js as the app uses it. Its destroy() waits for the worker's answer, so here it never ends. */
function loader(answer: () => Promise<unknown>) {
	const load = vi.fn(() => ({ promise: answer(), destroy: never }))
	return load as typeof load & typeof getDocument
}
function standIn() {
	let fail!: (error: Error) => void
	const worker = { pdf: {} as OwnPdfWorker['pdf'], failed: new Promise<never>((_resolve, reject) => { fail = reject }), end: vi.fn() }
	return { start: vi.fn(() => worker), worker, fail }
}
/** What a call did so far, without waiting for it. */
function watch<T>(call: Promise<T>) {
	const seen: { value?: T; error?: unknown; settled: boolean } = { settled: false }
	call.then(value => { seen.value = value; seen.settled = true }, (error: unknown) => { seen.error = error; seen.settled = true })
	return seen
}
const tick = () => vi.advanceTimersByTimeAsync(0)

beforeEach(() => { vi.useFakeTimers() })
// The queue is shared by all calls, as in the app: let an ended worker's wait run out before the next test.
afterEach(async () => { await vi.runAllTimersAsync(); vi.useRealTimers(); vi.unstubAllGlobals() })

describe('reading a PDF: its own worker, ended at Stop and at the limit', () => {
	it('returns the text and ends the worker', async () => {
		const { start, worker } = standIn()
		const result = await extractPdfWith(loader(async () => document(['First page', 'Second page'])), bytes(), new AbortController().signal, start)
		expect(result).toMatchObject({ partial: false, processedPages: 2, totalPages: 2 })
		expect(result.text).toContain('[Page 2]\nSecond page')
		expect(worker.end).toHaveBeenCalledOnce()
	})

	it('Stop ends the call and the worker at once, while the worker is busy', async () => {
		const { start, worker } = standIn()
		const stop = new AbortController()
		const call = watch(extractPdfWith(loader(never), bytes(), stop.signal, start))
		await tick()
		expect(call.settled).toBe(false)
		stop.abort(new DOMException('Stopped', 'AbortError'))
		await tick()
		expect(call.error).toMatchObject({ name: 'AbortError', message: 'Stopped' })
		expect(worker.end).toHaveBeenCalledOnce()
	})

	it('ends after 10 seconds with a message, also between two pages', async () => {
		for (const answer of [never, async () => ({ numPages: 50, getPage: async () => ({ getTextContent: never, cleanup: vi.fn() }) })]) {
			const { start, worker } = standIn()
			const call = watch(extractPdfWith(loader(answer), bytes(), new AbortController().signal, start))
			await vi.advanceTimersByTimeAsync(9999)
			expect(call.settled).toBe(false)
			await vi.advanceTimersByTimeAsync(1)
			expect(call.error).toMatchObject({ message: 'Reading this PDF took longer than 10 seconds, so it was stopped.' })
			expect(worker.end).toHaveBeenCalledOnce()
			await vi.advanceTimersByTimeAsync(2500)
		}
	})

	it('the limit is for the whole file, not for each page', async () => {
		const { start } = standIn()
		const slow = { numPages: 50, getPage: async () => ({ getTextContent: () => new Promise(resolve => { setTimeout(() => resolve({ items: [{ str: 'x', hasEOL: false }] }), 3000) }), cleanup: vi.fn() }) }
		const call = watch(extractPdfWith(loader(async () => slow), bytes(), new AbortController().signal, start))
		await vi.advanceTimersByTimeAsync(10000)
		expect(call.error).toMatchObject({ message: expect.stringContaining('10 seconds') })
	})

	it('a failed worker ends the call with its error', async () => {
		const { start, worker, fail } = standIn()
		const call = watch(extractPdfWith(loader(never), bytes(), new AbortController().signal, start))
		await tick()
		fail(new Error('worker failed'))
		await tick()
		expect(call.error).toMatchObject({ message: 'worker failed' })
		expect(worker.end).toHaveBeenCalledOnce()
	})

	it('a worker that cannot start ends the call, and the next PDF is read', async () => {
		const blocked = watch(extractPdfWith(loader(never), bytes(), new AbortController().signal, () => { throw new Error('no worker') }))
		await tick()
		expect(blocked.error).toMatchObject({ message: 'no worker' })
		expect((await extractPdfWith(loader(async () => document(['Next'])), bytes(), new AbortController().signal, standIn().start)).text).toContain('Next')
	})

	it('reads one PDF at a time, each with its own 10 seconds', async () => {
		const first = standIn(), second = standIn()
		const one = watch(extractPdfWith(loader(never), bytes(), new AbortController().signal, first.start))
		const two = watch(extractPdfWith(loader(never), bytes(), new AbortController().signal, second.start))
		await vi.advanceTimersByTimeAsync(9999)
		expect(first.start).toHaveBeenCalledOnce()
		expect(second.start).not.toHaveBeenCalled()
		await vi.advanceTimersByTimeAsync(1)
		expect(one.settled).toBe(true)
		// The browser may still be ending the first worker; the second one starts after that.
		expect(second.start).not.toHaveBeenCalled()
		await vi.advanceTimersByTimeAsync(2500)
		expect(second.start).toHaveBeenCalledOnce()
		await vi.advanceTimersByTimeAsync(9999)
		expect(two.settled).toBe(false)
		await vi.advanceTimersByTimeAsync(1)
		expect(two.error).toMatchObject({ message: expect.stringContaining('10 seconds') })
	})

	it('Stop ends a waiting call at once; the one after it still waits for the PDF being read', async () => {
		const first = standIn(), second = standIn(), third = standIn()
		const stopFirst = new AbortController(), stopSecond = new AbortController()
		const one = watch(extractPdfWith(loader(never), bytes(), stopFirst.signal, first.start))
		const two = watch(extractPdfWith(loader(never), bytes(), stopSecond.signal, second.start))
		const three = watch(extractPdfWith(loader(async () => document(['Third'])), bytes(), new AbortController().signal, third.start))
		await tick()
		stopSecond.abort()
		await tick()
		expect(two.settled).toBe(true)
		expect(second.start).not.toHaveBeenCalled()
		expect(one.settled).toBe(false)
		expect(third.start).not.toHaveBeenCalled()
		stopFirst.abort()
		await tick()
		expect(one.settled).toBe(true)
		expect(third.start).not.toHaveBeenCalled()
		await vi.advanceTimersByTimeAsync(2500)
		expect(three.value?.text).toContain('Third')
	})

	it('after a PDF that was read to the end, the next one starts at once', async () => {
		await extractPdfWith(loader(async () => document(['One'])), bytes(), new AbortController().signal, standIn().start)
		const next = standIn()
		void watch(extractPdfWith(loader(async () => document(['Two'])), bytes(), new AbortController().signal, next.start))
		await tick()
		expect(next.start).toHaveBeenCalledOnce()
	})

	it('keeps the messages for a password, a scan and the size', async () => {
		const locked = loader(async () => { throw Object.assign(new Error('password'), { name: 'PasswordException' }) })
		await expect(extractPdfWith(locked, bytes(), new AbortController().signal, standIn().start)).rejects.toThrow('Encrypted PDFs are unsupported')
		await expect(extractPdfWith(loader(async () => document([' '])), bytes(), new AbortController().signal, standIn().start)).rejects.toThrow('no extractable text')
		const unused = standIn()
		await expect(extractPdfWith(loader(never), { byteLength: 10 * 1024 * 1024 + 1 } as Uint8Array, new AbortController().signal, unused.start)).rejects.toThrow('at most 10 MiB')
		expect(unused.start).not.toHaveBeenCalled()
	})
})

describe('the browser\'s entry', () => {
	// The first import transforms pdf.ts and its imports, which takes seconds on a busy machine. It happens once, with its
	// own time, so each test's 5 s is for the test itself: a test cut off while importing went on and reset `ports` under
	// the next one. The module keeps no state between calls.
	let extractPdf: typeof PdfEntry.extractPdf
	beforeAll(async () => {
		({ extractPdf } = await import('../../src/integrations/nextcloud/pdf.ts'))
	}, 30_000)

	function stubWorker() {
		ports.workers.length = 0
		ports.documents.length = 0
		vi.stubGlobal('Worker', class {
			listeners = new Map<string, () => void>()
			terminate = vi.fn()
			constructor(readonly url: string, readonly options: unknown) { ports.workers.push(this) }
			addEventListener(type: string, listener: () => void) { this.listeners.set(type, listener) }
			emit(type: string) { this.listeners.get(type)?.() }
		})
	}

	it('gives PDF.js the app\'s own worker and terminates it at Stop', async () => {
		stubWorker()
		ports.answer = never
		const stop = new AbortController()
		const call = watch(extractPdf(bytes(), stop.signal))
		await tick()
		expect(ports.workers).toHaveLength(1)
		expect(ports.workers[0]).toMatchObject({ url: '/apps/fadenstack_agent/js/pdf.worker.mjs', options: { type: 'module' } })
		expect(ports.documents[0]!.worker).toMatchObject({ port: ports.workers[0] })
		expect(ports.workers[0]!.terminate).not.toHaveBeenCalled()
		stop.abort()
		await tick()
		expect(call.settled).toBe(true)
		expect(ports.workers[0]!.terminate).toHaveBeenCalledOnce()
	})

	it.each(['error', 'messageerror'])('ends with a clear message when the worker reports "%s"', async type => {
		stubWorker()
		ports.answer = never
		const call = watch(extractPdf(bytes(), new AbortController().signal))
		await tick()
		ports.workers[0]!.emit(type)
		await tick()
		expect(call.error).toMatchObject({ message: 'The PDF could not be read: the browser\'s PDF worker failed.' })
		expect(ports.workers[0]!.terminate).toHaveBeenCalledOnce()
	})

	it('ends with the same message when the browser refuses the worker', async () => {
		vi.stubGlobal('Worker', class { constructor() { throw new DOMException('refused', 'SecurityError') } })
		await expect(extractPdf(bytes(), new AbortController().signal)).rejects.toThrow('the browser\'s PDF worker failed')
	})
})
