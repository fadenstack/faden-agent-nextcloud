import { describe, expect, it } from 'vitest'
import { buildContactVcard, buildEventIcs, buildTaskIcs, PRODUCT_ID } from '../../src/integrations/nextcloud/caldav.ts'

// What the app writes into a person's calendar, task list and address book names our product only (owner, 2 Dec 2026:
// Nextcloud's trademark guidelines keep their mark out of a product's name).
describe('the product identifier in new entries', () => {
	it('is Fadenstack Agent in every event, task and contact the app creates', () => {
		expect(PRODUCT_ID).toBe('-//Fadenstack//Fadenstack Agent//EN')
		const event = buildEventIcs({ uid: 'u-1', summary: 'Supplier call', startUtc: '2026-12-04T10:00:00Z', endUtc: '2026-12-04T10:30:00Z' })
		const task = buildTaskIcs({ uid: 'u-2', summary: 'Send samples', dueDate: '2026-12-04' })
		const contact = buildContactVcard({ uid: 'u-3', fn: 'Sam Example' })
		for (const raw of [event, task, contact]) {
			expect(raw).toMatch(/^PRODID:-\/\/Fadenstack\/\/Fadenstack Agent\/\/EN\r?$/m)
			expect(raw).not.toContain('Nextcloud Agent')
		}
	})
})
