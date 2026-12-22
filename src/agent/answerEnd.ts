import { FadenstackStreamError } from '@fadenstack/client'

const LF = 0x0a
const CR = 0x0d
const COLON = 0x3a

/**
 * The finish reasons that end an answer early, by the docs of the kinds of server Settings::KINDS names: length (every
 * kind), Mistral's model_length, max_tokens (passed on from a model's own end), error (OpenRouter, Mistral) and abort
 * (vLLM, SGLang). Compared in lower case.
 */
const BAD_ENDS: ReadonlySet<string> = new Set(['length', 'model_length', 'max_tokens', 'error', 'abort'])

/**
 * The finish reasons that end an answer with a tool call well: OpenAI and Azure OpenAI (stop, tool_calls, function_call,
 * content_filter), Ollama, LM Studio, llama.cpp, vLLM, SGLang, LiteLLM, OpenRouter and Mistral (stop, tool_calls), and
 * servers that pass a model's own end on (end_turn, eos). content_filter is the SDK's refusal, which it shows as such.
 */
const GOOD_ENDS: ReadonlySet<string> = new Set(['stop', 'tool_calls', 'function_call', 'end_turn', 'eos', 'content_filter'])

/**
 * Whether a finish reason ends an answer early. A reason in BAD_ENDS does, in any case. Another reason after text ends it
 * well, as servers of the kind "openai-compatible" have their own (eos_token, stop_sequence, completed and the like).
 * After a tool call only a reason in GOOD_ENDS does: the call of an answer that ended otherwise is not run.
 */
function endsEarly(reason: string, call: boolean): boolean {
	const end = reason.toLowerCase()
	return BAD_ENDS.has(end) || (call && !GOOD_ENDS.has(end))
}

/** The largest answer in one JSON piece the check reads, as the SDK reads an endpoint's answer (ENDPOINT_MAX_BODY_CHARS). */
const WHOLE_LIMIT = 32 * 1024 * 1024

/** The index of a choice, as the server numbers them; 0 when it gives none. */
function choiceIndex(choice: unknown): number {
	const index = choice !== null && typeof choice === 'object' ? (choice as { index?: unknown }).index : undefined
	return typeof index === 'number' ? index : 0
}

/** How one choice of an answer ends: its finish reason, and whether it calls a tool. */
function choiceEnd(choice: unknown, part: 'delta' | 'message'): { reason?: string, call: boolean } {
	if (choice === null || typeof choice !== 'object') {
		return { call: false }
	}
	const { finish_reason: reason, [part]: content } = choice as Record<string, unknown>
	const body = content !== null && typeof content === 'object' ? content as { tool_calls?: unknown, function_call?: unknown } : {}
	const call = (Array.isArray(body.tool_calls) && body.tool_calls.length > 0) || (body.function_call !== null && typeof body.function_call === 'object')
	return { ...(typeof reason === 'string' && reason !== '' ? { reason } : {}), call }
}

/**
 * Follows the events of a `text/event-stream` answer across chunk borders, by the WHATWG rules the SDK reads them by
 * (`event:` and `data:` lines, comments, any line ending), and notes how the answer ends.
 */
class AnswerEnd {
	readonly #decoder = new TextDecoder()
	/** The parts of a line still without its end. */
	#line: Uint8Array[] = []
	/** The line without its end so far is a comment: its bytes are not kept. */
	#comment = false
	/** The last byte was a CR: a LF right after it ends the same line. */
	#cr = false
	#name = ''
	#data: string[] = []
	#done = false
	#finished = false
	#error = false
	/** A tool call came. */
	#call = false
	/** The choices with a tool call that no good finish reason has closed yet: [DONE] or the end does not end them. */
	readonly #open = new Set<number>()
	/** A finish reason came that GOOD_ENDS does not know: a tool call after it ends the answer early. */
	#unknown = false

