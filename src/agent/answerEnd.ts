import { FadenstackStreamError } from '@fadenstack/client'

const LF = 0x0a
const CR = 0x0d

/**
 * Follows the events of a `text/event-stream` answer across chunk borders, by the WHATWG rules the SDK reads them by
 * (`event:` and `data:` lines, comments, any line ending), and notes how the answer ends.
 */
class AnswerEnd {
	readonly #decoder = new TextDecoder()
	/** The parts of a line still without its end. */
	#line: Uint8Array[] = []
	/** The last byte was a CR: a LF right after it ends the same line. */
	#cr = false
	#name = ''
	#data: string[] = []
	#done = false
	#finished = false
	#error = false

	/** Reads a chunk: -1, or where to cut it, before the line end that would hand the SDK a `length` event. */
	read(chunk: Uint8Array): number {
		let start = 0
		for (let i = 0; i < chunk.length; i++) {
			const byte = chunk[i]
			if (this.#cr) {
				this.#cr = false
				if (byte === LF) {
					start = i + 1
					continue
				}
			}
			if (byte !== LF && byte !== CR) {
				continue
			}
			this.#cr = byte === CR
			const line = this.#take(chunk.subarray(start, i))
			start = i + 1
			if (this.#lineEnded(line)) {
				return i
			}
		}
		if (start < chunk.length) {
			this.#line.push(chunk.slice(start))
		}
		return -1
	}

	/** The stream ended: true when the answer is not whole. An event without its blank line counts, as the SDK reads it. */
	close(): boolean {
		const rest = this.#take(new Uint8Array())
		let cut = false
		if (rest !== '') {
			cut = this.#lineEnded(rest)
		}
		cut ||= this.#lineEnded('')
		return !this.#error && (cut || (!this.#done && !this.#finished))
	}

	#take(last: Uint8Array): string {
		const parts = [...this.#line, last]
		this.#line = []
		const bytes = new Uint8Array(parts.reduce((sum, part) => sum + part.length, 0))
		let at = 0
		for (const part of parts) {
			bytes.set(part, at)
			at += part.length
		}
		// A line end is never part of a UTF-8 character, so each line decodes on its own.
		return this.#decoder.decode(bytes)
	}

	/** One line: true when it is the blank line that ends a `length` event. */
	#lineEnded(line: string): boolean {
		if (line === '') {
			const cut = this.#event()
			this.#name = ''
			this.#data = []
			return cut
		}
		if (line.startsWith(':')) {
			return false
		}
		const colon = line.indexOf(':')
		const field = colon < 0 ? line : line.slice(0, colon)
		let value = colon < 0 ? '' : line.slice(colon + 1)
		if (value.startsWith(' ')) {
			value = value.slice(1)
		}
		if (field === 'event') {
			this.#name = value
		} else if (field === 'data') {
			this.#data.push(value)
		}
		return false
	}

	/** One event: notes `[DONE]`, a finish reason and an error; true for a finish reason `length`. */
	#event(): boolean {
		if (this.#data.length === 0 || (this.#name !== '' && this.#name !== 'message')) {
			return false
		}
		const data = this.#data.join('\n')
		if (data === '[DONE]') {
			this.#done = true
			return false
		}
		if (!data.includes('finish_reason') && !data.includes('error')) {
			return false
		}
		let root: unknown
		try {
			root = JSON.parse(data)
		} catch {
			return false // the SDK refuses it itself
		}
		if (root === null || typeof root !== 'object' || Array.isArray(root)) {
			return false
		}
		const answer = root as { choices?: unknown, error?: unknown, object?: unknown }
		const choices = Array.isArray(answer.choices) ? answer.choices as unknown[] : []
		if (choices.length === 0 && ((answer.error !== undefined && answer.error !== null) || answer.object === 'error')) {
			this.#error = true
			return false
		}
		let cut = false
		for (const choice of choices) {
			const reason = choice !== null && typeof choice === 'object' ? (choice as { finish_reason?: unknown }).finish_reason : undefined
			if (typeof reason === 'string' && reason !== '') {
				this.#finished = true
				cut ||= reason === 'length'
			}
		}
		return cut
	}
}

/** The SDK's own error for an answer that broke off; the panel says "The answer broke off. Try again." in its language. */
function brokeOff(): FadenstackStreamError {
	const error = new FadenstackStreamError('The answer broke off before its end.', 'incomplete_answer')
	error.fromEndpoint = true
	return error
}

/**
 * A streamed chat answer that stops before its end shows as broken off, not as a whole answer. Without a finish reason
 * and without `[DONE]`, or with the finish reason `length` (the service's length limit), the stream ends with an error
 * for the SDK: the person sees "The answer broke off. Try again." and keeps the text that came. Every byte goes on
 * unchanged and at once, with one exception: the event that says `length` is held back, since the SDK would end the
 * turn on it and run a tool call cut by the limit. Stop stays Stop, and an error event of the service or the relay
 * stays as it is (ASVS 5.0 V16.5.3: a failed answer is not taken as a good one).
 */
export function checkedAnswer(response: Response, signal: AbortSignal): Response {
	const type = response.headers.get('content-type') ?? ''
	if (!response.ok || response.status === 204 || response.status === 205 || !response.body || !/^\s*text\/event-stream\b/i.test(type)) {
		return response
	}
	const upstream = response.body.getReader()
	const end = new AnswerEnd()
	const body = new ReadableStream<Uint8Array>({
		async pull(controller) {
			let next: ReadableStreamReadResult<Uint8Array>
			try {
				next = await upstream.read()
			} catch (error) {
				// A cut connection or Stop: the error goes on as it came.
				controller.error(error)
				return
			}
			if (next.done) {
				if (!signal.aborted && end.close()) {
					controller.error(brokeOff())
				} else {
					controller.close()
				}
				return
			}
			const cut = end.read(next.value)
			if (cut < 0) {
				controller.enqueue(next.value)
				return
			}
			// The pull serves a read that waits (highWaterMark 0), so the bytes before the cut reach the SDK before the error.
			if (cut > 0) {
				controller.enqueue(next.value.subarray(0, cut))
			}
			controller.error(brokeOff())
			upstream.cancel().catch(() => undefined)
		},
		cancel(reason) {
			return upstream.cancel(reason)
		},
	}, { highWaterMark: 0 })
	return new Response(body, { status: response.status, statusText: response.statusText, headers: response.headers })
}
