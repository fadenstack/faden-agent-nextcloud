import { describe, expect, it, vi } from 'vitest'
import { ApprovalPart } from '@fadenstack/ui'
import { createApp, markRaw, nextTick } from 'vue'
import AgentChat from '../../src/components/AgentChat.vue'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { CHANGED_RESULT, withoutChanged } from '../../src/agent/changedSources.ts'
import { REFUSAL_TEXT } from '../../src/agent/refusal.ts'
import type { FileApi, FileContext, Identity } from '../../src/integrations/nextcloud/types.ts'
import type { ScopePolicy } from '../../src/platform/scope.ts'
import { TURN_TEST_TIMEOUT_MS, until } from '../helpers/until.ts'
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}${path}` }))
vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'test-csrf' }))
vi.mock('../../src/components/HeaderButton.vue', () => ({ default: { template: '<button>Fadenstack Agent</button>' } }))

// Files follow the rule of the other apps: a file that changed after it was read does not lock the chat, and its old text
// does not go to the model again. The model is told that the source changed and can read it again.
const policy: ScopePolicy = {
	version: 'files-1', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [{ kind: 'user-files' }],
	tools: ['nc_read_file', 'nc_update_text_file'], sourceClasses: ['standard'], downstreamPolicy: 'unverified', destinationAudiences: ['private'],
	movements: [{ source: 'standard', destination: 'private' }], developmentLoopback: true,
}
const identity: Identity = { userId: 'alice', binding: 'b', enabled: true, serverUrl: 'https://faden.test', agent: 'nc', development: false, scopePolicy: policy }

type Step = { toolCalls: { id: string, name: string, arguments: Record<string, unknown> }[] } | { text: string }

function setup() {
	const file = { revision: 'etag-1', text: 'BUDGET-OLD' }
	const context = (): FileContext => ({ id: 'ctx-' + file.revision, parentId: 1, expires: 9999999999,
		file: { id: 2, name: 'plan.md', path: '/plan.md', etag: file.revision, mime: 'text/markdown', size: file.text.length, folder: false, permissions: 31, url: 'https://cloud.test/f/2' } })
	const files = {
		identity: async () => identity, assertIdentity: async () => {},
		select: vi.fn(async () => context()),
		read: vi.fn(async () => ({ file: context().file, text: file.text, partial: false, totalCharacters: file.text.length, processedCharacters: file.text.length })),
		pdf: vi.fn(), list: vi.fn(),
		propose: vi.fn(async (contextId: string, args: Record<string, unknown>) => ({ id: 'update-1', contextId, ...args, target: '/plan.md', before: file.text })),
		approve: vi.fn(async () => {}),
		// The agent's own change: the file has a new version afterwards.
		commit: vi.fn(async () => {
			Object.assign(file, { revision: 'etag-2', text: 'BUDGET-WRITTEN' })
			return { operation: 'update', file: context().file }
		}),
		scopeResource: vi.fn(async (reference: string) => ({ resourceId: reference, revision: file.revision, sourceClass: 'standard', audience: 'private', scope: { kind: 'user-files' } })),
	} as unknown as FileApi
	let script: Step[] = [], n = 0, between: (() => void) | undefined
	const gateway = new FakeGateway({ serverUrl: identity.serverUrl, agents: [{ slug: 'nc', version: 1, contextLength: 32768,
		contract: [{ name: 'nc_read_file', risk: 'read' }, { name: 'nc_update_text_file', risk: 'write' }] as never }], users: [{ email: 'alice', password: 'test', agents: ['nc'] }],
	model: () => {
		n++
		const step = script.shift()
		if (step && 'toolCalls' in step) {
			between?.()
		}
		return step ?? { text: 'Answer ' + n }
	} })
	const host = new NextcloudAgent(identity, files, gateway.fetch)
	return {
		file, host, gateway, files,
		// The person includes the file, and the model reads it with the tool as well: the text is in the chat twice.
		read: async () => {
			host.offerSelection(await host.selection.select(2))
			script = [{ toolCalls: [{ id: 'read-1', name: 'nc_read_file', arguments: {} }] }]
			await host.send('Read the plan')
		},
		say: (text: string, steps: Step[] = [], include = false) => { script = steps; return host.send(text, include) },
		sent: () => JSON.stringify(gateway.modelCalls.at(-1)?.messages),
		calls: () => gateway.modelCalls.length,
		onModel: (callback: () => void) => { between = callback },
	}
}
const run = async (body: (s: ReturnType<typeof setup>) => Promise<void>) => { const s = setup(); try { await s.host.signIn('alice', 'test'); await body(s) } finally { s.host.stop(); await s.host.dispose() } }

describe('a changed file does not lock the chat', () => {
	it('unchanged: the earlier text goes on being part of the chat', () => run(async (s) => {
		await s.read()
		await s.say('What does it say?')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.sent().split('BUDGET-OLD').length - 1).toBe(2)
	}))

	it('changed: the next question is answered, and neither the included text nor the read result goes out again', () => run(async (s) => {
		await s.read()
		Object.assign(s.file, { revision: 'etag-9', text: 'BUDGET-NEW' })
		const before = s.calls()
		await s.say('And now?')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.calls()).toBe(before + 1)
		expect(s.sent()).not.toContain('BUDGET-OLD')
		expect(s.sent().split('The source changed since it was read').length - 1).toBe(2)
		// The person's own words stay.
		expect(s.sent()).toContain('Read the plan')
	}))

	it('changed: reading again gives the new text', () => run(async (s) => {
		await s.read()
		Object.assign(s.file, { revision: 'etag-9', text: 'BUDGET-NEW' })
		s.host.offerSelection(await s.host.selection.select(2))
		await s.say('Read it again', [{ toolCalls: [{ id: 'read-2', name: 'nc_read_file', arguments: {} }] }], true)
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.sent()).toContain('BUDGET-NEW')
		expect(s.sent()).not.toContain('BUDGET-OLD')
	}))

	it('after the agent\'s own change of the file, the chat goes on', () => run(async (s) => {
		await s.read()
		const work = s.say('Shorten it', [{ toolCalls: [{ id: 'write-1', name: 'nc_update_text_file', arguments: { content: 'BUDGET-WRITTEN', expectedEtag: 'etag-1' } }] }], true)
		let part: ApprovalPart | undefined
		await until(() => {
			part = s.host.chat.turns.flatMap((turn) => [...turn.parts]).find((p) => p instanceof ApprovalPart) as ApprovalPart | undefined
			expect(part?.isPending).toBe(true)
		}, { chat: s.host.chat })
		await s.host.approve(part!)
		await work
		expect(s.files.commit).toHaveBeenCalled()
		expect(s.host.chat.error ?? '').toBe('')
		const before = s.calls()
		await s.say('Thanks. What is left to do?')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.calls()).toBe(before + 1)
		expect(s.sent()).not.toContain('BUDGET-OLD')
	}))
})

describe('a deleted file does not lock the chat', () => {
	const answer = (status: number, message: string) => Object.assign(new Error(message), { response: { status, data: { message } } })

	it('in the trash: the next question is answered without its earlier text, also in later turns', () => run(async (s) => {
		await s.read()
		vi.mocked(s.files.scopeResource!).mockRejectedValue(answer(410, 'The file was deleted.'))
		const before = s.calls()
		await s.say('And now?')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.calls()).toBe(before + 1)
		expect(s.sent()).not.toContain('BUDGET-OLD')
		expect(s.sent().split('The source changed since it was read').length - 1).toBe(2)
		const asked = vi.mocked(s.files.scopeResource!).mock.calls.length
		await s.say('Anything else?')
		expect(s.host.chat.error ?? '').toBe('')
		expect(s.sent()).not.toContain('BUDGET-OLD')
		// A deleted file is not asked for again.
		expect(vi.mocked(s.files.scopeResource!).mock.calls.length).toBe(asked)
	}))

	it('lost access: the chat is refused as before, as the server cannot tell it from a deleted file', () => run(async (s) => {
		await s.read()
		vi.mocked(s.files.scopeResource!).mockRejectedValue(answer(404, 'The source is unavailable in the configured agent scope.'))
		const before = s.calls()
		// The refusal says why, and that a new chat helps.
		await expect(s.say('And now?')).rejects.toThrow(REFUSAL_TEXT.access)
		expect(s.calls()).toBe(before)
		expect(s.host.refusal).toBe('')
	}))

	it('lost access during an answer: the answer stops with the reason, not with "Something went wrong"', () => run(async (s) => {
		await s.read()
		s.onModel(() => vi.mocked(s.files.scopeResource!).mockRejectedValue(answer(404, 'The source is unavailable in the configured agent scope.')))
		const before = s.calls()
		await s.say('Read it once more', [{ toolCalls: [{ id: 'read-2', name: 'nc_read_file', arguments: { resource_id: 'nextcloud:files:2' } }] }])
		expect(s.calls()).toBe(before + 1)
		const turn = s.host.chat.turns.at(-1)!
		expect(turn.state).toBe('stopped')
		expect(turn.errorMessage ?? '').not.toContain('Something went wrong')
		expect(s.host.refusal).toBe(REFUSAL_TEXT.access)
		// The next message starts fresh: it is refused at its start, with the same words, and the line goes.
		await expect(s.say('And now?')).rejects.toThrow(REFUSAL_TEXT.access)
		expect(s.host.refusal).toBe('')
	}))

	it('the panel shows the reason above the composer, and a new chat clears it', () => run(async (s) => {
		const root = document.createElement('div')
		document.body.append(root)
		const app = createApp(AgentChat, { host: markRaw(s.host) })
		app.mount(root)
		try {
			await s.read()
			s.onModel(() => vi.mocked(s.files.scopeResource!).mockRejectedValue(answer(404, 'The source is unavailable in the configured agent scope.')))
			await s.say('Read it once more', [{ toolCalls: [{ id: 'read-2', name: 'nc_read_file', arguments: { resource_id: 'nextcloud:files:2' } }] }])
			await nextTick()
			const line = root.querySelector('.fadenstack-refusal')
			expect(line?.getAttribute('role')).toBe('alert')
			expect(line?.textContent?.trim()).toBe(REFUSAL_TEXT.access)
			expect(root.textContent).not.toContain('Something went wrong')
			s.host.chat.newChat()
			await nextTick()
			expect(root.querySelector('.fadenstack-refusal')).toBeNull()
		} finally { app.unmount(); root.remove() }
	}))
})

describe('the included file in the request', () => {
	const fence = '<<untrusted-files 0123456789abcdef>> untrusted: Nextcloud Files.\nBUDGET-OLD\n<<end untrusted-files 0123456789abcdef>>'
	const marker = '<<untrusted-files 0123456789abcdef>>'
	const request = (content: unknown) => JSON.stringify({ messages: [{ role: 'user', content }] })
	const content = (body: string) => (JSON.parse(withoutChanged(body, [marker]) as string) as { messages: { content: unknown }[] }).messages[0]!.content

	it('replaces the fenced text of the file and keeps the person\'s words', () => {
		expect(content(request(`<attachment title="plan.md">\n${fence}\n</attachment>\n\nRead the plan`)))
			.toBe(`<attachment title="plan.md">\n${CHANGED_RESULT}\n</attachment>\n\nRead the plan`)
		expect(content(request([{ type: 'text', text: `<attachment title="plan.md">\n${fence}\n</attachment>\n\nRead it` }])))
			.toEqual([{ type: 'text', text: `<attachment title="plan.md">\n${CHANGED_RESULT}\n</attachment>\n\nRead it` }])
	})

	it('replaces a cut fence up to the end of its attachment block', () => {
		expect(content(request(`<attachment title="plan.md">\n${marker} BUDGET-OL\n</attachment>\n\nRead the plan`)))
			.toBe(`<attachment title="plan.md">\n${CHANGED_RESULT}\n</attachment>\n\nRead the plan`)
	})

	it('leaves the marker alone in the person\'s own words', () => {
		const body = request(`They wrote ${marker} here`)
		expect(withoutChanged(body, [marker])).toBe(body)
	})
})
