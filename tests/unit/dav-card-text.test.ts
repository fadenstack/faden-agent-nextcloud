import { describe, expect, it } from 'vitest'
import { createApp } from 'vue'
import DavApprovalFields from '../../src/components/DavApprovalFields.vue'
import { buildEventIcs, buildTaskIcs } from '../../src/integrations/nextcloud/caldav.ts'

// Release run of 2 Dec: the card showed an event's description as its content line ("status\, any issues\,"), and the
// entry's DTSTAMP was a floating local time.
describe('Calendar, Tasks and Contacts: what the card shows and what the entry says', () => {
	it('shows text values as the person reads them, not as their escaped content line', () => {
		const root = document.createElement('div')
		document.body.append(root)
		const app = createApp(DavApprovalFields, {
			before: null,
			after: { SUMMARY: 'Supplier call\\, Q1', DESCRIPTION: 'Bring status\\, issues\\; and C:\\\\tmp\\nthen the agenda' },
			deleted: false,
		})
		try {
			app.mount(root)
			const rows = Object.fromEntries([...root.querySelectorAll('.fadenstack-native-fields__row')].map(row => [row.querySelector('dt')?.textContent, row.querySelector('dd')?.textContent]))
			expect(rows.Title).toBe('Supplier call, Q1')
			expect(rows.Description).toBe('Bring status, issues; and C:\\tmp\nthen the agenda')
		} finally { app.unmount(); root.remove() }
	})

	it('writes DTSTAMP as a UTC time, as RFC 5545 requires', () => {
		const event = buildEventIcs({ uid: 'u-1', summary: 'Supplier call', startUtc: '2026-12-04T10:00:00Z', endUtc: '2026-12-04T10:30:00Z' })
		const task = buildTaskIcs({ uid: 'u-2', summary: 'Send samples', dueDate: '2026-12-04' })
		for (const raw of [event, task]) {
			expect(raw).toMatch(/\r\nDTSTAMP:\d{8}T\d{6}Z\r\n/)
		}
	})
})
