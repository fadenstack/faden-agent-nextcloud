import type { OwnPdfWorker } from './pdf-core.ts'

import { getDocument, PDFWorker } from 'pdfjs-dist'
import workerUrl from 'pdfjs-dist/build/pdf.worker.min.mjs?url'
import { extractPdfWith } from './pdf-core.ts'

const failure = (cause?: unknown) => new Error('The PDF could not be read: the browser\'s PDF worker failed.', { cause })

/** The app starts the worker itself. PDF.js would otherwise read on the page's own thread when its worker fails. */
function startWorker(): OwnPdfWorker {
	let worker: Worker
	try {
		worker = new Worker(workerUrl, { type: 'module' })
	} catch (error) {
		throw failure(error)
	}
	const failed = new Promise<never>((_resolve, reject) => {
		worker.addEventListener('error', () => reject(failure()))
		worker.addEventListener('messageerror', () => reject(failure()))
	})
	const pdf = PDFWorker.create({ port: worker })
	return {
		pdf,
		failed,
		end() {
			worker.terminate()
			pdf.destroy()
		},
	}
}

/** Mozilla's maintained extractor; no custom PDF parser or external document service. */
export async function extractPdf(bytes: Uint8Array, signal: AbortSignal) {
	return extractPdfWith(getDocument, bytes, signal, startWorker)
}
