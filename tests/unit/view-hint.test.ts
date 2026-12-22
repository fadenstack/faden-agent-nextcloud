import { describe, expect, it, vi } from 'vitest'
import type { FetchLike } from '@fadenstack/client'
import { OpenAiFake } from '@fadenstack/testing'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { viewHint } from '../../src/agent/viewHint.ts'
import type { NativeProvidersApi } from '../../src/providers/client.ts'
import type { FileApi, Identity } from '../../src/integrations/nextcloud/types.ts'
import { TURN_TEST_TIMEOUT_MS } from '../helpers/until.ts'
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}${path}` }))
vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

// The hint above the text field in an app's view says only what the chat can do there: read when it offers the app's read
// tool, and change something only when it offers one of the app's write tools.
const READ = {
	notes: ['nc_notes_read', 'Notes view · Ask about a note by its title.'],
	bookmarks: ['nc_bookmarks_read', 'Bookmarks view · Ask about a saved link by its title.'],
	forms: ['nc_forms_read', 'Forms view · Ask about a form\'s questions. The agent does not read answers.'],
	collectives: ['nc_collectives_read', 'Collectives view · Ask about a page by its title.'],
	mail: ['nc_mail_read', 'Mail view · Ask about a message.'],
	spreed: ['nc_talk_read', 'Talk view · Paste the link of the conversation you ask about.'],
	tables: ['nc_tables_read', 'Tables view · Ask about a table or a row by its name.'],
	deck: ['nc_deck_read', 'Deck view · Ask about a card by name.'],
} as const
const WRITE = {
	notes: ['nc_notes_create', 'Notes view · Read notes or create a new one. Switch native editors to Preview before an automatic refresh.'],
	bookmarks: ['nc_bookmarks_create', 'Bookmarks view · Read saved links or prepare a bookmark. Native URL fetching needs your approval.'],
	forms: ['nc_forms_create_form', 'Forms view · Prepare a private form or review a response before submitting it.'],
	collectives: ['nc_collectives_create_page', 'Collectives view · Read the page hierarchy or prepare a page change. Body editing stays in the native app.'],
	mail: ['nc_mail_save_draft', 'Mail view · Read messages or prepare a draft. Sending needs your approval.'],
	spreed: ['nc_talk_send_message', 'Talk view · Paste the link of the conversation, to ask about it or to prepare a message.'],
} as const

describe('the hint in an app\'s view', () => {
	it.each(Object.entries(READ))('%s: none when the app is off, reading when only its read tool is offered', (app, [read, text]) => {
		expect(viewHint(app, ['nc_read_file'])).toBe('')
		expect(viewHint(app, ['nc_read_file', read])).toBe(text)
		expect(text).not.toMatch(/prepare|create|approval|submit/i)
	})

	it.each(Object.entries(WRITE))('%s: a change only when a write tool is offered as well', (app, [write, text]) => {
		const read = READ[app as keyof typeof READ][0]
		expect(viewHint(app, [read, write])).toBe(text)
		expect(viewHint(app, [write]), 'a write tool alone gives no hint').toBe('')
	})

	it('leaves the workflow apps and other pages to the panel', () => {
		expect(viewHint('windmill', ['nc_windmill_read'])).toBeUndefined()
		expect(viewHint('files', ['nc_read_file'])).toBeUndefined()
		expect(viewHint(undefined, [])).toBeUndefined()
	})
})

const identity: Identity = { userId: 'alice', binding: 'b', enabled: true, agent: 'nc', serverUrl: 'https://faden.test', development: false, providerReadsEnabled: true, providerSections: ['mail'],
	scopePolicy: { version: 't', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [], tools: ['nc_mail_read', 'nc_mail_save_draft', 'nc_mail_send_draft'],
		sourceClasses: ['standard'], downstreamPolicy: 'unverified', destinationAudiences: [], movements: [], developmentLoopback: true } } as Identity
const sharedAi = { origin: 'http://ai.lan:11434', host: 'ai.lan', model: 'qwen3:4b', kind: 'ollama', check: null }
// With own AI the server's scope lists only read tools.
const ownIdentity = { ...identity, serverUrl: '', agent: '', aiMode: 'shared', sharedAi,
	scopePolicy: { ...identity.scopePolicy!, tools: ['nc_mail_read'], gatewayOrigin: sharedAi.origin, aiMode: 'shared' } } as Identity

/** The Mail view's hint after one turn; `tools`: what Mail's capabilities offer (the write switch adds the drafts). */
async function hintAfterATurn(mode: 'server' | 'own', tools: string[]): Promise<{ hint: string | undefined, offered: string[] }> {
	const native = {
		capabilities: vi.fn(async () => [{ provider: 'mail', apiVersion: 'mail-api', policyVersion: 'p1', enabled: true, tools, conflict: 'native', history: 'audit-only', refresh: 'child-reload',
			canRead: true, canWrite: tools.length > 1 }]),
		calendarCollections: vi.fn(async () => []), calendarEvents: vi.fn(async () => []), calendarEvent: vi.fn(),
	} as unknown as NativeProvidersApi
	const who = mode === 'own' ? ownIdentity : identity
	const files = { identity: async () => who, assertIdentity: vi.fn(async () => {}), select: vi.fn(), read: vi.fn(), list: vi.fn(), pdf: vi.fn(), propose: vi.fn(), approve: vi.fn(), commit: vi.fn(),
		nativeProviders: native, scopeResource: vi.fn() } as unknown as FileApi
	const gateway = new FakeGateway({ serverUrl: identity.serverUrl, agents: [{ slug: 'nc', version: 1, contextLength: 32768,
		contract: ['nc_mail_read', 'nc_mail_save_draft', 'nc_mail_send_draft'].map((name) => ({ name, risk: name.endsWith('_read') ? 'read' : 'destructive' })) as never }],
	users: [{ email: 'alice', password: 'test', agents: ['nc'] }], model: () => ({ text: 'Done.' }) })
	const ai = new OpenAiFake()
	const ownFetch: FetchLike = (input, init) => {
		if (String(input).endsWith('/chat/completions')) ai.answers.push(OpenAiFake.text('Done.'))
		return ai.fetch(input, init)
	}
	const host = new NextcloudAgent(who, files, mode === 'own' ? ownFetch : gateway.fetch)
	try {
		await (mode === 'own' ? host.connectShared() : host.signIn('alice', 'test'))
		await host.send('Hello', false)
		expect(host.chat.error ?? '').toBe('')
		return { hint: viewHint('mail', host.offeredTools), offered: host.offeredTools }
	} finally { host.stop(); await host.dispose() }
}

describe('the Mail view\'s hint follows the tools the chat offers', () => {
	it('server mode with the write switch: reading and drafts', async () => {
		const { hint, offered } = await hintAfterATurn('server', ['nc_mail_read', 'nc_mail_save_draft', 'nc_mail_send_draft'])
		expect(offered).toEqual(expect.arrayContaining(['nc_mail_read', 'nc_mail_save_draft']))
		expect(hint).toBe('Mail view · Read messages or prepare a draft. Sending needs your approval.')
	})

	it('server mode without the write switch: reading only', async () => {
		const { hint, offered } = await hintAfterATurn('server', ['nc_mail_read'])
		expect(offered).not.toContain('nc_mail_save_draft')
		expect(hint).toBe('Mail view · Ask about a message.')
	})

	it('own AI: reading only, even when Mail would allow drafts', async () => {
		const { hint, offered } = await hintAfterATurn('own', ['nc_mail_read', 'nc_mail_save_draft', 'nc_mail_send_draft'])
		expect(offered).toContain('nc_mail_read')
		expect(offered).not.toContain('nc_mail_save_draft')
		expect(hint).toBe('Mail view · Ask about a message.')
	})

	it('before the first turn: reading, as a change is named only once a turn offered it', () => {
		const files = { identity: async () => identity } as unknown as FileApi
		const host = new NextcloudAgent(identity, files, (() => { throw new Error('No request is made.') }) as FetchLike)
		expect(host.offeredTools).toEqual(['nc_mail_read'])
		expect(viewHint('mail', host.offeredTools)).toBe('Mail view · Ask about a message.')
		const off = new NextcloudAgent({ ...identity, providerSections: [] }, files, (() => { throw new Error('No request is made.') }) as FetchLike)
		expect(viewHint('mail', off.offeredTools)).toBe('')
	})

	it('Mail off: no hint', async () => {
		const { hint } = await hintAfterATurn('server', [])
		expect(hint).toBe('')
	})
})
