import { describe, expect, it, vi } from 'vitest'
import type { FetchLike } from '@fadenstack/client'
import { OpenAiFake } from '@fadenstack/testing'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { checkedAnswer } from '../../src/agent/answerEnd.ts'
import type { NativeProvidersApi } from '../../src/providers/client.ts'
import type { ProviderResource } from '../../src/providers/scope.ts'
import type { FileApi, Identity } from '../../src/integrations/nextcloud/types.ts'
import { TURN_TEST_TIMEOUT_MS, until } from '../helpers/until.ts'
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}${path}` }))
vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

/**
 * How a streamed answer ends. A finish reason that the servers name for a cut answer ends it early: length, model_length,
 * max_tokens, error and abort, in any case. Another reason after text ends it well, as in 0.2.0; after a tool call only a
 * good one does (stop, tool_calls, function_call, end_turn, eos, content_filter). Without a finish reason and without
 * [DONE], or with [DONE] without a finish reason after a tool call, the answer is shown as broken off and keeps the text
 * that came; Stop stays Stop; an error event stays as it is. A streamed request answered in one JSON piece gets the same
 * check.
 */
const encoder = new TextEncoder()
const BROKE_OFF = 'The answer broke off. Try again.'
const event = (body: unknown) => `data: ${JSON.stringify(body)}\n\n`
const text = (content: string) => event({ id: 'a', object: 'chat.completion.chunk', model: 'm', choices: [{ index: 0, delta: { content }, finish_reason: null }] })
const finish = (reason: string) => event({ id: 'a', object: 'chat.completion.chunk', model: 'm', choices: [{ index: 0, delta: {}, finish_reason: reason }] })
const DONE = 'data: [DONE]\n\n'
const toolCall = (args: string) => event({ id: 'a', object: 'chat.completion.chunk', model: 'm', choices: [{ index: 0, delta: { tool_calls: [{ index: 0, id: 'read', type: 'function', function: { name: 'nc_notes_read', arguments: args } }] }, finish_reason: null }] })
/** One event with several choices, as `n` greater than one gives them. */
const choices = (list: unknown[]) => event({ id: 'a', object: 'chat.completion.chunk', model: 'm', choices: list })
const callDelta = (args: string) => ({ tool_calls: [{ index: 0, id: 'read', type: 'function', function: { name: 'nc_notes_read', arguments: args } }] })
const GOOD = ['stop', 'tool_calls', 'function_call', 'end_turn', 'eos', 'content_filter', 'STOP', 'Tool_Calls']
// "length" by every kind of server; "model_length" by Mistral; "max_tokens" passed on from a model's own end; "error" by
// OpenRouter and Mistral; "abort" by vLLM and SGLang. In any case.
const BAD = ['length', 'model_length', 'max_tokens', 'error', 'abort', 'LENGTH', 'MAX_TOKENS', 'Error']
// Reasons this app does not know: whole after text, as in 0.2.0; broken off after a tool call.
const UNKNOWN = ['eos_token', 'stop_sequence', 'COMPLETE', 'completed', 'cancelled']
/** A whole chat completion, as a server that answers a streamed request in one JSON piece sends it. */
const completion = (message: Record<string, unknown>, reason: string | null) => ({ id: 'a', object: 'chat.completion', model: 'm', choices: [{ index: 0, message: { role: 'assistant', ...message }, finish_reason: reason }] })
const json = (body: unknown) => new Response(typeof body === 'string' ? body : JSON.stringify(body), { status: 200, headers: { 'content-type': 'application/json; charset=utf-8' } })
const STREAMED = JSON.stringify({ model: 'm', messages: [{ role: 'user', content: 'Hi' }], stream: true })

/** A stream of the pieces as they are, each its own chunk; an Error ends it as a cut connection does. */
function stream(pieces: (string | Uint8Array | Error)[], options: { open?: boolean } = {}): ReadableStream<Uint8Array> {
	let at = 0
	return new ReadableStream<Uint8Array>({
		pull(controller) {
			if (at >= pieces.length) {
				if (!options.open) {
					controller.close()
				}
				return new Promise(() => {}) // an answer that does not go on
			}
			const piece = pieces[at++]
			if (piece instanceof Error) {
				controller.error(piece)
			} else {
				controller.enqueue(typeof piece === 'string' ? encoder.encode(piece) : piece)
			}
		},
	}, { highWaterMark: 0 })
}
const answer = (body: ReadableStream<Uint8Array>) => new Response(body, { status: 200, headers: { 'content-type': 'text/event-stream; charset=utf-8' } })

async function readAll(response: Response): Promise<{ text: string, error?: unknown }> {
	const reader = response.body!.getReader()
	const decoder = new TextDecoder()
	let out = ''
	try {
		for (;;) {
			const { done, value } = await reader.read()
			if (done) {
				return { text: out + decoder.decode() }
			}
			out += decoder.decode(value, { stream: true })
		}
	} catch (error) {
		return { text: out, error }
	}
}

describe('the end of a streamed answer, on the wire', () => {
	const signal = new AbortController().signal
	it('passes a whole answer on byte for byte, chunk for chunk', async () => {
		const pieces = [text('Hel'), text('lo'), finish('stop'), ': keep-alive\n\n', DONE]
		const checked = checkedAnswer(answer(stream(pieces)), signal)
		const reader = checked.body!.getReader()
		for (const piece of pieces) {
			const { value } = await reader.read()
			expect(new TextDecoder().decode(value)).toBe(piece)
		}
		expect((await reader.read()).done).toBe(true)
		expect(checked.status).toBe(200)
		expect(checked.headers.get('content-type')).toBe('text/event-stream; charset=utf-8')
	})

	it.each([
		['finish reason and [DONE]', [text('Hi'), finish('stop'), DONE]],
		['a finish reason without [DONE]', [text('Hi'), finish('stop')]],
		['[DONE] without a finish reason', [text('Hi'), DONE]],
		['a last event without its blank line', [text('Hi'), finish('stop').trimEnd()]],
	])('takes an answer with %s as whole', async (_name, pieces) => {
		const result = await readAll(checkedAnswer(answer(stream(pieces)), signal))
		expect(result.error).toBeUndefined()
		expect(result.text).toBe(pieces.join(''))
	})

	it.each(GOOD)('takes an answer that ends with the finish reason "%s" as whole', async (reason) => {
		const pieces = [text('Hi'), finish(reason), DONE]
		const result = await readAll(checkedAnswer(answer(stream(pieces)), signal))
		expect(result).toEqual({ text: pieces.join('') })
	})

	it.each(UNKNOWN)('takes an answer of text that ends with the finish reason "%s", which it does not know, as whole', async (reason) => {
		const pieces = [text('Hi'), finish(reason), DONE]
		const result = await readAll(checkedAnswer(answer(stream(pieces)), signal))
		expect(result).toEqual({ text: pieces.join('') })
	})

	it.each(UNKNOWN)('holds back the finish reason "%s" after a tool call and ends with the broken-off error', async (reason) => {
		const result = await readAll(checkedAnswer(answer(stream([toolCall('{"noteId":7}'), finish(reason), DONE])), signal))
		expect(result.text).toBe(toolCall('{"noteId":7}') + finish(reason).slice(0, -1))
		expect(result.error).toMatchObject({ name: 'FadenstackStreamError', fromEndpoint: true })
	})

	it('holds back [DONE] after a tool call that came after "stop": the call is open until a good reason closes it', async () => {
		const result = await readAll(checkedAnswer(answer(stream([text('Hi'), finish('stop'), toolCall('{"noteId":'), DONE])), signal))
		expect(result.text).toBe(text('Hi') + finish('stop') + toolCall('{"noteId":') + DONE.slice(0, -1))
		expect(result.error).toMatchObject({ name: 'FadenstackStreamError', fromEndpoint: true })
	})

	it('ends an answer with the broken-off error when a tool call after "stop" is the last it sends', async () => {
		const pieces = [text('Hi'), finish('stop'), toolCall('{"noteId":')]
		const result = await readAll(checkedAnswer(answer(stream(pieces)), signal))
		expect(result.text).toBe(pieces.join(''))
		expect(result.error).toMatchObject({ name: 'FadenstackStreamError', fromEndpoint: true })
	})

	it.each([
		['{"error":true}', event({ error: true })],
		['{"object":"error"}', event({ object: 'error' })],
	])('ends an answer with the broken-off error when %s follows an open tool call and the stream ends', async (_name, failed) => {
		const pieces = [toolCall('{"noteId":'), failed]
		const result = await readAll(checkedAnswer(answer(stream(pieces)), signal))
		expect(result.text).toBe(pieces.join(''))
		expect(result.error).toMatchObject({ name: 'FadenstackStreamError', fromEndpoint: true })
	})

	it('holds back a finish reason of one choice while the tool call of another is still open', async () => {
		const stop = choices([{ index: 1, delta: {}, finish_reason: 'stop' }])
		const result = await readAll(checkedAnswer(answer(stream([toolCall('{"noteId":'), stop, DONE])), signal))
		expect(result.text).toBe(toolCall('{"noteId":') + stop.slice(0, -1))
		expect(result.error).toMatchObject({ name: 'FadenstackStreamError', fromEndpoint: true })
	})

	it.each([
		['a tool call after "stop", closed by "tool_calls"', [text('Hi'), finish('stop'), toolCall('{"noteId":7}'), finish('tool_calls'), DONE]],
		['the call of one choice closed in the same event as another choice stops', [toolCall('{"noteId":7}'), choices([{ index: 0, delta: {}, finish_reason: 'tool_calls' }, { index: 1, delta: {}, finish_reason: 'stop' }]), DONE]],
	])('takes %s as whole', async (_name, pieces) => {
		expect(await readAll(checkedAnswer(answer(stream(pieces)), signal))).toEqual({ text: pieces.join('') })
	})

	it('holds back a tool call that comes after a finish reason it does not know', async () => {
		const result = await readAll(checkedAnswer(answer(stream([text('Hi'), finish('completed'), toolCall('{"noteId":7}'), DONE])), signal))
		expect(result.text).toBe(text('Hi') + finish('completed') + toolCall('{"noteId":7}').slice(0, -1))
		expect(result.error).toMatchObject({ name: 'FadenstackStreamError', fromEndpoint: true })
	})

	it.each(BAD)('holds back the event with the finish reason "%s" and ends with the broken-off error', async (reason) => {
		const result = await readAll(checkedAnswer(answer(stream([text('Cut'), finish(reason) + DONE])), signal))
		expect(result.text).toBe(text('Cut') + finish(reason).slice(0, -1))
		expect(result.error).toMatchObject({ name: 'FadenstackStreamError', fromEndpoint: true })
	})

	it('holds back [DONE] without a finish reason after a tool call, and only its blank line', async () => {
		const result = await readAll(checkedAnswer(answer(stream([toolCall('{"noteId":'), DONE])), signal))
		expect(result.text).toBe(toolCall('{"noteId":') + DONE.slice(0, -1))
		expect(result.error).toMatchObject({ name: 'FadenstackStreamError', fromEndpoint: true })
		const ended = [toolCall('{"noteId":7}'), finish('tool_calls'), DONE]
		expect(await readAll(checkedAnswer(answer(stream(ended)), signal))).toEqual({ text: ended.join('') })
	})

	it('ends an answer without a finish reason and without [DONE] with the SDK\'s broken-off error, after all its bytes', async () => {
		const result = await readAll(checkedAnswer(answer(stream([text('Half an ans'), text('wer')])), signal))
		expect(result.text).toBe(text('Half an ans') + text('wer'))
		expect(result.error).toMatchObject({ name: 'FadenstackStreamError', fromEndpoint: true })
	})

	it('holds back the event that says "length", and only its blank line, then ends with the error', async () => {
		const result = await readAll(checkedAnswer(answer(stream([text('Cut'), finish('length') + DONE])), signal))
		expect(result.text).toBe(text('Cut') + finish('length').slice(0, -1))
		expect(result.error).toMatchObject({ name: 'FadenstackStreamError', fromEndpoint: true })
	})

	it('reads an event split over two chunks, with any line ending, and a character split over two chunks', async () => {
		const ending = finish('stop').replace(/\n/g, '\r\n')
		const umlaut = encoder.encode(text('Grüße'))
		const split = umlaut.indexOf(0xc3) + 1
		const pieces = [umlaut.slice(0, split), umlaut.slice(split), ending.slice(0, 30), ending.slice(30, -1), ending.slice(-1), 'data: [DO', 'NE]\r', '\n\r\n']
		const result = await readAll(checkedAnswer(answer(stream(pieces)), signal))
		expect(result.error).toBeUndefined()
		expect(result.text).toBe(text('Grüße') + ending + 'data: [DONE]\r\n\r\n')
		const cut = finish('length')
		const parts = [text('A'), cut.slice(0, 20), cut.slice(20, -2), '\n', '\n', DONE]
		const length = await readAll(checkedAnswer(answer(stream(parts)), signal))
		expect(length.text).toBe(text('A') + cut.slice(0, -1))
		expect(length.error).toMatchObject({ name: 'FadenstackStreamError' })
	})

	it('reads 16 MiB of empty and comment lines fast, and every byte goes on', async () => {
		const blank = new Uint8Array(64 * 1024).fill(0x0a)
		const comments = encoder.encode(': keep-alive\r\n'.repeat(64 * 1024 / 16))
		const pieces = [text('Hi'), ...Array.from({ length: 280 }, (_, i) => (i % 2 ? comments : blank)), finish('stop'), DONE]
		const size = pieces.reduce((sum, piece) => sum + (typeof piece === 'string' ? encoder.encode(piece).length : piece.length), 0)
		const started = performance.now()
		const reader = checkedAnswer(answer(stream(pieces)), signal).body!.getReader()
		let read = 0
		for (;;) {
			const next = await reader.read()
			if (next.done) {
				break
			}
			read += next.value.length
		}
		expect(read).toBe(size)
		expect(size).toBeGreaterThan(16 * 1024 * 1024)
		// Before, each line was copied and decoded: 16 MiB took 9 to 20 s.
		expect(performance.now() - started).toBeLessThan(3000)
	})

	it('takes no event from a comment line, also one split over chunks, and reads a field split after its name', async () => {
		const comment = ': ' + finish('length').trim()
		const cut = await readAll(checkedAnswer(answer(stream([text('Hi'), comment.slice(0, 1), comment.slice(1, 30), comment.slice(30) + '\n\n', finish('stop'), DONE])), signal))
		expect(cut.error).toBeUndefined()
		const split = finish('length')
		const length = await readAll(checkedAnswer(answer(stream([text('Hi'), split.slice(0, 4), split.slice(4), DONE])), signal))
		expect(length.error).toMatchObject({ name: 'FadenstackStreamError' })
		expect(length.text).toBe(text('Hi') + split.slice(0, -1))
	})

	it('leaves an error event of the service or the relay as it is, and a cut connection as it came', async () => {
		const failed = event({ error: { message: 'The AI service could not be reached.', code: 'unreachable' } })
		const result = await readAll(checkedAnswer(answer(stream([text('Hi'), failed])), signal))
		expect(result).toEqual({ text: text('Hi') + failed })
		const lost = new TypeError('network error')
		expect(await readAll(checkedAnswer(answer(stream([text('Hi'), lost])), signal))).toEqual({ text: text('Hi'), error: lost })
	})

	it('adds no error after Stop', async () => {
		const stop = new AbortController()
		const checked = checkedAnswer(answer(stream([text('Hi')])), stop.signal)
		stop.abort()
		expect(await readAll(checked)).toEqual({ text: text('Hi') })
	})

	it.each([
		['a good finish reason', completion({ content: 'Hi' }, 'stop')],
		['a tool call that ended', completion({ tool_calls: [{ id: 'read', type: 'function', function: { name: 'nc_notes_read', arguments: '{}' } }] }, 'tool_calls')],
		['text without a finish reason', completion({ content: 'Hi' }, null)],
		...UNKNOWN.map((reason) => [`text with the finish reason "${reason}", which it does not know`, completion({ content: 'Hi' }, reason)] as const),
		['a tool call with the finish reason "TOOL_CALLS"', completion({ tool_calls: [{ id: 'read', type: 'function', function: { name: 'nc_notes_read', arguments: '{}' } }] }, 'TOOL_CALLS')],
		['no choices, as an error', { error: { message: 'No.' } }],
		['no JSON, for the SDK to refuse', 'not json'],
	])('passes a streamed request\'s answer in one JSON piece with %s on as it is', async (_name, body) => {
		const sent = typeof body === 'string' ? body : JSON.stringify(body)
		const checked = checkedAnswer(json(body), signal, STREAMED)
		expect(checked.headers.get('content-type')).toBe('application/json; charset=utf-8')
		expect(await readAll(checked)).toEqual({ text: sent })
	})

	it.each([
		...BAD.map((reason) => [`the finish reason "${reason}"`, completion({ content: 'Cut' }, reason)] as const),
		['a tool call without a finish reason', completion({ tool_calls: [{ id: 'read', type: 'function', function: { name: 'nc_notes_read', arguments: '{"noteId":' } }] }, null)],
		['a tool call without a finish reason in one choice, "stop" in another', { id: 'a', object: 'chat.completion', model: 'm', choices: [
			{ index: 0, message: { role: 'assistant', ...callDelta('{"noteId":') }, finish_reason: null },
			{ index: 1, message: { role: 'assistant', content: 'Hi' }, finish_reason: 'stop' },
		] }],
		...UNKNOWN.map((reason) => [`a tool call with the finish reason "${reason}", which it does not know`, completion({ tool_calls: [{ id: 'read', type: 'function', function: { name: 'nc_notes_read', arguments: '{"noteId":7}' } }] }, reason)] as const),
	])('ends a streamed request\'s answer in one JSON piece with %s with the broken-off error', async (_name, body) => {
		const result = await readAll(checkedAnswer(json(body), signal, STREAMED))
		expect(result.error).toMatchObject({ name: 'FadenstackStreamError', fromEndpoint: true })
	})

	it('reads no more than the SDK takes of an answer in one JSON piece: a larger one counts as broken off', async () => {
		const mib = new Uint8Array(1024 * 1024).fill(0x20)
		const result = await readAll(checkedAnswer(new Response(stream([...Array.from({ length: 33 }, () => mib), '{}']), { headers: { 'content-type': 'application/json' } }), signal, STREAMED))
		expect(result.error).toMatchObject({ name: 'FadenstackStreamError', fromEndpoint: true })
		expect(result.text.length).toBe(0)
	})

	it('leaves the answer to a request that does not stream alone, as the endpoint check sends it', () => {
		const cut = json(completion({ content: 'O' }, 'length'))
		expect(checkedAnswer(cut, signal, JSON.stringify({ model: 'm', messages: [], max_tokens: 1 }))).toBe(cut)
		expect(checkedAnswer(cut, signal, JSON.stringify({ model: 'm', messages: [], stream: false }))).toBe(cut)
		expect(checkedAnswer(cut, signal, 'not json')).toBe(cut)
		expect(checkedAnswer(cut, signal)).toBe(cut)
	})

	it('leaves other answers alone: an error status, JSON, no body', () => {
		const refused = new Response('{"error":"no"}', { status: 429, headers: { 'content-type': 'text/event-stream' } })
		const whole = new Response('{"choices":[]}', { status: 200, headers: { 'content-type': 'application/json' } })
		const empty = new Response(null, { status: 204, headers: { 'content-type': 'text/event-stream' } })
		for (const response of [refused, whole, empty]) {
			expect(checkedAnswer(response, signal)).toBe(response)
		}
	})
})

// Whole turns in both modes: with the organisation's server (the gateway) and with the person's own AI (the relay).
type Mode = 'server' | 'own'
const tools = ['nc_notes_read']
const identity: Identity = { userId: 'alice', binding: 'b', enabled: true, agent: 'nc', serverUrl: 'https://faden.test', development: false, providerReadsEnabled: true, providerSections: ['notes'],
	scopePolicy: { version: 't', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [], tools, sourceClasses: ['standard'], downstreamPolicy: 'unverified', destinationAudiences: [], movements: [], developmentLoopback: true } } as Identity
const sharedAi = { origin: 'http://ai.lan:11434', host: 'ai.lan', model: 'qwen3:4b', kind: 'ollama', check: null }
const ownIdentity = { ...identity, serverUrl: '', agent: '', aiMode: 'shared', sharedAi,
	scopePolicy: { ...identity.scopePolicy!, gatewayOrigin: sharedAi.origin, aiMode: 'shared' } } as Identity
const resource: ProviderResource = { provider: 'notes', resourceId: 'nextcloud:notes:cGVyc29uYWw', collectionId: 'personal', revision: 'a'.repeat(64), policyVersion: 'p1', sourceClass: 'standard', audience: 'private', filename: 'Notes' } as ProviderResource

/** One turn whose chat answer is the given stream or answer; every other request goes to the fake server or AI. */
function turn(mode: Mode, body: () => ReadableStream<Uint8Array> | Response) {
	const native = {
		capabilities: vi.fn(async () => [{ provider: 'notes', apiVersion: 'notes-v1', policyVersion: 'p1', enabled: true, tools, conflict: 'read-only', history: 'audit-only', refresh: 'manual', canRead: true, canWrite: false }]),
		calendarCollections: vi.fn(async () => []), calendarEvents: vi.fn(async () => []), calendarEvent: vi.fn(),
		contentRead: vi.fn(async () => ({ id: 7, title: 'Kick-off', text: 'Plan', resource })), contentPropose: vi.fn(),
	} as unknown as NativeProvidersApi
	const who = mode === 'own' ? ownIdentity : identity
	const files = { identity: async () => who, assertIdentity: vi.fn(async () => {}), select: vi.fn(), read: vi.fn(), list: vi.fn(), pdf: vi.fn(), propose: vi.fn(), approve: vi.fn(), commit: vi.fn(),
		nativeProviders: native, scopeResource: vi.fn() } as unknown as FileApi
	const gateway = new FakeGateway({ serverUrl: identity.serverUrl, agents: [{ slug: 'nc', version: 1, contextLength: 32768, contract: tools.map((name) => ({ name, risk: 'read' })) as never }], users: [{ email: 'alice', password: 'test', agents: ['nc'] }] })
	const ai = new OpenAiFake()
	let chats = 0
	const fetch: FetchLike = (input, init) => {
		if (String(input).endsWith('/chat/completions')) {
			chats++
			const next = body()
			return Promise.resolve(next instanceof Response ? next : answer(next))
		}
		return mode === 'own' ? ai.fetch(input, init) : gateway.fetch(input, init)
	}
	const host = new NextcloudAgent(who, files, fetch)
	return {
		host, native,
		chats: () => chats,
		start: () => (mode === 'own' ? host.connectShared() : host.signIn('alice', 'test')),
		ask: async () => {
			host.chat.setInput('What is in my notes?')
			await host.chat.send()
			return host.chat.turns.at(-1)!
		},
	}
}

describe.each(['server', 'own'] as Mode[])('a streamed answer that ends early, %s mode', (mode) => {
	it.each([
		['finish reason and [DONE]', [text('Whole '), text('answer.'), finish('stop'), DONE]],
		['a finish reason without [DONE]', [text('Whole '), text('answer.'), finish('stop')]],
	])('shows an answer with %s as whole', async (_name, pieces) => {
		const run = turn(mode, () => stream(pieces))
		try {
			await run.start()
			const done = await run.ask()
			expect(done.state).toBe('completed')
			expect(done.answerText).toBe('Whole answer.')
			expect(done.errorMessage).toBeUndefined()
		} finally { await run.host.dispose() }
	})

	it.each([
		['without a finish reason and without [DONE]', [text('Half an '), text('answer')]],
		['with the finish reason "length"', [text('Half an '), text('answer'), finish('length'), DONE]],
		['with "length" in an event split over two chunks', [text('Half an '), text('answer'), finish('length').slice(0, 25), finish('length').slice(25), DONE]],
	])('shows an answer %s as broken off and keeps its text', async (_name, pieces) => {
		const run = turn(mode, () => stream(pieces))
		try {
			await run.start()
			const failed = await run.ask()
			expect(failed.state).toBe('failed')
			expect(failed.errorMessage).toBe(BROKE_OFF)
			expect(failed.answerText).toBe('Half an answer')
			expect(run.chats()).toBe(1)
		} finally { await run.host.dispose() }
	})

	it('runs no tool call that the length limit cut', async () => {
		const call = (args: string, reason: string | null) => event({ id: 'a', object: 'chat.completion.chunk', model: 'm',
			choices: [{ index: 0, delta: { tool_calls: [{ index: 0, ...(args === '' ? { id: 'read', type: 'function', function: { name: 'nc_notes_read', arguments: '' } } : { function: { arguments: args } }) }] }, finish_reason: reason }] })
		const run = turn(mode, () => stream([call('', null), call('{"noteId":', null), call(' 7', 'length'), DONE]))
		try {
			await run.start()
			const failed = await run.ask()
			expect(failed.state).toBe('failed')
			expect(failed.errorMessage).toBe(BROKE_OFF)
			expect(run.native.contentRead).not.toHaveBeenCalled()
			expect(run.chats()).toBe(1)
		} finally { await run.host.dispose() }
	})

	it('runs no tool call of an answer without a finish reason and without [DONE]', async () => {
		const call = event({ id: 'a', object: 'chat.completion.chunk', model: 'm', choices: [{ index: 0, delta: { tool_calls: [{ index: 0, id: 'read', type: 'function', function: { name: 'nc_notes_read', arguments: '{"noteId":7}' } }] }, finish_reason: null }] })
		const run = turn(mode, () => stream([call]))
		try {
			await run.start()
			const failed = await run.ask()
			expect(failed.errorMessage).toBe(BROKE_OFF)
			expect(run.native.contentRead).not.toHaveBeenCalled()
		} finally { await run.host.dispose() }
	})

	it.each(['model_length', 'max_tokens', 'error', 'abort', 'LENGTH'])('shows an answer with the finish reason "%s" as broken off and keeps its text', async (reason) => {
		const run = turn(mode, () => stream([text('Half an '), text('answer'), finish(reason), DONE]))
		try {
			await run.start()
			const failed = await run.ask()
			expect(failed.state).toBe('failed')
			expect(failed.errorMessage).toBe(BROKE_OFF)
			expect(failed.answerText).toBe('Half an answer')
		} finally { await run.host.dispose() }
	})

	it.each(['end_turn', 'eos', 'eos_token', 'stop_sequence', 'STOP', 'COMPLETE', 'completed'])('shows an answer with the finish reason "%s" as whole', async (reason) => {
		const run = turn(mode, () => stream([text('Whole '), text('answer.'), finish(reason), DONE]))
		try {
			await run.start()
			const done = await run.ask()
			expect(done.state).toBe('completed')
			expect(done.answerText).toBe('Whole answer.')
		} finally { await run.host.dispose() }
	})

	it.each(['completed', 'eos_token'])('runs no tool call of an answer that ends with the finish reason "%s", which it does not know', async (reason) => {
		const run = turn(mode, () => stream([toolCall('{"noteId":7}'), finish(reason), DONE]))
		try {
			await run.start()
			const failed = await run.ask()
			expect(failed.state).toBe('failed')
			expect(failed.errorMessage).toBe(BROKE_OFF)
			expect(run.native.contentRead).not.toHaveBeenCalled()
			expect(run.chats()).toBe(1)
		} finally { await run.host.dispose() }
	})

	it('runs no tool call cut short after "stop"', async () => {
		const run = turn(mode, () => stream([text('Hi'), finish('stop'), toolCall(''), toolCall('{"noteId":'), DONE]))
		try {
			await run.start()
			const failed = await run.ask()
			expect(failed.state).toBe('failed')
			expect(failed.errorMessage).toBe(BROKE_OFF)
			expect(run.native.contentRead).not.toHaveBeenCalled()
			expect(run.chats()).toBe(1)
		} finally { await run.host.dispose() }
	})

	it('runs no tool call of an answer that ends with [DONE] without a finish reason', async () => {
		const run = turn(mode, () => stream([toolCall(''), toolCall('{"noteId":'), DONE]))
		try {
			await run.start()
			const failed = await run.ask()
			expect(failed.state).toBe('failed')
			expect(failed.errorMessage).toBe(BROKE_OFF)
			expect(run.native.contentRead).not.toHaveBeenCalled()
			expect(run.chats()).toBe(1)
		} finally { await run.host.dispose() }
	})

	it.each([
		['the finish reason "length"', completion({ content: 'Half an answer' }, 'length')],
		['a tool call without a finish reason', completion({ tool_calls: [{ id: 'read', type: 'function', function: { name: 'nc_notes_read', arguments: '{"noteId":7}' } }] }, null)],
	])('shows a streamed request\'s answer in one JSON piece with %s as broken off, and runs no tool call', async (_name, body) => {
		const run = turn(mode, () => json(body))
		try {
			await run.start()
			const failed = await run.ask()
			expect(failed.state).toBe('failed')
			expect(failed.errorMessage).toBe(BROKE_OFF)
			expect(run.native.contentRead).not.toHaveBeenCalled()
			expect(run.chats()).toBe(1)
		} finally { await run.host.dispose() }
	})

	it('leaves the error event of the server or the relay as it is', async () => {
		const failed = event({ error: { message: 'The answer broke off.', code: 'upstream_stream_failed' } })
		const run = turn(mode, () => stream([text('Half an '), failed]))
		try {
			await run.start()
			const done = await run.ask()
			expect(done.state).toBe('failed')
			// The server's own words with the organisation's server; the panel's broken-off text with the person's own AI.
			expect(done.errorMessage).toBe(mode === 'server' ? 'The answer broke off.' : BROKE_OFF)
			expect(done.answerText).toBe('Half an ')
		} finally { await run.host.dispose() }
	})

	it('keeps Stop a Stop in the middle of an answer, with no error', async () => {
		const run = turn(mode, () => stream([text('Half an '), text('answer')], { open: true }))
		try {
			await run.start()
			run.host.chat.setInput('What is in my notes?')
			const sending = run.host.chat.send()
			await until(() => expect(run.host.chat.turns.at(-1)?.answerText).toBe('Half an answer'))
			run.host.chat.stop()
			await sending
			const stopped = run.host.chat.turns.at(-1)!
			expect(stopped.state).toBe('stopped')
			expect(stopped.errorMessage).toBeUndefined()
			expect(stopped.answerText).toBe('Half an answer')
		} finally { await run.host.dispose() }
	})
})
