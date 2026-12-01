import { describe, expect, it, vi } from 'vitest'
import {
	buildContactVcard,
	buildEventIcs,
	buildTaskIcs,
	calendarTools,
	freeTextEditKind,
	marksFreeText,
	patchIcs,
	patchVcard,
} from '../../src/integrations/nextcloud/caldav.ts'

const MARK = 'X-FADENSTACK-AI-GENERATED:TRUE'
const RECORD = 'X-FADENSTACK-AI-RECORD-ID'
const event = { uid: 'e1', summary: 'Quarterly review', startUtc: '2027-01-12T09:00:00Z', endUtc: '2027-01-12T10:00:00Z' }
const task = { uid: 't1', summary: 'Send the slides', dueDate: '2027-01-11' }
const contact = { uid: 'c1', fn: 'Alex Example', email: 'alex@example.invalid', tel: '+49 555 0199', categories: 'Customers' }
const written = 'We go through the open points of the quarter and agree who follows up on each of them.'

function marked(component: string, lines: string): string {
	const body = component === 'VCARD'
		? `BEGIN:VCARD\r\nVERSION:3.0\r\nUID:c1\r\nFN:Alex Example\r\n${lines}END:VCARD\r\n`
		: `BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\nBEGIN:${component}\r\nUID:x1\r\nDTSTAMP:20261201T100000Z\r\n${component === 'VEVENT' ? 'DTSTART:20270112T090000Z\r\nDTEND:20270112T100000Z\r\n' : ''}SUMMARY:Review\r\n${lines}END:${component}\r\nEND:VCALENDAR\r\n`
	return body
}

describe('AI mark on calendar events, tasks and contacts: free text the agent wrote, nothing else', () => {
	it('a title-only create carries no mark and no CLASS', () => {
		for (const raw of [buildEventIcs(event), buildTaskIcs(task), buildContactVcard(contact)]) {
			expect(raw).not.toContain('X-FADENSTACK-AI')
			expect(raw).not.toContain('CLASS')
		}
		expect(buildEventIcs({ ...event, location: 'Room 4' })).not.toContain('X-FADENSTACK-AI')
	})

	it('a generated description or note is marked, whatever its length, and never carries a client record id', () => {
		for (const raw of [
			buildEventIcs({ ...event, description: written }),
			buildEventIcs({ ...event, description: 'Bring slides' }),
			buildTaskIcs({ ...task, description: written }),
			buildContactVcard({ ...contact, note: written }),
		]) {
			expect(raw).toContain(MARK)
			expect(raw).not.toContain(RECORD)
			expect(raw).not.toContain('CLASS')
		}
	})

	it('a dictated description (the person\'s own words, declared corrected) and a translation are not marked', () => {
		expect(buildEventIcs({ ...event, description: written, editKind: 'corrected' })).not.toContain('X-FADENSTACK-AI')
		expect(buildTaskIcs({ ...task, description: written, editKind: 'translated' })).not.toContain('X-FADENSTACK-AI')
		expect(buildContactVcard({ ...contact, note: written, editKind: 'extracted' })).not.toContain('X-FADENSTACK-AI')
		expect(buildEventIcs({ ...event, description: written, editKind: 'summarised' })).toContain(MARK)
	})

	it('decides the edit kind as the SDK does: generated new text, the similarity classifier for a change', () => {
		expect(freeTextEditKind(written)).toBe('generated')
		expect(freeTextEditKind(written, '  ')).toBe('generated')
		expect(freeTextEditKind('We go through the open points of the quarter and agree who follows up on each one.', written)).toBe('corrected')
		expect(freeTextEditKind('Cancelled: the review moves to February, details follow by mail.', written)).toBe('rewritten')
		// A declared correction that changed too much is a rewrite; a declared translation stays one.
		expect(freeTextEditKind('Cancelled: the review moves to February, details follow by mail.', written, 'corrected')).toBe('rewritten')
		expect(freeTextEditKind('Wir gehen die offenen Punkte durch.', written, 'translated')).toBe('translated')
		expect(marksFreeText(written, 'corrected')).toBe(false)
		expect(marksFreeText('', 'generated')).toBe(false)
		expect(marksFreeText(written, 'rewritten')).toBe(true)
	})

	it('a corrected description keeps an earlier mark exactly as it was, and adds none to an unmarked entry', () => {
		const earlier = marked('VEVENT', `DESCRIPTION:${written}\r\n${MARK}\r\n${RECORD}:rec-earlier\r\n`)
		const corrected = patchIcs(earlier, 'VEVENT', { DESCRIPTION: 'We go through the open points of the quarter and agree who follows up on each one.' })
		expect(corrected).toContain(MARK)
		expect(corrected).toContain(`${RECORD}:rec-earlier`)
		const plain = patchIcs(marked('VTODO', `DESCRIPTION:${written}\r\n`), 'VTODO', { DESCRIPTION: 'We go through the open points of the quarter and agree who follows up on each one.' })
		expect(plain).not.toContain('X-FADENSTACK-AI')
	})

	it('data-only edits keep an earlier mark as it is', () => {
		const earlier = marked('VEVENT', `DESCRIPTION:${written}\r\n${MARK}\r\n${RECORD}:rec-earlier\r\n`)
		const retitled = patchIcs(earlier, 'VEVENT', { SUMMARY: 'Quarterly review (moved)', LOCATION: 'Room 5' })
		expect(retitled).toContain(MARK)
		expect(retitled).toContain(`${RECORD}:rec-earlier`)
		expect(patchIcs(marked('VTODO', ''), 'VTODO', { STATUS: 'COMPLETED', 'PERCENT-COMPLETE': '100' })).not.toContain('X-FADENSTACK-AI')
		expect(patchVcard(marked('VCARD', ''), { TEL: '+49 555 0100' })).not.toContain('X-FADENSTACK-AI')
	})

	it('rewritten free text is marked again: the flag set, the earlier record id dropped for the server to replace', () => {
		const earlier = marked('VEVENT', `DESCRIPTION:${written}\r\nX-FADENSTACK-AI-GENERATED:FALSE\r\n${RECORD}:rec-earlier\r\n`)
		const rewritten = patchIcs(earlier, 'VEVENT', { DESCRIPTION: 'Cancelled: the review moves to February, details follow by mail.' })
		expect(rewritten.match(/X-FADENSTACK-AI-GENERATED/g)).toHaveLength(1)
		expect(rewritten).toContain(MARK)
		expect(rewritten).not.toContain(RECORD)
		const note = patchVcard(marked('VCARD', ''), { NOTE: 'Met at the fair; wants a demo of the planning features in January.' })
		expect(note).toContain(MARK)
		expect(patchVcard(marked('VCARD', `NOTE:${written}\r\n`), { NOTE: written }, { editKind: 'corrected' })).not.toContain('X-FADENSTACK-AI')
	})

	it('the tool texts no longer call a new event private', () => {
		const tools = calendarTools({ listCalendars: vi.fn(), readCalendar: vi.fn(), commitCalendarMutation: vi.fn() })
		expect(tools.find((tool) => tool.name === 'nc_calendar_create')!.description).toBe('Create one non-recurring event without attendees in a calendar. Requires explicit individual approval.')
		expect(tools.map((tool) => tool.description).join(' ')).not.toMatch(/\bprivate\b/)
	})
})
