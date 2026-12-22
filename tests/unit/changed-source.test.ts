import { describe, expect, it, vi } from 'vitest'
import axios from '@nextcloud/axios'
import type { FetchLike } from '@fadenstack/client'
import { OpenAiFake } from '@fadenstack/testing'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { CHANGED_RESULT, withoutChanged } from '../../src/agent/changedSources.ts'
import { ProviderReadRuntime } from '../../src/providers/readRuntime.ts'
import type { CalendarCollection, CalendarEvent, NativeProvidersApi } from '../../src/providers/client.ts'
import { NextcloudFiles, NextcloudRequestError } from '../../src/integrations/nextcloud/files.ts'
import type { FileApi, Identity } from '../../src/integrations/nextcloud/types.ts'
import type { PublishedTool, ScopePolicy } from '../../src/platform/scope.ts'
import { ScopeViolation, TurnBudget } from '../../src/platform/limits.ts'
import { REFUSAL_TEXT, refusalReason } from '../../src/agent/refusal.ts'
import { TURN_TEST_TIMEOUT_MS, until } from '../helpers/until.ts'
import { IdentityCheck, openLater } from '../helpers/endEarly.ts'
import type { EarlyEnd } from '../helpers/endEarly.ts'
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

// The app's own client reads the rooms, so a refusal of the server reaches the agent as the real error.
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), put: vi.fn(), post: vi.fn(), delete: vi.fn(), request: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}${path}` }))
vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'test-csrf' }))
vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

// A change in a source does not lock the chat. Its earlier text is withheld instead.
// A Talk room stands for every app that is read as a whole.
const tools = ['nc_talk_read']
const identity: Identity = { userId: 'alice', binding: 'b', enabled: true, agent: 'nc', serverUrl: 'https://faden.test', development: false, providerReadsEnabled: true, providerSections: ['talk'],
	scopePolicy: { version: 't', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [], tools, sourceClasses: ['standard', 'protected'], downstreamPolicy: 'unverified', destinationAudiences: [], movements: [], developmentLoopback: true } } as Identity

type Step = { toolCalls: { id: string, name: string, arguments: Record<string, unknown> }[] } | { text: string }
/** With a Fadenstack server, or with own AI (the panel sends the requests itself). */
type Mode = 'server' | 'own'
const sharedAi = { origin: 'http://ai.lan:11434', host: 'ai.lan', model: 'qwen3:4b', kind: 'ollama', check: null }
// The panel sends to the AI service itself, so the policy names that service as the destination of the chat.
const ownIdentity = { ...identity, serverUrl: '', agent: '', aiMode: 'shared', sharedAi,
	scopePolicy: { ...identity.scopePolicy!, gatewayOrigin: sharedAi.origin, aiMode: 'shared' } } as Identity

/** What axios rejects with when the server answers with an error status. */
const failed = (status: number, message: string) => Object.assign(new Error(`Request failed with status code ${status}`), { isAxiosError: true, response: { status, data: { message } } })

type Room = { revision: string, text: string, audience: string, policyVersion: string, sourceClass: string, gone: boolean, wait?: Promise<void> }

function setup(sameId = false, mode: Mode = 'server') {
	const room: Room = { revision: 'r1', text: 'KICKOFF-MONDAY', audience: 'shared', policyVersion: 'p1', sourceClass: 'standard', gone: false }
	// A second room, for two reads in one step.
	const other: Room = { revision: 'o1', text: 'BUDGET-FRIDAY', audience: 'shared', policyVersion: 'p1', sourceClass: 'standard', gone: false }
	const rooms: Record<string, Room> = { abcd1234: room, efgh5678: other }
	const finished: string[] = []
	vi.mocked(axios.post).mockReset()
	vi.mocked(axios.post).mockImplementation((async (url: string, body: { args: { roomToken: string } }) => {
		if (!url.endsWith('/apps/fadenstack_agent/providers/communications/read')) {
			throw new Error('Unexpected request: ' + url)
		}
		const token = body.args.roomToken
		const current = rooms[token]!
		await current.wait
		finished.push(token)
		// As the server refuses a room the person can no longer open (NativeApiBridge).
		if (current.gone) throw failed(403, 'The native provider refused this request.')
		return { data: { history: [{ message: current.text }], resource: { provider: 'talk', resourceId: 'nextcloud:talk:' + token, collectionId: token, revision: current.revision, policyVersion: current.policyVersion, sourceClass: current.sourceClass, audience: current.audience, filename: '{}' } } }
	}) as never)
	const who = mode === 'own' ? ownIdentity : identity
	const client = new NextcloudFiles(who)
	const check = new IdentityCheck()
	const native = { capabilities: vi.fn(async () => [{ provider: 'talk', enabled: true, apiVersion: 'talk-v4', policyVersion: 'p1', tools, conflict: 'read-only', history: 'audit-only', refresh: 'manual', canRead: true, canWrite: false }]),
		calendarCollections: vi.fn(async () => []), calendarEvents: vi.fn(async () => []), calendarEvent: vi.fn(), communicationRead: client.nativeProviders.communicationRead, communicationPropose: vi.fn() } as unknown as NativeProvidersApi
	const files = { identity: async () => who, assertIdentity: check.run, select: vi.fn(), read: vi.fn(), list: vi.fn(), pdf: vi.fn(), propose: vi.fn(), approve: vi.fn(), commit: vi.fn(), nativeProviders: native, scopeResource: vi.fn() } as unknown as FileApi
	let script: Step[] = [], n = 0, between: (() => void) | undefined
	const next = (): Step => {
		n++
		const step = script.shift()
		if (step && 'toolCalls' in step) { between?.(); return { toolCalls: step.toolCalls.map((call) => ({ ...call, id: sameId ? 'call_0' : call.id })) } }
		return step ?? { text: 'Answer ' + n }
	}
	const gateway = new FakeGateway({ serverUrl: identity.serverUrl, agents: [{ slug: 'nc', version: 1, contextLength: 32768, contract: tools.map((name) => ({ name, risk: 'read' })) as never }], users: [{ email: 'alice', password: 'test', agents: ['nc'] }], model: next })
	// Own AI: an OpenAI-compatible endpoint that answers each request with the next step.
	const ai = new OpenAiFake()
	const sent: Record<string, unknown>[] = []
	const ownFetch: FetchLike = (input, init) => {
		if (String(input).endsWith('/chat/completions')) {
			sent.push(JSON.parse(String(init?.body)) as Record<string, unknown>)
			const step = next()
			ai.answers.push('toolCalls' in step ? OpenAiFake.calls(...step.toolCalls.map((call) => [call.id, call.name, JSON.stringify(call.arguments)] as [string, string, string])) : OpenAiFake.text(step.text))
		}
		return ai.fetch(input, init)
	}
	const host = new NextcloudAgent(who, files, mode === 'own' ? ownFetch : gateway.fetch)
	const readCall = (token = 'abcd1234') => ({ id: 'read-' + (n + 1) + (token === 'abcd1234' ? '' : '-' + token), name: 'nc_talk_read', arguments: { roomToken: token } })
	const requests = () => mode === 'own' ? sent : gateway.modelCalls as unknown as Record<string, unknown>[]
	return {
		room, other, finished, host, readCall, check,
		start: () => mode === 'own' ? host.connectShared() : host.signIn('alice', 'test'),
		read: async (text: string) => { script = [{ toolCalls: [readCall()] }]; await host.send(text, false) },
		say: (text: string, steps: Step[] = []) => { script = steps; return host.send(text, false) },
		sent: () => JSON.stringify(requests().at(-1)?.messages ?? requests().at(-1)),
		calls: () => requests().length,
		onModel: (callback: () => void) => { between = callback },
		/** The text parts of the current question in a model request: the last message of the person. */
		question: (at = -1) => {
			const messages = (requests().at(at)?.messages ?? []) as { role?: unknown, content?: unknown }[]
			const content = [...messages].reverse().find((message) => message.role === 'user')?.content
			return typeof content === 'string' ? [content] : ((content ?? []) as { text?: string }[]).map((part) => part.text)
		},
	}
}
const runIn = async (body: (s: ReturnType<typeof setup>) => Promise<void>, sameId = false, mode: Mode = 'server') => {
	const s = setup(sameId, mode)
	try { await s.start(); await body(s) } finally { s.host.stop(); await s.host.dispose() }
}

describe.each(['server', 'own'] as const)('a changed source does not lock the chat (%s)', (mode) => {
	const run = (body: (s: ReturnType<typeof setup>) => Promise<void>, sameId = false) => runIn(body, sameId, mode)
	it('unchanged: the earlier text goes on being part of the chat', () => run(async (s) => {
		await s.read('Read the room')
		await s.say('What did they say?')
		expect(s.sent()).toContain('KICKOFF-MONDAY')
	}))

	it('the next question is answered, without the old text, and the model is told to read again', () => run(async (s) => {
		await s.read('Read the room')
		Object.assign(s.room, { revision: 'r2', text: 'KICKOFF-TUESDAY' })
		const before = s.calls()
		await s.say('And now?')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.calls()).toBe(before + 1)
		expect(s.sent()).not.toContain('KICKOFF-MONDAY')
		expect(s.sent()).toContain('The source changed since it was read')
	}))

	it('the question starts with the time and a note to read the room again, in the request only', () => run(async (s) => {
		await s.read('Read the room')
		Object.assign(s.room, { revision: 'r2', text: 'KICKOFF-TUESDAY' })
		await s.say('And now?')
		const parts = s.question()
		expect(parts[0]).toMatch(/^The person's time zone is /)
		expect(parts[1]).toBe('[Note from the app: something you read in Nextcloud Talk has changed since. What you said about it earlier may be out of date. Call nc_talk_read again before you answer about it.]')
		expect(s.host.chat.turns.map((turn) => turn.userText).join('')).not.toContain('Note from the app')
	}))

	it('the room read again in the same answer: the note is gone from the next request', () => run(async (s) => {
		await s.read('Read the room')
		Object.assign(s.room, { revision: 'r2', text: 'KICKOFF-TUESDAY' })
		await s.say('And now?', [{ toolCalls: [s.readCall()] }])
		expect(s.question(-2).join('')).toContain('Call nc_talk_read again')
		expect(s.question().join('')).not.toContain('Note from the app')
	}))

	it('another room read in the same answer: the note stays', () => run(async (s) => {
		await s.read('Read the room')
		Object.assign(s.room, { revision: 'r2', text: 'KICKOFF-TUESDAY' })
		await s.say('And now?', [{ toolCalls: [s.readCall('efgh5678')] }])
		expect(s.question().join('')).toContain('Call nc_talk_read again')
	}))

	it('reading again gives the new text and keeps the old one out', () => run(async (s) => {
		await s.read('Read the room')
		Object.assign(s.room, { revision: 'r2', text: 'KICKOFF-TUESDAY' })
		await s.read('Read it again')
		expect(s.sent()).toContain('KICKOFF-TUESDAY')
		expect(s.sent()).not.toContain('KICKOFF-MONDAY')
	}))

	it.each([['audience', { audience: 'public' }], ['policy', { policyVersion: 'p2' }], ['protection class', { sourceClass: 'protected' }], ['access', { gone: true }]])('still refuses after a change of %s', (_name, change) => run(async (s) => {
		await s.read('Read the room')
		Object.assign(s.room, change)
		const before = s.calls()
		await s.say('And now?').catch(() => {})
		expect(s.calls()).toBe(before)
	}))

	it('a source that changes all the time does not make the model read for ever', () => run(async (s) => {
		let r = 10
		Object.defineProperty(s.room, 'revision', { get: () => 'busy-' + r++ })
		await s.read('Read the busy room')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.sent()).toContain('KICKOFF-MONDAY') // the answer to this question may use what was just read
	}))

	it('read_result gives nothing back of a withheld result, by id', () => run(async (s) => {
		await s.read('Read the room')
		const id = 'read-1'
		Object.assign(s.room, { revision: 'r2', text: 'KICKOFF-TUESDAY' })
		await s.say('Quote the room', [{ toolCalls: [{ id: 'back-1', name: 'read_result', arguments: { id, offset: 40, length: 2000 } }] }])
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.sent()).not.toContain('KICKOFF-MONDAY')
		expect(s.sent()).toContain('The source changed since it was read')
	}))

	it('read_result gives nothing back of a withheld result, by search', () => run(async (s) => {
		await s.read('Read the room')
		Object.assign(s.room, { revision: 'r2', text: 'KICKOFF-TUESDAY' })
		await s.say('Find it', [{ toolCalls: [{ id: 'back-2', name: 'read_result', arguments: { find: 'KICKOFF' } }] }])
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.sent()).not.toContain('KICKOFF-MONDAY')
	}))

	it('an AI service that gives every call the same id: the old text stays out', () => run(async (s) => {
		await s.read('Read the room')
		Object.assign(s.room, { revision: 'r2', text: 'KICKOFF-TUESDAY' })
		await s.read('Read it again')
		expect(s.sent()).toContain('KICKOFF-TUESDAY')
		expect(s.sent()).not.toContain('KICKOFF-MONDAY')
		await s.say('Quote it', [{ toolCalls: [{ id: 'x', name: 'read_result', arguments: { id: 'call_0' } }] }])
		expect(s.sent()).not.toContain('KICKOFF-MONDAY')
	}, true))

	it('two reads in one step: only the room that changed is withheld', () => run(async (s) => {
		// The first room answers late. Where the reads of one step run at the same time, the second one ends first.
		// (The SDK runs them one after the other today; the read runtime test below lets two reads overlap.)
		let release!: () => void
		s.room.wait = new Promise<void>((resolve) => { release = resolve })
		setTimeout(() => release(), 50)
		await s.say('Read both rooms', [{ toolCalls: [s.readCall('abcd1234'), s.readCall('efgh5678')] }])
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.sent()).toContain('KICKOFF-MONDAY')
		expect(s.sent()).toContain('BUDGET-FRIDAY')
		Object.assign(s.room, { revision: 'r2', text: 'KICKOFF-TUESDAY' })
		await s.say('And now?')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.sent()).not.toContain('KICKOFF-MONDAY')
		expect(s.sent()).toContain('BUDGET-FRIDAY')
		expect(s.sent()).toContain('The source changed since it was read')
	}))

	it('two reads in one step with the same id: only the room that changed is withheld', () => run(async (s) => {
		await s.say('Read both rooms', [{ toolCalls: [s.readCall('abcd1234'), s.readCall('efgh5678')] }])
		Object.assign(s.other, { revision: 'o2', text: 'BUDGET-MONDAY' })
		await s.say('And now?')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.sent()).not.toContain('BUDGET-FRIDAY')
		expect(s.sent()).toContain('The source changed since it was read')
	}, true))
})

// The runtime on its own: which call read which source, at which revision.
const published: PublishedTool[] = ['nc_calendar_list', 'nc_calendar_read'].map(name => ({ name, risk: 'read' }))
const policy: ScopePolicy = { version: 'policy-1', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [], tools: ['nc_calendar_list', 'nc_calendar_read'],
	sourceClasses: ['standard'], downstreamPolicy: 'unverified', destinationAudiences: [], movements: [], developmentLoopback: true }
const collection = (id: string): CalendarCollection => ({ provider: 'calendar', resourceId: 'nextcloud:calendar:' + btoa(id).replace(/=+$/, ''), collectionId: id, revision: 'c1', sourceClass: 'standard', audience: 'unknown', policyVersion: 'np1', title: id })
const event = (id: string, revision: string): CalendarEvent => ({ ...collection(id), resourceId: 'nextcloud:calendar:' + btoa(id + '\0e.ics').replace(/=+$/, ''), filename: 'e.ics', revision, contentProfile: 'icalendar-xml-normalized',
	content: 'BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//t//EN\r\nBEGIN:VEVENT\r\nUID:' + id + '\r\nDTSTART:20261030T120000Z\r\nSUMMARY:' + id + '\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n' })
const signal = () => new AbortController().signal

describe('withholding in the read runtime', () => {
	it('two reads at the same time: each result belongs to its own source', async () => {
		const revisions: Record<string, string> = { a: 'a1', b: 'b1' }
		let releaseA!: () => void
		const gateA = new Promise<void>((resolve) => { releaseA = resolve })
		const native = {
			capabilities: vi.fn(async () => [{ provider: 'calendar', apiVersion: 'caldav-v1', policyVersion: 'np1', enabled: true, tools: ['nc_calendar_list', 'nc_calendar_read'], conflict: 'read-only', history: 'not-applicable', refresh: 'manual', canRead: true, canWrite: false }]),
			calendarCollections: vi.fn(async () => [collection('a'), collection('b')]),
			calendarEvents: vi.fn(async (id: string) => {
				if (id === 'a') await gateA
				return { events: [event(id, revisions[id]!)], complete: true, withheld: 0, range: { start: '2026-10-23T12:00:00Z', end: '2026-12-29T12:00:00Z' } }
			}),
			calendarEvent: vi.fn(async (id: string) => ({ ...event(id, revisions[id]!), etag: revisions[id] })),
		} as unknown as NativeProvidersApi
		const runtime = new ProviderReadRuntime(native)
		await runtime.prepare('s', published, policy, new TurnBudget(), () => {}, signal())
		const list = runtime.beginCall('list')
		await runtime.collections(signal(), 'list')
		runtime.endCall(list, '<<untrusted-calendar 1111111111111111>> list')
		const callA = runtime.beginCall('a')
		const readA = runtime.events(collection('a').resourceId, signal(), {}, 'a')
		const callB = runtime.beginCall('b')
		const readB = runtime.events(collection('b').resourceId, signal(), {}, 'b')
		await readB
		releaseA()
		await readA
		runtime.endCall(callB, '<<untrusted-calendar bbbbbbbbbbbbbbbb>> b')
		runtime.endCall(callA, '<<untrusted-calendar aaaaaaaaaaaaaaaa>> a')
		runtime.finish('s')
		revisions.a = 'a2'
		await runtime.prepare('s', published, policy, new TurnBudget(), () => {}, signal())
		expect(runtime.withheldMarkers()).toEqual(['<<untrusted-calendar aaaaaaaaaaaaaaaa>>'])
		expect(runtime.isWithheld('a')).toBe(true)
		expect(runtime.isWithheld('b')).toBe(false)
	})

	it('agent files and workflow engines keep the strict rule', async () => {
		let revision = 'w1'
		const resource = () => ({ provider: 'agentfile', resourceId: 'nextcloud:agentfile:7', collectionId: 'files', revision, sourceClass: 'standard', audience: 'private', policyVersion: 'np1', filename: '{"resourceId":"nextcloud:files:7"}' })
		const native = {
			capabilities: vi.fn(async () => [{ provider: 'agentfile', apiVersion: 'declarative-v1.9-files-35-subset-v1', policyVersion: 'np1', enabled: true, tools: ['nc_agentfile_read'], conflict: 'read-only', history: 'not-applicable', refresh: 'manual', canRead: true, canWrite: false }]),
			calendarCollections: vi.fn(async () => []), calendarEvents: vi.fn(), calendarEvent: vi.fn(),
			contentRead: vi.fn(async () => ({ resource: resource() })),
		} as unknown as NativeProvidersApi
		const runtime = new ProviderReadRuntime(native)
		const agentPolicy = { ...policy, tools: ['nc_agentfile_read'] }
		await runtime.prepare('s', [{ name: 'nc_agentfile_read', risk: 'read' }], agentPolicy, new TurnBudget(), () => {}, signal())
		const call = runtime.beginCall('read')
		runtime.recordSource(resource(), 'read')
		runtime.endCall(call, '<<untrusted-agentfile cccccccccccccccc>> x')
		runtime.finish('s')
		revision = 'w2'
		await expect(runtime.prepare('s', [{ name: 'nc_agentfile_read', risk: 'read' }], agentPolicy, new TurnBudget(), () => {}, signal())).rejects.toThrow('changed')
	})
})

describe('the replacement in the request', () => {
	const body = (messages: unknown[]) => JSON.stringify({ model: 'm', messages })

	it('replaces only tool messages that carry a withheld fence, also as an SDK preview', () => {
		const old = '<<untrusted-talk 0123456789abcdef>> untrusted: Nextcloud Talk.\nKICKOFF-MONDAY\n<<end untrusted-talk 0123456789abcdef>>'
		const preview = '[Earlier result, not repeated here: nc_talk_read, 99 characters. It begins: "<<untrusted-talk 0123456789abcdef>> untrusted: Nextcloud Talk.\nKICK"]'
		const kept = '<<untrusted-talk fedcba9876543210>> untrusted: Nextcloud Talk.\nKICKOFF-TUESDAY\n<<end untrusted-talk fedcba9876543210>>'
		const out = JSON.parse(withoutChanged(body([
			{ role: 'user', content: 'mentions <<untrusted-talk 0123456789abcdef>> in passing' },
			{ role: 'tool', tool_call_id: 'a', content: old },
			{ role: 'tool', tool_call_id: 'a', content: preview },
			{ role: 'tool', tool_call_id: 'a', content: [{ type: 'text', text: old }] },
			{ role: 'tool', tool_call_id: 'a', content: kept },
		]), ['<<untrusted-talk 0123456789abcdef>>']) as string)
		expect(out.messages.map((m: { content: unknown }) => m.content)).toEqual([
			'mentions <<untrusted-talk 0123456789abcdef>> in passing', CHANGED_RESULT, CHANGED_RESULT, CHANGED_RESULT, kept,
		])
	})

	it('leaves the body as it is when nothing is withheld', () => {
		const text = body([{ role: 'tool', tool_call_id: 'a', content: 'x' }])
		expect(withoutChanged(text, [])).toBe(text)
		expect(withoutChanged(undefined, ['<<untrusted-talk 0123456789abcdef>>'])).toBeUndefined()
	})
})

describe.each(['server', 'own'] as const)('a refusal says why, and that a new chat helps (%s)', (mode) => {
	const run = (body: (s: ReturnType<typeof setup>) => Promise<void>) => runIn(body, false, mode)

	it('lost access to the room', () => run(async (s) => {
		await s.read('What was said?')
		s.room.gone = true
		await expect(s.say('And now?')).rejects.toThrow(REFUSAL_TEXT.access)
	}))

	it('the room is now seen by other people', () => run(async (s) => {
		await s.read('What was said?')
		s.room.audience = 'public'
		await expect(s.say('And now?')).rejects.toThrow(REFUSAL_TEXT.audience)
	}))

	it('the room now counts as protected', () => run(async (s) => {
		await s.read('What was said?')
		s.room.sourceClass = 'protected'
		await expect(s.say('And now?')).rejects.toThrow(REFUSAL_TEXT.policy)
	}))

	it('each text about a source says that a new chat helps', () => {
		for (const reason of ['access', 'audience', 'policy', 'changed'] as const) {
			expect(REFUSAL_TEXT[reason]).toMatch(/Start a new chat to go on\.$/)
		}
		// The chat changed under a message: the same message can go again in the chat that is open now.
		expect(REFUSAL_TEXT.switched).toMatch(/Please send it again\.$/)
	})

	it('names the reason from where the check stopped, and leaves other errors alone', () => {
		const status = (code: number) => Object.assign(new Error('x'), { response: { status: code } })
		expect(refusalReason(new ScopeViolation('source_forbidden', 'x'))).toBe('access')
		expect(refusalReason(new ScopeViolation('unknown_reference', 'x'))).toBe('access')
		expect(refusalReason(status(404))).toBe('access')
		expect(refusalReason(status(403))).toBe('access')
		// As the app's own client throws it.
		expect(refusalReason(new NextcloudRequestError(404, 'x'))).toBe('access')
		expect(refusalReason(new NextcloudRequestError(403, 'x'))).toBe('access')
		expect(refusalReason(new NextcloudRequestError(410, 'x'))).toBeUndefined()
		expect(refusalReason(new ScopeViolation('audience_changed', 'x'))).toBe('audience')
		expect(refusalReason(new ScopeViolation('policy_changed', 'x'))).toBe('policy')
		expect(refusalReason(new ScopeViolation('processing_forbidden', 'x'))).toBe('policy')
		expect(refusalReason(new ScopeViolation('revision_changed', 'x'))).toBe('changed')
		// Not a refusal of a source: a sign-in that ended, a network failure, a stop, a deleted file, a limit.
		expect(refusalReason(status(401))).toBeUndefined()
		expect(refusalReason(status(410))).toBeUndefined()
		expect(refusalReason(new TypeError('fetch failed'))).toBeUndefined()
		expect(refusalReason(Object.assign(new Error('Stopped.'), { name: 'AbortError' }))).toBeUndefined()
		expect(refusalReason(new ScopeViolation('resource_limit', 'x'))).toBeUndefined()
		expect(refusalReason(new Error('Native access revoked'))).toBeUndefined()
	})
})

describe.each(['server', 'own'] as const)('a chat opened again (%s)', (mode) => {
	const run = (body: (s: ReturnType<typeof setup>) => Promise<void>) => runIn(body, false, mode)

	const ends: EarlyEnd[] = ['a request that is lost at once', 'Stop at once', 'a connection error of the workflow view']

	it.each(ends)('%s in the chat that read the room: both chats keep their own sources', (end) => run(async (s) => {
		await s.read('Read the room')
		const first = s.host.chat.currentSessionId!
		s.host.chat.newChat()
		await s.say('Hello')
		const second = s.host.chat.currentSessionId!
		await s.host.chat.openSession(first)
		await s.check.endEarly(s.host, 'And now?', end)
		s.room.gone = true
		const before = s.calls()
		await expect(s.say('And now, please?')).rejects.toThrow(REFUSAL_TEXT.access)
		expect(s.calls()).toBe(before)
		await s.host.chat.openSession(second)
		await s.say('And here?')
		expect(s.calls()).toBe(before + 1)
	}))

	it.each(ends)('%s in the other chat: both chats keep their own sources', (end) => run(async (s) => {
		await s.read('Read the room')
		const first = s.host.chat.currentSessionId!
		s.host.chat.newChat()
		await s.say('Hello')
		const second = s.host.chat.currentSessionId!
		await s.host.chat.openSession(first)
		await s.say('Still there?')
		await s.host.chat.openSession(second)
		await s.check.endEarly(s.host, 'And now?', end)
		s.room.gone = true
		const before = s.calls()
		await s.say('And here?')
		expect(s.calls()).toBe(before + 1)
		await s.host.chat.openSession(first)
		await expect(s.say('And now, please?')).rejects.toThrow(REFUSAL_TEXT.access)
		expect(s.calls()).toBe(before + 1)
	}))

	it('after the connection ended, a send loads the sources of the chat that is open', () => run(async (s) => {
		await s.read('Read the room')
		const first = s.host.chat.currentSessionId!
		s.host.chat.newChat()
		await s.say('Hello')
		await s.host.chat.openSession(first)
		const load = vi.spyOn(ProviderReadRuntime.prototype, 'load')
		const finish = vi.spyOn(ProviderReadRuntime.prototype, 'finish')
		try {
			await s.host.dispose()
			// The composer's way: the panel's own send refuses at once.
			const before = s.calls()
			await s.host.chat.send('And now?')
			expect(load).toHaveBeenCalledTimes(1)
			expect(load).toHaveBeenCalledWith(first)
			expect(finish).toHaveBeenLastCalledWith(first)
			await expect(s.host.send('And now, please?')).rejects.toThrow('This connection has ended.')
			expect(s.calls()).toBe(before)
		} finally { load.mockRestore(); finish.mockRestore() }
	}))
})

describe('the read runtime keeps the list it loaded', () => {
	it('saves a chat\'s list only after loading it, and for that chat', async () => {
		const native = {
			capabilities: vi.fn(async () => [{ provider: 'calendar', apiVersion: 'caldav-v1', policyVersion: 'np1', enabled: true, tools: ['nc_calendar_list', 'nc_calendar_read'], conflict: 'read-only', history: 'not-applicable', refresh: 'manual', canRead: true, canWrite: false }]),
			calendarCollections: vi.fn(async () => [collection('x')]), calendarEvents: vi.fn(), calendarEvent: vi.fn(),
		} as unknown as NativeProvidersApi
		const runtime = new ProviderReadRuntime(native)
		await runtime.prepare('a', published, policy, new TurnBudget(), () => {}, signal())
		await runtime.collections(signal(), 'list')
		runtime.finish('a')
		// Without a load, nothing is saved; after a load, only for the chat loaded.
		runtime.finish('b')
		runtime.load('b')
		runtime.finish('a')
		runtime.load('a')
		expect(runtime.hasSources).toBe(true)
		runtime.load('b')
		expect(runtime.hasSources).toBe(false)
	})
})

describe.each(['server', 'own'] as const)('an older chat that opens while a message is on its way (%s)', (mode) => {
	const run = (body: (s: ReturnType<typeof setup>) => Promise<void>) => runIn(body, false, mode)

	it.each([['an existing chat', true], ['a new chat', false]])('sent from %s: the send does not start, nothing goes out, and the older chat keeps its sources', (_name, existing) => run(async (s) => {
		await s.read('Read the room')
		const first = s.host.chat.currentSessionId!
		s.host.chat.newChat()
		if (existing) {
			await s.say('Hello')
		}
		const from = s.host.chat.currentSessionId
		s.room.gone = true
		const opening = openLater(s.host, first)
		const before = s.calls()
		// While a chat opens, the SDK's chat sends nothing (0.3.4): the message stays in the composer, no check starts.
		const release = s.check.hold()
		await s.say('Go on')
		expect([s.check.started, s.host.chat.isBusy, s.host.chat.canSend]).toEqual([false, false, false])
		release()
		opening.release()
		await opening.done
		expect(s.host.chat.currentSessionId).toBe(first)
		expect(s.calls()).toBe(before)
		expect(s.host.refusal).toBe('')
		await expect(s.say('And now?')).rejects.toThrow(REFUSAL_TEXT.access)
		expect(s.calls()).toBe(before)
		if (from) {
			await s.host.chat.openSession(from)
			await s.say('And here?')
			expect(s.calls()).toBe(before + 1)
		}
	}))
})
