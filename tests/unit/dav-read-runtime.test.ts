import { describe, expect, it, vi } from 'vitest'
import { ProviderReadRuntime, nativeCalendarReadTools, nativeContactsTools, nativeTasksTools } from '../../src/providers/readRuntime.ts'
import type { CalendarCollection, CalendarEvent, ContactSummary, NativeProvidersApi } from '../../src/providers/client.ts'
import type { ProviderCapability } from '../../src/providers/registry.ts'
import type { PublishedTool, ScopePolicy } from '../../src/platform/scope.ts'
import { TurnBudget } from '../../src/platform/limits.ts'

const tools = ['nc_calendar_list', 'nc_calendar_read', 'nc_tasks_read', 'nc_contacts_list', 'nc_contacts_find', 'nc_contacts_read']
const published: PublishedTool[] = tools.map((name) => ({ name, risk: 'read' }))
const policy: ScopePolicy = {
	version: 'policy-1', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [], tools,
	sourceClasses: ['standard'], downstreamPolicy: 'unverified', destinationAudiences: [], movements: [], developmentLoopback: true,
}
const capability = (provider: 'calendar' | 'tasks' | 'contacts'): ProviderCapability => ({
	provider, apiVersion: provider === 'contacts' ? 'carddav-v1' : 'caldav-v1', policyVersion: 'native-policy-1', enabled: true,
	tools: tools.filter((name) => name.startsWith(`nc_${provider}_`)), conflict: 'read-only', history: 'not-applicable', refresh: 'manual', canRead: true, canWrite: false,
})
const collection: CalendarCollection = {
	provider: 'calendar', resourceId: 'nextcloud:calendar:dGVhbQ', collectionId: 'team', revision: 'calendar-r1',
	sourceClass: 'standard', audience: 'unknown', policyVersion: 'native-policy-1', title: 'Team Calendar',
}
const event: CalendarEvent = {
	...collection, resourceId: 'nextcloud:calendar:dGVhbQBldmVudC5pY3M', filename: 'event.ics', revision: '"event-r1"', contentProfile: 'icalendar-xml-normalized',
	content: 'BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:e\r\nDTSTART:20270301T090000Z\r\nSUMMARY:Later review\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n',
}
const task: CalendarEvent = {
	...collection, provider: 'tasks', resourceId: 'nextcloud:tasks:dGVhbQB0YXNrLmljcw', filename: 'task.ics', revision: '"task-r1"', contentProfile: 'icalendar-xml-normalized',
	content: 'BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTODO\r\nUID:t\r\nSUMMARY:Send slides\r\nSTATUS:COMPLETED\r\nEND:VTODO\r\nEND:VCALENDAR\r\n',
}
const contact: ContactSummary = {
	...collection, provider: 'contacts', resourceId: 'nextcloud:contacts:dGVhbQBjLnZjZg', filename: 'c.vcf', revision: '"c-r1"',
	content: 'BEGIN:VCARD\r\nVERSION:3.0\r\nUID:c\r\nFN:Alex Example\r\nEND:VCARD\r\n',
}
const signal = () => new AbortController().signal
const range = { start: '2027-02-01T00:00:00Z', end: '2027-04-01T00:00:00Z' }

function api(): NativeProvidersApi {
	return {
		capabilities: vi.fn(async () => [capability('calendar'), capability('tasks'), capability('contacts')]),
		calendarCollections: vi.fn(async () => [collection]),
		calendarEvents: vi.fn(async () => ({ events: [event], complete: false, withheld: 2, note: 'More events match than the 50 shown. 2 entries are marked private or confidential and are not shown.', range })),
		calendarEvent: vi.fn(async () => ({ ...event, etag: event.revision })),
		calendarPropose: vi.fn(), calendarApprove: vi.fn(), calendarCommit: vi.fn(),
		tasksLists: vi.fn(async () => []),
		tasksRead: vi.fn(async () => ({ tasks: [task], complete: true, withheld: 1, note: '1 entry is marked private or confidential and is not shown.', includeCompleted: true })),
		taskItem: vi.fn(async () => ({ ...task, etag: task.revision })),
		contactsBooks: vi.fn(async () => []),
		contactsRead: vi.fn(async () => ({ contacts: [contact], complete: false, withheld: 0, note: 'More contacts are in this address book than the 50 shown.' })),
		contactsSearch: vi.fn(async () => ({ contacts: [contact], complete: true, withheld: 3, note: '3 entries are marked private or confidential and are not shown.' })),
	}
}
async function ready(native = api()) {
	const runtime = new ProviderReadRuntime(native)
	await runtime.prepare('session-1', published, policy, new TurnBudget(), () => {}, signal())
	await runtime.collections(signal())
	return { runtime, native }
}

