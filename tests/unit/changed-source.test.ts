import { describe, expect, it, vi } from 'vitest'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { CHANGED_RESULT, withoutChanged } from '../../src/agent/changedSources.ts'
import { ProviderReadRuntime } from '../../src/providers/readRuntime.ts'
import type { CalendarCollection, CalendarEvent, NativeProvidersApi } from '../../src/providers/client.ts'
import type { FileApi, Identity } from '../../src/integrations/nextcloud/types.ts'
import type { PublishedTool, ScopePolicy } from '../../src/platform/scope.ts'
import { ScopeViolation, TurnBudget } from '../../src/platform/limits.ts'
import { REFUSAL_TEXT, refusalReason } from '../../src/agent/refusal.ts'
import { TURN_TEST_TIMEOUT_MS } from '../helpers/until.ts'
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}${path}` }))
vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'test-csrf' }))
vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

// A change in a source does not lock the chat. Its earlier text is withheld instead.
// A Talk room stands for every app that is read as a whole.
const tools = ['nc_talk_read']
const identity: Identity = { userId: 'alice', binding: 'b', enabled: true, agent: 'nc', serverUrl: 'https://faden.test', development: false, providerReadsEnabled: true, providerSections: ['talk'],
	scopePolicy: { version: 't', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [], tools, sourceClasses: ['standard', 'protected'], downstreamPolicy: 'unverified', destinationAudiences: [], movements: [], developmentLoopback: true } } as Identity

type Step = { toolCalls: { id: string, name: string, arguments: Record<string, unknown> }[] } | { text: string }

function setup(sameId = false) {
	const room = { revision: 'r1', text: 'KICKOFF-MONDAY', audience: 'shared', policyVersion: 'p1', sourceClass: 'standard', gone: false }
	const read = vi.fn(async () => {
		// As the real client reports the server's refusal: its status goes with it.
		if (room.gone) throw Object.assign(new Error('The native provider refused this request.'), { response: { status: 403 } })
		return { history: [{ message: room.text }], resource: { provider: 'talk', resourceId: 'nextcloud:talk:1', collectionId: 'abcd1234', revision: room.revision, policyVersion: room.policyVersion, sourceClass: room.sourceClass, audience: room.audience, filename: '{}' } }
	})
	const native = { capabilities: vi.fn(async () => [{ provider: 'talk', enabled: true, apiVersion: 'talk-25-v4-v1', policyVersion: 'p1', tools, conflict: 'read-only', history: 'audit-only', refresh: 'manual', canRead: true, canWrite: false }]),
		calendarCollections: vi.fn(async () => []), calendarEvents: vi.fn(async () => []), calendarEvent: vi.fn(), communicationRead: read, communicationPropose: vi.fn() } as unknown as NativeProvidersApi
	const files = { identity: async () => identity, assertIdentity: async () => {}, select: vi.fn(), read: vi.fn(), list: vi.fn(), pdf: vi.fn(), propose: vi.fn(), approve: vi.fn(), commit: vi.fn(), nativeProviders: native, scopeResource: vi.fn() } as unknown as FileApi
	let script: Step[] = [], n = 0, between: (() => void) | undefined
	const gateway = new FakeGateway({ serverUrl: identity.serverUrl, agents: [{ slug: 'nc', version: 1, contextLength: 32768, contract: tools.map((name) => ({ name, risk: 'read' })) as never }], users: [{ email: 'alice', password: 'test', agents: ['nc'] }],
		model: () => {
			n++
			const step = script.shift()
			if (step && 'toolCalls' in step) { between?.(); return { toolCalls: step.toolCalls.map((call) => ({ ...call, id: sameId ? 'call_0' : call.id })) } }
			return step ?? { text: 'Answer ' + n }
		} })
	const host = new NextcloudAgent(identity, files, gateway.fetch)
	const readCall = () => ({ id: 'read-' + (n + 1), name: 'nc_talk_read', arguments: { roomToken: 'abcd1234' } })
	return {
		room, host, gateway,
		read: async (text: string) => { script = [{ toolCalls: [readCall()] }]; await host.send(text, false) },
		say: (text: string, steps: Step[] = []) => { script = steps; return host.send(text, false) },
		sent: () => JSON.stringify(gateway.modelCalls.at(-1)?.messages ?? gateway.modelCalls.at(-1)),
		calls: () => gateway.modelCalls.length,
		onModel: (callback: () => void) => { between = callback },
	}
}
const run = async (body: (s: ReturnType<typeof setup>) => Promise<void>, sameId = false) => { const s = setup(sameId); try { await s.host.signIn('alice', 'test'); await body(s) } finally { s.host.stop(); await s.host.dispose() } }

describe('a changed source does not lock the chat', () => {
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

describe('a refusal says why, and that a new chat helps', () => {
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

	it('each text says that a new chat helps', () => {
		for (const text of Object.values(REFUSAL_TEXT)) {
			expect(text).toMatch(/Start a new chat to go on\.$/)
		}
	})

	it('names the reason from where the check stopped, and leaves other errors alone', () => {
		const status = (code: number) => Object.assign(new Error('x'), { response: { status: code } })
		expect(refusalReason(new ScopeViolation('source_forbidden', 'x'))).toBe('access')
		expect(refusalReason(new ScopeViolation('unknown_reference', 'x'))).toBe('access')
		expect(refusalReason(status(404))).toBe('access')
		expect(refusalReason(status(403))).toBe('access')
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
