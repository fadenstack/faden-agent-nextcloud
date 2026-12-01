import { readFileSync } from 'node:fs'
import { describe, expect, it, vi } from 'vitest'
import { DEFAULT_EXEMPT_EDIT_KINDS, EDIT_KINDS } from '@fadenstack/client'
import { markStringsFor } from '@fadenstack/provenance'
import { communicationArguments, communicationEdit } from '../../src/providers/communicationEditKind.ts'
import { nativeProvidersApi } from '../../src/providers/client.ts'
import { mailTools, talkTools } from '../../src/integrations/nextcloud/mailTalk.ts'
import type { MailTalkHost } from '../../src/integrations/nextcloud/mailTalk.ts'

const catalogue = (language: string) => JSON.parse(readFileSync(`l10n/${language}.json`, 'utf8')).translations as Record<string, string>
const bundle = (language: string) => {
	const text = readFileSync(`l10n/${language}.js`, 'utf8')
	return JSON.parse(text.slice(text.indexOf('{'), text.lastIndexOf('}') + 1)) as Record<string, string>
}

describe('The edit kind of a message, decided on the device with the SDK classifier', () => {
	it('is generated unless the model says otherwise, and the exempt kinds are the SDK defaults', async () => {
		expect(await communicationEdit('nc_mail_save_draft', { body: 'Hello' })).toEqual({ editKind: 'generated', exempt: false })
		for (const kind of EDIT_KINDS.filter(k => !['rewritten', 'corrected'].includes(k))) {
			// The person's own words stand behind each exempt kind here: they wrote "Hallo" themselves.
			const edit = await communicationEdit('nc_talk_send_message', { message: 'Hallo', edit_kind: kind, original: 'Hallo' }, 'Send Hallo to the team')
			expect(edit.editKind).toBe(kind)
			expect(edit.exempt).toBe(DEFAULT_EXEMPT_EDIT_KINDS.includes(kind))
		}
		await expect(communicationEdit('nc_mail_save_draft', { body: 'Hello', edit_kind: 'dictated' })).rejects.toThrow('edit_kind must be one of')
	})
	it('keeps the person\'s dictated words unmarked when the agent only corrected them, and marks a rewrite', async () => {
		const original = 'Hi Bob, see you tomorow at 3 in the big meeting room. Bring the slides please.'
		const light = await communicationEdit('nc_mail_save_draft', { body: 'Hi Bob, see you tomorrow at 3 in the big meeting room. Bring the slides, please.', edit_kind: 'rewritten', original }, `Write to Bob: ${original}`)
		expect(light.editKind).toBe('corrected')
		expect(light.exempt).toBe(true)
		expect(light.reason).toContain('small change')
		const rewrite = await communicationEdit('nc_mail_save_draft', { body: 'Dear Bob, I would be delighted to welcome you tomorrow afternoon. Please do bring your presentation.', edit_kind: 'corrected', original })
		expect(rewrite).toMatchObject({ editKind: 'rewritten', exempt: false })
	})
	it("never takes an exempt kind on the model's word alone: the person's own words must stand behind it", async () => {
		const person = 'Tell the team the review moved to Thursday.'
		// No own words at all: the model only claims the kind.
		for (const kind of DEFAULT_EXEMPT_EDIT_KINDS) {
			expect(await communicationEdit('nc_talk_send_message', { message: 'The quarterly review moves to Thursday; please update your slides.', edit_kind: kind }, person))
				.toMatchObject({ editKind: 'rewritten', exempt: false })
		}
		// A tiny "original" that stands in any message does not make a new text a correction or a formatting.
		for (const kind of ['corrected', 'formatted', 'extracted'] as const) {
			expect(await communicationEdit('nc_mail_save_draft', { body: 'Dear team, the quarterly review has moved to Thursday. Please update your slides beforehand.', edit_kind: kind, original: 'the' }, person))
				.toMatchObject({ editKind: 'rewritten', exempt: false })
		}
		// A translation of text the person did not write is marked; of their own words it is not.
		expect(await communicationEdit('nc_mail_save_draft', { body: 'Die Überprüfung wurde auf Donnerstag verschoben.', edit_kind: 'translated', original: 'The review was moved to Thursday by the board.' }, person))
			.toMatchObject({ editKind: 'rewritten', exempt: false })
		expect(await communicationEdit('nc_mail_save_draft', { body: 'Sag dem Team, dass die Besprechung auf Donnerstag verschoben wurde.', edit_kind: 'translated', original: 'Tell the team the review moved to Thursday' }, person))
			.toMatchObject({ editKind: 'translated', exempt: true })
		// Dictated outright: the text itself stands in the person's message.
		expect(await communicationEdit('nc_talk_send_message', { message: 'the review moved to Thursday', edit_kind: 'extracted' }, person))
			.toMatchObject({ editKind: 'extracted', exempt: true })
	})
	it('marks a correction that names no original: when in doubt, mark', async () => {
		expect(await communicationEdit('nc_talk_send_message', { message: 'See you at 3.', edit_kind: 'corrected' })).toEqual({ editKind: 'rewritten', exempt: false })
	})
	it('sends the server the decided kind and never the original text', async () => {
		expect(await communicationArguments('nc_mail_save_draft', { accountRef: '1', body: 'Hello', edit_kind: 'translated', original: 'Hallo' }, 'Translate "Hallo" to English')).toEqual({ accountRef: '1', body: 'Hello', editKind: 'translated' })
		expect(await communicationArguments('nc_mail_send_draft', { draftId: 7, expectedRevision: 'r' })).toEqual({ draftId: 7, expectedRevision: 'r' })
	})
})