describe('Calendar, Tasks and Contacts reads of real data', () => {
	it('a calendar read sends the window, and the answer names it, the cap and the withheld entries', async () => {
		const { runtime, native } = await ready()
		const answer = await runtime.events(collection.resourceId, signal(), range) as Record<string, unknown>
		expect(native.calendarEvents).toHaveBeenCalledWith('team', expect.any(AbortSignal), range)
		expect(answer).toMatchObject({ complete: false, withheld: 2, limit: 50, range, note: expect.stringContaining('private or confidential') })
		expect((answer.events as unknown[]).length).toBe(1)
	})

	it.each([
		[{ start: '2027-02-01' }, 'UTC time'],
		[{ start: '2027-02-30T00:00:00Z' }, 'UTC time'],
		[{ end: '2027-02-01T00:00:00+01:00' }, 'UTC time'],
		[{ start: '2027-04-01T00:00:00Z', end: '2027-02-01T00:00:00Z' }, 'after its start'],
		[{ start: '2026-01-01T00:00:00Z', end: '2027-02-05T00:00:01Z' }, 'at most 400 days'],
	])('refuses the window %o before any native read', async (window, message) => {
		const { runtime, native } = await ready()
		await expect(runtime.events(collection.resourceId, signal(), window)).rejects.toThrow(message)
		expect(native.calendarEvents).not.toHaveBeenCalled()
	})

	it('the tool takes start and end and forwards only them', async () => {
		const { runtime, native } = await ready()
		const [, read] = nativeCalendarReadTools(runtime)
		expect(Object.keys((read!.parameters as { properties: object }).properties)).toEqual(['resource_id', 'start', 'end'])
		await read!.invoke({ resource_id: collection.resourceId, start: range.start }, { callId: 'r', signal: signal() } as never)
		expect(native.calendarEvents).toHaveBeenCalledWith('team', expect.any(AbortSignal), { start: range.start })
		await expect(read!.invoke({ resource_id: collection.resourceId, limit: 500 }, { callId: 'x', signal: signal() } as never)).rejects.toThrow()
	})

	it('an event read outside the default window is authorized again on its own before the next model request', async () => {
		const { runtime, native } = await ready()
		await runtime.events(collection.resourceId, signal(), range)
		await runtime.assertProcessing(signal())
		expect(native.calendarEvent).toHaveBeenCalledWith('team', 'event.ics', expect.any(AbortSignal))
		vi.mocked(native.calendarEvent).mockRejectedValue(new Error('This entry is marked private or confidential.'))
		await expect(runtime.assertProcessing(signal())).rejects.toThrow('no longer available')
	})

	it('tasks: include_completed is forwarded, the answer carries the list facts, a completed task stays authorized', async () => {
		const { runtime, native } = await ready()
		const [read] = nativeTasksTools(runtime, { readTasks: vi.fn(), commitTasksMutation: vi.fn() })
		expect(Object.keys((read!.parameters as { properties: object }).properties)).toEqual(['calendarId', 'include_completed'])
		const answer = await read!.invoke({ calendarId: 'team', include_completed: true }, { callId: 't', signal: signal() } as never) as Record<string, unknown>
		expect(native.tasksRead).toHaveBeenCalledWith('team', true, expect.any(AbortSignal))
		expect(answer).toMatchObject({ calendarId: 'team', complete: true, withheld: 1, includeCompleted: true, limit: 50, note: expect.any(String) })
		expect(answer.tasks).toEqual([expect.objectContaining({ filename: 'task.ics', etag: '"task-r1"', properties: expect.objectContaining({ STATUS: 'COMPLETED' }) })])
		await runtime.assertProcessing(signal())
		expect(native.taskItem).toHaveBeenCalledWith('team', 'task.ics', expect.any(AbortSignal))
		await expect(runtime.tasks('team', 'yes', signal())).rejects.toThrow('true or false')
		await runtime.tasks('team', undefined, signal())
		expect(native.tasksRead).toHaveBeenLastCalledWith('team', false, expect.any(AbortSignal))
	})

	it('contacts: a book read and a search say when more matched and how many were withheld', async () => {
		const { runtime, native } = await ready()
		const [, find, read] = nativeContactsTools(runtime, { listContacts: vi.fn(), findContacts: vi.fn(), readContact: vi.fn(), commitContactsMutation: vi.fn() })
		expect(await read!.invoke({ bookId: 'team' }, { callId: 'c', signal: signal() } as never)).toEqual({
			bookId: 'team', contacts: [contact], complete: false, withheld: 0, limit: 50, note: 'More contacts are in this address book than the 50 shown.',
		})
		expect(await find!.invoke({ query: 'Alex' }, { callId: 'f', signal: signal() } as never)).toEqual({
			contacts: [contact], complete: true, withheld: 3, limit: 20, note: '3 entries are marked private or confidential and are not shown.',
		})
		expect(native.contactsSearch).toHaveBeenCalledWith('Alex', expect.any(AbortSignal))
		vi.mocked(native.contactsSearch!).mockResolvedValue({ contacts: Array.from({ length: 21 }, () => contact), complete: false, withheld: 0 })
		await expect(runtime.findContacts('Alex', signal())).rejects.toThrow('Invalid native Contacts result')
	})
})
