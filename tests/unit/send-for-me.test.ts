import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it, vi } from 'vitest'
import { ApprovalPart, type UiStrings } from '@fadenstack/ui'
import { lastToolResults } from '@fadenstack/testing'
import { createApp, markRaw, nextTick } from 'vue'
import AgentChat from '../../src/components/AgentChat.vue'
import NextcloudApproval from '../../src/components/NextcloudApproval.vue'
import SendForMeSettings from '../../src/components/SendForMeSettings.vue'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import type { FileApi, Identity, SendForMe, SendForMeApi } from '../../src/integrations/nextcloud/types.ts'
import type { CommunicationProposal, NativeProvidersApi } from '../../src/providers/client.ts'
import type { ProviderResource } from '../../src/providers/scope.ts'
import { TURN_TEST_TIMEOUT_MS, until } from '../helpers/until.ts'
// These tests run whole agent turns; a turn takes longer on a busy machine (tests/helpers/until.ts).
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

// "Send for me (preview)": the administrator's "Allow sending" and the person's own setting decide whether the agent
// may send in Mail or Talk; each message still waits for the person's Allow on its card.
const rev = 'a'.repeat(64)
const tools = ['nc_mail_read', 'nc_mail_save_draft', 'nc_mail_send_draft', 'nc_talk_read', 'nc_talk_send_message']
const OFF = 'Sending is off. The draft is saved in Mail; send it there yourself, or turn on Send for me in the settings.'
const CARD_LINE = 'Send for me (preview). Once sent, the message cannot be called back.'
const TEXT = 'When you turn this on, the agent can send a mail or post a Talk message in your name. Each one still waits for your Allow and shows who will receive it. Once sent, it cannot be called back. This is a preview and can make mistakes: read each message before you allow it. You can turn this off at any time.'

const allowed: SendForMe = { available: true, on: false, mail: true, talk: true }

type Reply = { text: string } | { toolCalls: { id: string, name: string, arguments: Record<string, unknown> }[] }

/** A started agent with Mail and Talk on; `server.on` is the person's setting as the server sees it at each turn. */
function setup(sendForMe: SendForMe | undefined, script: (round: number, results: Map<string, string>) => Reply = () => ({ text: 'Done.' })) {
	const server = { on: sendForMe?.on === true }
	const identity: Identity = { userId: 'alice', binding: 'native-session', enabled: true, agent: 'communications', serverUrl: 'https://faden.test', development: false,
		providerReadsEnabled: true, providerSections: ['mail', 'talk'], sendForMe,
		scopePolicy: { version: 'send-for-me', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [], tools, sourceClasses: ['standard'], downstreamPolicy: 'unverified',
			destinationAudiences: ['unknown', 'shared'], movements: [{ source: 'standard', destination: 'unknown' }, { source: 'standard', destination: 'shared' }], developmentLoopback: true } }
	const resource = (provider: 'mail' | 'talk'): ProviderResource => ({ provider, resourceId: `nextcloud:${provider}:1`, collectionId: provider === 'mail' ? '1' : 'abcd1234', revision: rev, policyVersion: 'native-policy',
		sourceClass: 'standard', audience: provider === 'mail' ? 'unknown' : 'shared', filename: provider === 'mail' ? '{"accountId":"1"}' : '{}' })
	const capability = (provider: 'mail' | 'talk', names: string[]) => ({ provider, enabled: true, apiVersion: provider === 'mail' ? 'mail-5.13-api' : 'talk-25-v4-v1', policyVersion: 'native-policy', tools: names,
		conflict: names.length > 1 ? 'native' as const : 'read-only' as const, history: 'audit-only' as const, refresh: 'child-reload' as const, canRead: true, canWrite: names.length > 1 })
	const native: NativeProvidersApi = {
		// The server's list for this turn: Talk sends only while the person's setting is on; Mail keeps its send tool.
		capabilities: vi.fn(async () => [capability('mail', tools.slice(0, 3)), capability('talk', server.on ? tools.slice(3) : ['nc_talk_read'])]),
		calendarCollections: vi.fn(async () => []), calendarEvents: vi.fn(async () => []), calendarEvent: vi.fn(), calendarPropose: vi.fn(), calendarApprove: vi.fn(), calendarCommit: vi.fn(),
		communicationRead: vi.fn(async (provider) => ({ resource: resource(provider), content: { revision: rev } })),
		communicationPropose: vi.fn(async (toolName, input): Promise<CommunicationProposal> => {
			if (toolName === 'nc_mail_send_draft' && !server.on) {
				throw Object.assign(new Error(OFF), { response: { status: 403, data: { message: OFF } } })
			}
			const provider = toolName.startsWith('nc_mail_') ? 'mail' : 'talk'
			return { id: 'b'.repeat(48), digest: 'c'.repeat(64), provider, toolName, target: 'Synthetic communication', payload: { ...input }, before: null, resource: resource(provider),
				expires: Date.now() / 1000 + 600, history: 'audit-only', limitation: 'Native last-write-wins; audit only, no Undo.', display: [] }
		}),
		communicationApprove: vi.fn(async () => ({ approved: true })), communicationCancel: vi.fn(async () => ({})), communicationCommit: vi.fn(),
	}
	const api: SendForMeApi = {
		get: vi.fn(async () => ({ ...allowed, ...sendForMe, on: server.on })),
		set: vi.fn(async (on: boolean) => {
			server.on = on
			return { ...allowed, ...sendForMe, on }
		}),
	}
	const files: FileApi = { identity: async () => identity, assertIdentity: async () => {}, select: vi.fn(), read: vi.fn(), list: vi.fn(), pdf: vi.fn(), propose: vi.fn(), approve: vi.fn(), commit: vi.fn(),
		nativeProviders: native, scopeResource: vi.fn(), sendForMe: api }
	// What the model is offered at each request, and the replies the test scripts.
	const offered: string[][] = []
	let round = 0
	const gateway = new FakeGateway({ serverUrl: identity.serverUrl, agents: [{ slug: identity.agent, version: 1, contract: tools.map(name => ({ name, risk: name.endsWith('_read') ? 'read' : 'destructive' })) }],
		users: [{ email: 'alice', password: 'test', agents: [identity.agent] }],
		model: (request) => {
			offered.push(request.tools.map(tool => tool.name))
			return script(++round, lastToolResults(request))
		} })
	const host = new NextcloudAgent(identity, files, gateway.fetch)
	return { host, native, api, server, offered }
}

