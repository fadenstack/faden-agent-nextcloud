import type { getDocument, PDFWorker } from 'pdfjs-dist'

/** The longest time for one whole PDF, from the start of its worker to the last page. */
const LIMIT_MS = 10000
/** A browser can take this long to end a busy worker. The next PDF waits for it, so that two never run side by side. */
const WORKER_END_MS = 2500

/** A PDF worker the app started itself, so that the app can also end it. */
export interface OwnPdfWorker {
	pdf: PDFWorker
	/** Rejects when the worker cannot run or fails. */
	failed: Promise<never>
	/** Ends the worker at once, whatever it is doing. */
	end: () => void
}

/** The PDFs read and waiting, in order: one at a time. */
let queue: Promise<unknown> = Promise.resolve()

type LoadingTask = ReturnType<typeof getDocument>

async function readPages(task: LoadingTask, signal: AbortSignal) {
	const pdf = await task.promise
	let text = ''
	let processedPages = 0
	let cut = false
	const pages: { page: number, text: string }[] = []
	for (let page = 1; page <= Math.min(pdf.numPages, 50); page++) {
		signal.throwIfAborted()
		const p = await pdf.getPage(page)
		const content = await p.getTextContent()
		let pageText = ''
		for (const item of content.items) {
			if ('str' in item) {
				pageText += item.str + (item.hasEOL ? '\n' : ' ')
			}
			if (pageText.length >= 50001 - text.length) {
				cut = true
				break
			}
		}
		const header = `\n[Page ${page}]\n`
		pages.push({ page, text: pageText.slice(0, Math.max(0, 50000 - text.length - header.length)) })
		text += header + pageText
		processedPages = page
		p.cleanup()
		if (text.length > 50000) {
			text = text.slice(0, 50000)
			cut = true
			break
		}
	}
	if (!pages.some((page) => page.text.trim())) {
		throw new Error('This PDF has no extractable text. Scans need OCR, which is not supported.')
	}
	return { text, pages, partial: cut || processedPages < pdf.numPages, processedPages, totalPages: pdf.numPages }
}

/**
 * Shared bounded extraction, using the maintained PDF.js entry for each platform. In the browser the app brings its own
 * worker (`startWorker`): Stop, the limit and a failed worker end the call at once, without waiting for an answer from
 * the worker. PDF.js' own destroy() waits for that answer, so a busy worker would keep the call open.
 */
export async function extractPdfWith(load: typeof getDocument, bytes: Uint8Array, signal: AbortSignal, startWorker?: () => OwnPdfWorker) {
	if (bytes.byteLength > 10 * 1024 * 1024) {
		throw new Error('PDF files must be at most 10 MiB.')
	}
	signal.throwIfAborted()
	const run = new AbortController()
	const ended = new Promise<never>((_resolve, reject) => {
		run.signal.addEventListener('abort', () => reject(run.signal.reason), { once: true })
	})
	const stop = () => run.abort(signal.reason)
	signal.addEventListener('abort', stop, { once: true })
	const before = queue
	let finished = () => {}
	const own = new Promise<void>((resolve) => {
		finished = resolve
	})
	// A call that is stopped while it waits leaves its place; the next one still waits for the PDF being read.
	queue = before.then(() => own)
	let worker: OwnPdfWorker | undefined
	let task: LoadingTask | undefined
	let timeout: ReturnType<typeof setTimeout> | undefined
	try {
		await Promise.race([before, ended])
		timeout = setTimeout(() => run.abort(new Error('Reading this PDF took longer than 10 seconds, so it was stopped.')), LIMIT_MS)
		worker = startWorker?.()
		task = load({ data: bytes, useSystemFonts: true, ...(worker ? { worker: worker.pdf } : {}) })
		return await Promise.race([readPages(task, run.signal), ended, ...(worker ? [worker.failed] : [])])
	} catch (error) {
		if (error instanceof Error && error.name === 'PasswordException') {
			throw new Error('Encrypted PDFs are unsupported. Use an unencrypted text document.', { cause: error })
		}
		throw error
	} finally {
		clearTimeout(timeout)
		signal.removeEventListener('abort', stop)
		const interrupted = run.signal.aborted
		run.abort()
		// Not awaited: see above. The worker's end frees what PDF.js holds there.
		task?.destroy().catch(() => {})
		worker?.end()
		if (worker && interrupted) {
			setTimeout(finished, WORKER_END_MS)
		} else {
			finished()
		}
	}
}
