import { describe, expect, it } from 'vitest'
import { buildContactVcard, buildEventIcs, dictatedEditKind, patchIcs } from '../../src/integrations/nextcloud/caldav.ts'

// Text the person dictated, which the agent only placed, is recorded but not marked (the owner's marking rules).
const person = 'Create an event tomorrow 10:00 to 11:00 called Review, description: Bring the printed slides and the budget.'
const event = (description: string, personText = person) => buildEventIcs({
	uid: 'dictated-1', summary: 'Review', description, startUtc: '2026-12-03T10:00:00Z', endUtc: '2026-12-03T11:00:00Z',
	editKind: dictatedEditKind(description, personText),
})

describe('dictated free text', () => {
	it('is extracted when it stands in the person\'s own message (case, spacing and a closing full stop aside)', () => {
		expect(dictatedEditKind('bring the printed  slides and the budget', person)).toBe('extracted')
		expect(dictatedEditKind('Bring the printed slides and the budget.', person)).toBe('extracted')
	})

	it('is left to the builder\'s rule when the agent wrote it, or when there is no text', () => {
		expect(dictatedEditKind('Please bring printed copies of the slides and the 2027 budget.', person)).toBeUndefined()
		expect(dictatedEditKind('', person)).toBeUndefined()
		expect(dictatedEditKind('Bring the slides', undefined)).toBeUndefined()
		expect(dictatedEditKind(null, person)).toBeUndefined()
	})

	it('leaves a dictated description unmarked and marks one the agent wrote', () => {
		expect(event('Bring the printed slides and the budget.')).not.toContain('X-FADENSTACK-AI-GENERATED')
		expect(event('Please bring printed copies of the slides and the 2027 budget.')).toContain('X-FADENSTACK-AI-GENERATED:TRUE')
	})

	it('applies to a contact note and to an edit as well', () => {
		const note = 'Met at the fair, wants a demo'
		expect(buildContactVcard({ uid: 'c-1', fn: 'Sam Example', note, editKind: dictatedEditKind(note, `Add Sam Example with the note: ${note}`) }))
			.not.toContain('X-FADENSTACK-AI-GENERATED')
		const before = event('Bring the printed slides and the budget.')
		const dictated = 'Room 4 instead of room 2'
		expect(patchIcs(before, 'VEVENT', { DESCRIPTION: dictated }, { editKind: dictatedEditKind(dictated, `Change the description to: ${dictated}`) }))
			.not.toContain('X-FADENSTACK-AI-GENERATED')
		expect(patchIcs(before, 'VEVENT', { DESCRIPTION: 'The meeting moves to room 4; please arrive five minutes early to set up.' }))
			.toContain('X-FADENSTACK-AI-GENERATED:TRUE')
	})
})