async function pending(host: NextcloudAgent): Promise<ApprovalPart> {
	let part: ApprovalPart | undefined
	await until(() => {
		part = host.chat.turns.flatMap(t => [...t.parts]).find(p => p instanceof ApprovalPart) as ApprovalPart | undefined
		expect(part?.isPending).toBe(true)
	}, { chat: host.chat })
	return part!
}

describe('Send for me: which tools the agent has', () => {
	it.each([
		['an older server without the setting', undefined, false],
		['sending allowed in Mail only', { available: true, on: true, mail: true, talk: false }, false],
		['sending allowed in Talk', { available: true, on: false, mail: false, talk: true }, true],
	])('registers nc_talk_send_message only when the administrator allows sending in Talk: %s', async (_name, sendForMe, registered) => {
		const run = setup(sendForMe)
		try {
			await run.host.signIn('alice', 'test')
			const names = run.host.agent.tools.map(tool => tool.name)
			expect(names).toContain('nc_talk_read')
			expect(names.includes('nc_talk_send_message')).toBe(registered)
			// Mail keeps its send tool whenever Mail writes are on: with sending off it says so.
			expect(names).toContain('nc_mail_send_draft')
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it('offers the Talk send tool to the model only while the person\'s setting is on, from the next message on', async () => {
		const run = setup(allowed)
		try {
			await run.host.signIn('alice', 'test')
			await run.host.send('First', false)
			expect(run.offered.at(-1)).toContain('nc_talk_read')
			expect(run.offered.at(-1)).not.toContain('nc_talk_send_message')
			expect(run.offered.at(-1)).toContain('nc_mail_send_draft')
			// Turned on in the panel: the next message has it, in the same chat and without a reload.
			await run.api.set(true)
			await run.host.send('Second', false)
			expect(run.offered.at(-1)).toContain('nc_talk_send_message')
			await run.api.set(false)
			await run.host.send('Third', false)
			expect(run.offered.at(-1)).not.toContain('nc_talk_send_message')
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it('answers a Mail send with the off-message while sending is off: declined by the app, no card, nothing proposed', async () => {
		let seen = ''
		const run = setup(allowed, (round, results) => {
			if (round === 1) return { toolCalls: [{ id: 'send', name: 'nc_mail_send_draft', arguments: { draftId: 7, expectedRevision: rev } }] }
			seen = results.get('send') ?? ''
			return { text: 'Sending is off; the draft is in Mail.' }
		})
		try {
			await run.host.signIn('alice', 'test')
			await run.host.send('Send the draft to Bob', false)
			// The model gets the words, and tells the person: the draft stays in Mail.
			expect(seen).toContain(`declined by the app (${OFF})`)
			expect(run.api.get).toHaveBeenCalledTimes(1)
			expect(run.native.communicationPropose).not.toHaveBeenCalled()
			expect(run.native.communicationApprove).not.toHaveBeenCalled()
			expect(run.native.communicationCommit).not.toHaveBeenCalled()
			expect(run.host.chat.turns.flatMap(t => [...t.parts]).some(p => p instanceof ApprovalPart)).toBe(false)
		} finally { run.host.stop(); await run.host.dispose() }
	})

	it('declines a Talk send offered at the start of the turn when the setting was turned off since', async () => {
		let seen = ''
		const run = setup({ ...allowed, on: true }, (round, results) => {
			if (round === 1) {
				run.server.on = false
				return { toolCalls: [{ id: 'send', name: 'nc_talk_send_message', arguments: { roomToken: 'abcd1234', message: 'See you at three.' } }] }
			}
			seen = results.get('send') ?? ''
			return { text: 'Sending is off.' }
		})
		try {
			await run.host.signIn('alice', 'test')
			await run.host.send('Tell the team', false)
			expect(run.offered[0]).toContain('nc_talk_send_message')
			expect(seen).toContain('declined by the app (Sending is off. Post the message in Talk yourself, or turn on Send for me in the settings.)')
			expect(run.native.communicationPropose).not.toHaveBeenCalled()
		} finally { run.host.stop(); await run.host.dispose() }
	})
})

describe('Send for me: what the person sees', () => {
	it.each(['nc_mail_send_draft', 'nc_talk_send_message', 'nc_mail_save_draft'])('%s: a send card says above Allow that it cannot be called back', async name => {
		const args = name === 'nc_mail_send_draft' ? { draftId: 7, expectedRevision: rev } : name === 'nc_talk_send_message' ? { roomToken: 'abcd1234', message: 'See you at three.' }
			: { accountRef: '1', subject: 'Plan', body: 'Hi Bob', recipients: ['bob@example.invalid'] }
		const run = setup({ ...allowed, on: true }, round => round === 1 ? { toolCalls: [{ id: 'write', name, arguments: args }] } : { text: 'Done.' })
		const root = document.createElement('div')
		document.body.append(root)
		let app: ReturnType<typeof createApp> | undefined
		let sent: Promise<void> | undefined
		try {
			await run.host.signIn('alice', 'test')
			sent = run.host.send('Do it', false)
			const part = await pending(run.host)
			app = createApp(NextcloudApproval, { host: run.host, part, strings: { allow: 'Allow', deny: 'Deny' } as UiStrings })
			app.mount(root)
			const line = root.querySelector('.fadenstack-send-note')
			if (name === 'nc_mail_save_draft') {
				expect(line).toBeNull()
				return
			}
			expect(line?.textContent?.trim()).toBe(CARD_LINE)
			const allow = [...root.querySelectorAll('button')].find(button => button.textContent?.trim() === 'Allow')!
			expect(line!.compareDocumentPosition(allow) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
		} finally { app?.unmount(); root.remove(); run.host.stop(); await sent?.catch(() => {}); await run.host.dispose() }
	})

	it('shows "Send for me (preview)" in the panel\'s settings only when the administrator allows sending, and switches it on the server', async () => {
		vi.stubGlobal('ResizeObserver', class {

			observe() {} disconnect() {}

		})
		for (const sendForMe of [{ ...allowed, available: false, mail: false, talk: false }, allowed]) {
			const run = setup(sendForMe)
			await run.host.signIn('alice', 'test')
			const root = document.createElement('div')
			document.body.append(root)
			const app = createApp(AgentChat, { host: markRaw(run.host) })
			app.mount(root)
			try {
				run.host.chat.setSettingsOpen(true)
				await nextTick()
				const items = [...root.querySelectorAll<HTMLButtonElement>('.fdn-menu-item')]
				const item = items.find(button => button.textContent?.trim() === 'Send for me (preview)')
				if (!sendForMe.available) {
					expect(item).toBeUndefined()
					continue
				}
				// Where "Source code" sits: in the settings, above it and above Sign out.
				expect(items.indexOf(item!)).toBeLessThan(items.findIndex(button => button.textContent?.includes('Source code (AGPL-3.0)')))
				item!.click()
				const toggle = await until(() => {
					const input = document.querySelector<HTMLInputElement>('.fadenstack-send-for-me input[role="switch"]')
					expect(input?.disabled).toBe(false)
					return input!
				})
				const view = document.querySelector('.fadenstack-send-for-me')!
				expect(view.textContent).toContain('Let the agent send mail and Talk messages for me')
				expect(view.textContent).toContain(TEXT)
				expect(document.body.textContent).toContain('Send for me (preview)')
				expect(toggle.checked).toBe(false)
				toggle.click()
				await until(() => expect(run.api.set).toHaveBeenCalledWith(true))
				await until(() => expect(toggle.checked).toBe(true))
				expect(run.server.on).toBe(true)
				toggle.click()
				await until(() => expect(run.api.set).toHaveBeenLastCalledWith(false))
				await until(() => expect(toggle.checked).toBe(false))
				// Nextcloud's dialog sets up its focus trap after it opens; let it, so unmounting does not race it.
				await new Promise(resolve => setTimeout(resolve, 100))
			} finally { app.unmount(); root.remove(); run.host.stop(); await run.host.dispose() }
		}
		vi.unstubAllGlobals()
	})

	it('keeps the switch at what the server keeps when switching fails, and says why', async () => {
		const api: SendForMeApi = {
			get: vi.fn(async () => allowed),
			set: vi.fn(async () => { throw Object.assign(new Error('The administrator has not allowed sending.'), { response: { status: 403, data: { message: 'The administrator has not allowed sending.' } } }) }),
		}
		const root = document.createElement('div')
		document.body.append(root)
		const app = createApp(SendForMeSettings, { api, initial: allowed })
		app.mount(root)
		try {
			const toggle = await until(() => {
				const input = document.querySelector<HTMLInputElement>('.fadenstack-send-for-me input[role="switch"]')
				expect(input?.disabled).toBe(false)
				return input!
			})
			toggle.click()
			await until(() => expect(document.querySelector('.fadenstack-send-for-me [role="alert"]')?.textContent).toContain('The administrator has not allowed sending.'))
			expect(toggle.checked).toBe(false)
			await new Promise(resolve => setTimeout(resolve, 100))
		} finally { app.unmount(); root.remove() }
	})

	it('has its texts in every catalogue, the German ones as Compliance wrote them', () => {
		const de = JSON.parse(readFileSync(resolve(process.cwd(), 'l10n/de.json'), 'utf8')).translations as Record<string, string>
		expect(de['Send for me (preview)']).toBe('Für mich senden (Vorschau)')
		expect(de['Let the agent send mail and Talk messages for me']).toBe('Den Agenten E-Mails und Talk-Nachrichten für mich senden lassen')
		expect(de[TEXT]).toBe('Wenn Sie das einschalten, kann der Agent in Ihrem Namen eine E-Mail senden oder eine Talk-Nachricht schreiben. Jede wartet weiter auf Ihr Erlauben und zeigt, wer sie erhält. Gesendet lässt sie sich nicht zurückholen. Dies ist eine Vorschau und kann Fehler machen: Lesen Sie jede Nachricht, bevor Sie sie erlauben. Sie können das jederzeit ausschalten.')
		expect(de[CARD_LINE]).toBe('Für mich senden (Vorschau). Einmal gesendet, lässt sich die Nachricht nicht zurückholen.')
		expect(de[OFF]).toBe('Senden ist aus. Der Entwurf liegt in Mail; senden Sie ihn dort selbst, oder schalten Sie „Für mich senden“ in den Einstellungen ein.')
		for (const language of ['es', 'fr', 'zh_CN']) {
			const catalogue = JSON.parse(readFileSync(resolve(process.cwd(), `l10n/${language}.json`), 'utf8')).translations as Record<string, string>
			for (const key of ['Allow sending', 'Send for me (preview)', 'Let the agent send mail and Talk messages for me', TEXT, CARD_LINE, OFF]) {
				expect(catalogue[key], `${language}: ${key}`).toBeTruthy()
			}
		}
		// French typography: a no-break space before a colon or semicolon, the curly apostrophe; Chinese: full-width.
		const fr = JSON.parse(readFileSync(resolve(process.cwd(), 'l10n/fr.json'), 'utf8')).translations as Record<string, string>
		for (const key of [TEXT, OFF]) {
			expect(fr[key]).not.toMatch(new RegExp(`[^${String.fromCharCode(0xA0)}][:;]`))
			expect(fr[key]).not.toContain('\'')
		}
		const zh = JSON.parse(readFileSync(resolve(process.cwd(), 'l10n/zh_CN.json'), 'utf8')).translations as Record<string, string>
		expect(zh[TEXT]).not.toMatch(/[,.:;]/)
	})
})