	/** Reads a chunk: -1, or where to cut it, before the line end that would hand the SDK an event that ends the answer early. */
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
			const cut = this.#ended(chunk, start, i)
			start = i + 1
			if (cut) {
				return i
			}
		}
		if (start < chunk.length) {
			this.#keep(chunk.subarray(start))
		}
		return -1
	}

	/**
	 * The line that ends at `end` of the chunk, from `start` and the parts kept before it. An empty line and a comment are
	 * neither copied nor decoded, nor is a line that comes whole in one chunk copied: a stream of keep-alive lines costs
	 * no more than reading its bytes. True as for #lineEnded.
	 */
	#ended(chunk: Uint8Array, start: number, end: number): boolean {
		if (this.#comment) {
			this.#comment = false
			return false
		}
		if (this.#line.length > 0) {
			return this.#lineEnded(this.#take(chunk.subarray(start, end)))
		}
		if (end === start) {
			return this.#lineEnded('')
		}
		if (chunk[start] === COLON) {
			return false
		}
		return this.#lineEnded(this.#decoder.decode(chunk.subarray(start, end)))
	}

	/** Keeps the start of a line that has no end yet, but not a comment's. */
	#keep(part: Uint8Array): void {
		if (this.#comment) {
			return
		}
		if (this.#line.length === 0 && part[0] === COLON) {
			this.#comment = true
			return
		}
		this.#line.push(part.slice())
	}

	/** The stream ended: true when the answer is not whole. An event without its blank line counts, as the SDK reads it. */
	close(): boolean {
		let cut = false
		if (this.#comment) {
			this.#comment = false
		} else if (this.#line.length > 0) {
			cut = this.#lineEnded(this.#take(new Uint8Array()))
		}
		cut ||= this.#lineEnded('')
		// An open tool call is cut short also after an error event: the SDK does not take every error event as one.
		return this.#open.size > 0 || (!this.#error && (cut || (!this.#done && !this.#finished)))
	}

	#take(last: Uint8Array): string {
		const bytes = joined([...this.#line, last])
		this.#line = []
		// A line end is never part of a UTF-8 character, so each line decodes on its own.
		return this.#decoder.decode(bytes)
	}

	/** One line: true when it is the blank line that ends an event that ends the answer early. */
	#lineEnded(line: string): boolean {
		if (line === '') {
			if (this.#data.length === 0 && this.#name === '') {
				return false
			}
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

	/**
	 * One event: notes `[DONE]`, a finish reason, a tool call and an error. True for an event that ends the answer early: a
	 * finish reason that does (endsEarly), a finish reason while the tool call of another choice is still open, a tool
	 * call after a finish reason that only ends text well, and `[DONE]` while a tool call is open. A tool call stays open
	 * until a good finish reason of its choice closes it, also when it comes after "stop".
	 */
	#event(): boolean {
		if (this.#data.length === 0 || (this.#name !== '' && this.#name !== 'message')) {
			return false
		}
		const data = this.#data.join('\n')
		if (data === '[DONE]') {
			this.#done = true
			return this.#open.size > 0
		}
		if (!data.includes('finish_reason') && !data.includes('error') && !data.includes('tool_calls') && !data.includes('function_call')) {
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
		let ended = false
		for (const choice of choices) {
			const index = choiceIndex(choice)
			const { reason, call } = choiceEnd(choice, 'delta')
			this.#call ||= call
			if (call) {
				this.#open.add(index)
			}
			if (reason !== undefined) {
				ended = true
				this.#finished = true
				this.#unknown ||= !GOOD_ENDS.has(reason.toLowerCase())
				// A good reason closes the open call of its choice; any other ends the answer here.
				cut ||= endsEarly(reason, this.#open.has(index))
				this.#open.delete(index)
			}
		}
		return cut || (ended && this.#open.size > 0) || (this.#call && this.#unknown)
	}
}

/** The parts as one. */
function joined(parts: Uint8Array[]): Uint8Array {
	const bytes = new Uint8Array(parts.reduce((sum, part) => sum + part.length, 0))
	let at = 0
	for (const part of parts) {
		bytes.set(part, at)
		at += part.length
	}
	return bytes
}

/**
 * Whether an answer in one JSON piece ended early, choice by choice: a finish reason that does (endsEarly), or a tool
 * call without a finish reason, also when another choice has one. Text without a finish reason is whole, as with
 * `[DONE]`. What is not a chat completion goes on as it is: the
 * SDK refuses it itself, and an error answer stays as it is.
 */
function wholeEndedEarly(text: string): boolean {
	let root: unknown
	try {
		root = JSON.parse(text)
	} catch {
		return false
	}
	if (root === null || typeof root !== 'object' || Array.isArray(root) || !Array.isArray((root as { choices?: unknown }).choices)) {
		return false
	}
	return (root as { choices: unknown[] }).choices.some((choice) => {
		const end = choiceEnd(choice, 'message')
		return end.reason === undefined ? end.call : endsEarly(end.reason, end.call)
	})
}

/** A request body that asks for a streamed answer (`"stream": true`). */
function streamed(request: unknown): boolean {
	if (typeof request !== 'string') {
		return false
	}
	try {
		const body: unknown = JSON.parse(request)
		return body !== null && typeof body === 'object' && (body as { stream?: unknown }).stream === true
	} catch {
		return false
	}
}

/**
 * A streamed request's answer in one JSON piece, which the SDK reads as one whole answer: read whole, up to the SDK's own
 * limit, and passed on as it came when it ended well. When it ended early, or is larger than the limit, the body ends with
 * the broken-off error instead, so that the SDK shows no part of it and runs no tool call of it.
 */
function checkedWhole(response: Response, signal: AbortSignal): Response {
	const upstream = response.body!.getReader()
	const body = new ReadableStream<Uint8Array>({
		async pull(controller) {
			const parts: Uint8Array[] = []
			let size = 0
			try {
				for (;;) {
					const next = await upstream.read()
					if (next.done) {
						break
					}
					parts.push(next.value)
					size += next.value.length
					if (size > WHOLE_LIMIT) {
						controller.error(brokeOff())
						upstream.cancel().catch(() => undefined)
						return
					}
				}
			} catch (error) {
				// A cut connection or Stop: the error goes on as it came.
				controller.error(error)
				return
			}
			const bytes = joined(parts)
			if (!signal.aborted && wholeEndedEarly(new TextDecoder().decode(bytes))) {
				controller.error(brokeOff())
				return
			}
			if (bytes.length > 0) {
				controller.enqueue(bytes)
			}
			controller.close()
		},
		cancel(reason) {
			return upstream.cancel(reason)
		},
	}, { highWaterMark: 0 })
	return new Response(body, { status: response.status, statusText: response.statusText, headers: response.headers })
}

/** The SDK's own error for an answer that broke off; the panel says "The answer broke off. Try again." in its language. */
function brokeOff(): FadenstackStreamError {
	const error = new FadenstackStreamError('The answer broke off before its end.', 'incomplete_answer')
	error.fromEndpoint = true
	return error
}

/**
 * A streamed chat answer that stops before its end shows as broken off, not as a whole answer. Without a finish reason
 * and without `[DONE]`, with a finish reason that ends it early (endsEarly: `length` and the like), or with `[DONE]`
 * or the end while a tool call is open (no good finish reason after it), the stream ends with an error for the SDK: the person sees "The answer broke
 * off. Try again." and keeps the text that came. Every byte goes on unchanged and at once, with one exception: the event
 * that ends the answer early is held back, since the SDK would end the turn on it and run a tool call cut short. A
 * streamed request (`request`, its body) answered in one JSON piece gets the same check (checkedWhole); the answer to a
 * request that does not stream, such as the endpoint check's, is left alone. Stop stays Stop, and an error event of the
 * service or the relay stays as it is (ASVS 5.0 V16.5.3: a failed answer is not taken as a good one).
 */
export function checkedAnswer(response: Response, signal: AbortSignal, request?: unknown): Response {
	const type = response.headers.get('content-type') ?? ''
	if (!response.ok || response.status === 204 || response.status === 205 || !response.body) {
		return response
	}
	if (/^\s*application\/json\s*(;|$)/i.test(type)) {
		return streamed(request) ? checkedWhole(response, signal) : response
	}
	if (!/^\s*text\/event-stream\b/i.test(type)) {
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