describe('The communications preview', () => {
	it('carries the sign-in token so the server can sign the AI record, and the decided kind', async () => {
		const post = vi.fn(async () => { throw new Error('unauthenticated route') })
		const authenticatedPost = vi.fn(async (_path: string, body: unknown) => {
			const { toolName, requestId } = body as { toolName: string, requestId: string }
			return { id: requestId, digest: 'c'.repeat(64), toolName, provider: 'talk', history: 'audit-only', display: [], resource: {}, payload: {} }
		})
		const api = nativeProvidersApi(post as never, authenticatedPost as never)
		await api.communicationPropose!('nc_talk_send_message', { roomToken: 'abcd1234', message: 'Bis morgen', edit_kind: 'corrected', original: 'bis morgen' }, new AbortController().signal, 'Schreib ins Team: bis morgen')
		expect(authenticatedPost).toHaveBeenCalledOnce()
		const [path, body] = authenticatedPost.mock.calls[0]!
		expect(path).toBe('/providers/communications/propose')
		expect((body as { args: unknown }).args).toEqual({ roomToken: 'abcd1234', message: 'Bis morgen', editKind: 'corrected' })
		expect(JSON.stringify(body)).not.toContain('original')
		expect(post).not.toHaveBeenCalled()
	})
})

describe('The tools tell the model about edit kinds and the AI line', () => {
	const host = { files: {}, recordResult: () => {} } as unknown as MailTalkHost
	it.each([['nc_mail_save_draft', mailTools(host)], ['nc_talk_send_message', talkTools(host)]] as const)('%s offers edit_kind and original', (name, tools) => {
		const tool = tools.find(t => t.name === name)!
		const properties = (tool.parameters as { properties: Record<string, { enum?: readonly string[] }> }).properties
		expect(properties.edit_kind?.enum).toEqual([...EDIT_KINDS])
		expect(properties.original).toBeDefined()
		expect(tool.description).toContain('never write that line yourself')
	})
})

describe('The AI line in the app\'s catalogues', () => {
	const mail = {
		de: ['Diese Nachricht wurde im Auftrag von %s mit KI verfasst.', 'Diese Nachricht wurde mit KI verfasst.'],
		fr: ['Ce message a été rédigé avec l\'IA pour le compte de %s.', 'Ce message a été rédigé avec l\'IA.'],
		es: ['Este mensaje se redactó con IA en nombre de %s.', 'Este mensaje se redactó con IA.'],
		zh_CN: ['此邮件由 AI 代表%s起草。', '此邮件由 AI 起草。'],
	}
	it.each(Object.entries(mail))('%s has Mail\'s line word for word, and Talk\'s own entries', (language, [named, plain]) => {
		for (const translations of [catalogue(language), bundle(language)]) {
			expect(translations['This message was drafted with AI on behalf of %s.']).toBe(named)
			expect(translations['This message was drafted with AI.']).toBe(plain)
			const talk = language === 'zh_CN' ? [named!.replace('邮件', '消息'), plain!.replace('邮件', '消息')] : [named, plain]
			expect(translations['This message was drafted with AI on behalf of %1$s.']).toBe(talk[0]!.replace('%s', '%1$s'))
			expect(translations['This message was drafted with AI.%1$.0s']).toBe(`${talk[1]}%1$.0s`)
		}
		expect(named).not.toContain('’')
	})
	it.each(['de', 'fr', 'es', 'zh_CN'])('%s titles the record as the SDK does, so its reader finds it', (language) => {
		expect(catalogue(language)['AI-generated %s']!.replace('%s', 'ID')).toBe(markStringsFor(language.replace('_', '-')).aiGeneratedTitle('ID'))
	})
})
