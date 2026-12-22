import axios from '@nextcloud/axios'
import { getRequestToken } from '@nextcloud/auth'
import { t } from '@nextcloud/l10n'
import { generateRemoteUrl, generateUrl } from '@nextcloud/router'
import type { AppCapabilities, CalendarApi, ContactsApi, DavAddressBook, DavCalendar, DavCalendarObject, DavCollection, DavContact, DavCreatePlan, DavFolderCreatePlan, DeckApi, DeckBoardSnapshot, FileApi, FileContext, FileCopyMoveResult, FileMetadata, FolderCreateOutcome, FolderCreateProposal, FolderCreateResult, FolderListing, HistoryApi, Identity, Listing, NativeContentResults, Proposal, ReadResult, SearchCapabilities, SearchPlan, SearchTransport, SendForMe, SendForMeApi, ShareEntry, ShareListing, TablesApi, TableSnapshot, TasksApi, WriteArguments, WriteMark, WriteResult } from './types.ts'
import type { NativeResource, ResourcePurpose } from '../../platform/scope.ts'
import { davFilePath, davSegment, positiveInteger, strongEtagHeader } from './adapterGuards.ts'
import { contentProperty, parseDavDocument, parseDavProperties } from './caldav.ts'
import { folderDavPlan } from './folderCreate.ts'
import { nativeProvidersApi } from '../../providers/client.ts'
import { fileOperationsApi } from './fileOperations.ts'

const MAX_DAV_RESPONSE_BYTES = 512 * 1024

function assertDavResponseText(value: unknown): asserts value is string {
	if (typeof value !== 'string') {
		throw new Error('Invalid DAV response text.')
	}
	if (new TextEncoder().encode(value).byteLength > MAX_DAV_RESPONSE_BYTES) {
		throw new Error('DAV response exceeds maximum allowed size; narrow the request.')
	}
}

function davRevision(value: unknown): string {
	try {
		if (typeof value !== 'string') {
			throw new Error()
		}
		return strongEtagHeader(value).slice(1, -1)
	} catch {
		throw new Error('Missing or invalid ETag revision metadata; one strong revision is required.')
	}
}

function davCollection<T>(items: T[], complete: boolean): DavCollection<T> {
	Object.defineProperty(items, 'complete', { value: complete })
	return items
}

function parseDavMultistatus(raw: string): Document {
	assertDavResponseText(raw)
	if (/<!DOCTYPE/i.test(raw)) {
		throw new Error('Invalid DAV XML document type.')
	}
	const doc = parseXmlDoc(raw)
	if (!doc || doc.documentElement.namespaceURI !== 'DAV:' || doc.documentElement.localName !== 'multistatus') {
		throw new Error('Invalid or malformed DAV XML response.')
	}
	return doc
}

function activeRoute(): Location | undefined {
	if (typeof location === 'undefined') {
		return undefined
	}
	const frame = typeof document === 'undefined' ? null : document.querySelector<HTMLIFrameElement>('#fadenstack-native-frame')
	if (!frame) {
		return location
	}
	try {
		return frame.contentDocument?.location
	} catch {
		return undefined
	}
}

function resolveRouteTableId(): number | undefined {
	const route = activeRoute()
	if (!route) {
		return undefined
	}
	const match = /(?:^#|^)\/table\/([1-9]\d*)(?:[/?]|$)/.exec(route.hash) ?? /\/apps\/tables\/table\/([1-9]\d*)(?:\/|$)/.exec(route.pathname)
	return match ? Number(match[1]) : undefined
}

function resolveRouteBoardId(): number | undefined {
	const route = activeRoute()
	if (!route) {
		return undefined
	}
	const match = /^#\/board\/([1-9]\d*)(?:[/?]|$)/.exec(route.hash) ?? /\/apps\/deck\/board\/([1-9]\d*)(?:\/|$)/.exec(route.pathname)
	return match ? Number(match[1]) : undefined
}

const HISTORY_CONFLICTS: Record<string, string> = {
	inspection_inconclusive: 'The file content does not establish whether this attempt completed. Its outcome remains unresolved. Review the file and action history before making further changes.',
	revalidation_content_changed: 'The file content does not match its recorded state. Its revision was not verified. Review the file and action history before making further changes.',
	revalidation_not_needed: 'The recorded file revision is already current. Review the available Undo or Redo action.',
}

/**
 * The person's Nextcloud session or the agent's configuration changed since the panel started. The panel's setup and the
 * page's content security policy come from the page load, so only a reload picks up the new ones; starting the panel
 * again from the old setup fails the same way.
 */
export class SettingsChanged extends Error {}

export class NextcloudFiles implements FileApi {
	constructor(readonly initial: Identity, private readonly nativeFetch: typeof fetch = globalThis.fetch.bind(globalThis)) {}
	#cloudIdentity: ((signal?: AbortSignal) => Promise<string>) | undefined
	setCloudIdentity(provider?: (signal?: AbortSignal) => Promise<string>): void { this.#cloudIdentity = provider }
	readonly nativeProviders = nativeProvidersApi((path, body, signal) => this.post(path, body, signal), (path, body, signal) => this.authenticatedPost(path, body, signal))
	readonly fileOperations = fileOperationsApi((path, body, signal) => this.post(path, body, signal), async (id) => {
		if (!/^(?:[a-f0-9]{48}|request-[a-f0-9-]{36})$/.test(id)) {
			throw new Error('Invalid Files cancellation identifier.')
		}
		await axios.post(generateUrl(`/apps/fadenstack_agent/files/operations/${id}/cancel`), {}, {
			headers: { 'X-Fadenstack-Session': this.initial.binding },
			timeout: 5000,
			signal: AbortSignal.timeout(5000),
		})
	})

	/** "Send for me (preview)": the person's own setting, through Nextcloud's CSRF-protected request (no session header needed). */
	readonly sendForMe: SendForMeApi = {
		get: async (signal) => {
			try {
				return sendForMeState((await axios.get<unknown>(generateUrl('/apps/fadenstack_agent/settings/send-for-me'), { signal, timeout: 10000 })).data)
			} catch (error) { throw nextcloudError(error) }
		},
		set: async (on, signal) => {
			try {
				return sendForMeState((await axios.put<unknown>(generateUrl('/apps/fadenstack_agent/settings/send-for-me'), { on }, { signal, timeout: 10000 })).data)
			} catch (error) { throw nextcloudError(error) }
		},
	}

	readonly history: HistoryApi = {
		availability: (signal) => this.authenticatedPost('/history/availability', {}, signal),
		list: (signal) => this.authenticatedPost('/history/list', {}, signal),
		prepare: (actionId, direction, signal) => this.authenticatedPost('/history/prepare', { actionId, direction }, signal),
		approve: async (preview, signal) => { await this.authenticatedPost(this.historyPath(preview.id, preview.digest, 'approve'), { digest: preview.digest }, signal) },
		execute: (preview, signal) => this.authenticatedPost(this.historyPath(preview.id, preview.digest, 'execute'), { digest: preview.digest }, signal),
		cancel: async (preview, signal) => { await this.authenticatedPost(this.historyPath(preview.id, preview.digest, 'cancel'), { digest: preview.digest }, signal) },
	}

	readonly tables: TablesApi = {
		readTable: async (tableId, signal): Promise<TableSnapshot> => {
			await this.assertIdentity(signal)
			const id = positiveInteger(tableId ?? resolveRouteTableId(), 'tableId')
			if (!id) {
				throw new Error('Choose an explicit table or open its native route.')
			}
			const result = await this.nativeProviders.structuredRead!('tables', id, signal ?? new AbortController().signal)
			if (result.resource.provider !== 'tables' || result.resource.collectionId !== String(id) || !('table' in result.snapshot) || result.snapshot.table.id !== id) {
				throw new Error('Invalid native table result.')
			}
			return { ...result.snapshot, nativeResource: result.resource }
		},
		addColumn: async () => { throw new Error('Use an individually approved native Tables proposal.') },
		addRow: async () => { throw new Error('Use an individually approved native Tables proposal.') },
		updateRow: async () => { throw new Error('Use an individually approved native Tables proposal.') },
		deleteRow: async () => { throw new Error('Use an individually approved native Tables proposal.') },
	}

	readonly deck: DeckApi = {
		readBoard: async (boardId, signal): Promise<DeckBoardSnapshot> => {
			await this.assertIdentity(signal)
			const id = positiveInteger(boardId ?? resolveRouteBoardId(), 'boardId')
			if (!id) {
				throw new Error('Choose an explicit board or open its native route.')
			}
			const result = await this.nativeProviders.structuredRead!('deck', id, signal ?? new AbortController().signal)
			if (result.resource.provider !== 'deck' || result.resource.collectionId !== String(id) || !('board' in result.snapshot) || result.snapshot.board.id !== id) {
				throw new Error('Invalid native Deck result.')
			}
			return { ...result.snapshot, nativeResource: result.resource }
		},
		patchCard: async () => { throw new Error('Use an individually approved native Deck proposal.') },
		createCard: async () => { throw new Error('Use an individually approved native Deck proposal.') },
		moveCard: async () => { throw new Error('Use an individually approved native Deck proposal.') },
		assignCard: async () => { throw new Error('Use an individually approved native Deck proposal.') },
		labelCard: async () => { throw new Error('Use an individually approved native Deck proposal.') },
	}

	private davBase(): string {
		return generateRemoteUrl('dav').replace(/\/?$/, '/')
	}

	private calendarHomeUrl(): URL {
		const baseHref = typeof location !== 'undefined' ? location.href : 'https://localhost/'
		return new URL(`${this.davBase()}calendars/${encodeURIComponent(this.initial.userId)}/`, baseHref)
	}

	private calendarCollectionUrl(calendarId: string): URL {
		const baseHref = typeof location !== 'undefined' ? location.href : 'https://localhost/'
		return new URL(`${this.davBase()}calendars/${encodeURIComponent(this.initial.userId)}/${davSegment(calendarId)}/`, baseHref)
	}

	private addressBookHomeUrl(): URL {
		const baseHref = typeof location !== 'undefined' ? location.href : 'https://localhost/'
		return new URL(`${this.davBase()}addressbooks/users/${encodeURIComponent(this.initial.userId)}/`, baseHref)
	}

	private addressBookCollectionUrl(bookId: string): URL {
		const baseHref = typeof location !== 'undefined' ? location.href : 'https://localhost/'
		return new URL(`${this.davBase()}addressbooks/users/${encodeURIComponent(this.initial.userId)}/${davSegment(bookId)}/`, baseHref)
	}

	readonly calendar: CalendarApi = {
		listCalendars: async (signal?: AbortSignal): Promise<DavCalendar[]> => {
			await this.assertIdentity(signal)
			const base = `${this.davBase()}calendars/${encodeURIComponent(this.initial.userId)}/`
			const body = '<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:a="http://apple.com/ns/ical/"><d:prop><d:displayname/><d:resourcetype/><d:current-user-privilege-set/><c:supported-calendar-component-set/><a:calendar-color/></d:prop></d:propfind>'
			const res = await axios.request<string>({
				url: base,
				method: 'PROPFIND',
				data: body,
				headers: { Depth: '1', 'Content-Type': 'application/xml; charset=utf-8' },
				responseType: 'text',
				signal,
				timeout: 15000,
			})
			assertDavResponseText(res.data)
			return parseCalendarsXml(res.data, this.calendarHomeUrl())
		},
		readEvents: async (calendarId: string, signal?: AbortSignal): Promise<DavCalendarObject[]> => {
			await this.assertIdentity(signal)
			const url = `${this.davBase()}calendars/${encodeURIComponent(this.initial.userId)}/${davSegment(calendarId)}/`
			const body = '<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><d:getetag/><c:calendar-data/></d:prop><c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT"/></c:comp-filter></c:filter></c:calendar-query>'
			const res = await axios.request<string>({
				url,
				method: 'REPORT',
				data: body,
				headers: { Depth: '1', 'Content-Type': 'application/xml; charset=utf-8' },
				responseType: 'text',
				signal,
				timeout: 15000,
			})
			assertDavResponseText(res.data)
			return parseCalendarObjectsXml(res.data, 'VEVENT', this.calendarCollectionUrl(calendarId))
		},
		getEvent: async (calendarId: string, filename: string, signal?: AbortSignal) => {
			await this.assertIdentity(signal)
			const url = `${this.davBase()}calendars/${encodeURIComponent(this.initial.userId)}/${davSegment(calendarId)}/${davSegment(filename)}`
			const res = await axios.get<string>(url, {
				headers: { Accept: 'text/calendar' },
				responseType: 'text',
				signal,
				timeout: 15000,
			})
			assertDavResponseText(res.data)
			const etag = davRevision(res.headers.etag)
			const raw = res.data
			const parsed = parseDavProperties(raw, 'VEVENT')
			if (!parsed.instances) {
				throw new Error('Malformed native component content.')
			}
			const values = parsed.values
			return { etag, raw, values }
		},
		createEvent: async (calendarId: string, filename: string, icsData: string, signal?: AbortSignal) => {
			await this.assertIdentity(signal)
			const url = `${this.davBase()}calendars/${encodeURIComponent(this.initial.userId)}/${davSegment(calendarId)}/${davSegment(filename)}`
			const res = await axios.put<string>(url, icsData, {
				headers: { 'Content-Type': 'text/calendar; charset=utf-8', 'If-None-Match': '*' },
				signal,
				timeout: 15000,
			})
			const etag = (res.headers.etag ?? '').replace(/^"|"$/g, '')
			return { etag, href: url }
		},
		updateEvent: async (calendarId: string, filename: string, icsData: string, expectedEtag: string, signal?: AbortSignal) => {
			await this.assertIdentity(signal)
			const url = `${this.davBase()}calendars/${encodeURIComponent(this.initial.userId)}/${davSegment(calendarId)}/${davSegment(filename)}`
			const etagHeader = strongEtagHeader(expectedEtag)
			const res = await axios.put<string>(url, icsData, {
				headers: { 'Content-Type': 'text/calendar; charset=utf-8', 'If-Match': etagHeader },
				signal,
				timeout: 15000,
			})
			const etag = (res.headers.etag ?? expectedEtag).replace(/^"|"$/g, '')
			return { etag, href: url }
		},
		deleteEvent: async (calendarId: string, filename: string, expectedEtag: string, signal?: AbortSignal) => {
			await this.assertIdentity(signal)
			const url = `${this.davBase()}calendars/${encodeURIComponent(this.initial.userId)}/${davSegment(calendarId)}/${davSegment(filename)}`
			const etagHeader = strongEtagHeader(expectedEtag)
			await axios.delete(url, {
				headers: { 'If-Match': etagHeader },
				signal,
				timeout: 15000,
			})
		},
	}

	readonly tasks: TasksApi = {
		listTaskLists: async (signal?: AbortSignal): Promise<DavCalendar[]> => {
			const cals = await this.calendar.listCalendars(signal)
			return davCollection(cals.filter((c) => c.components.includes('VTODO')), cals.complete === true)
		},
		readTasks: async (calendarId: string, signal?: AbortSignal): Promise<DavCalendarObject[]> => {
			await this.assertIdentity(signal)
			const url = `${this.davBase()}calendars/${encodeURIComponent(this.initial.userId)}/${davSegment(calendarId)}/`
			const body = '<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><d:getetag/><c:calendar-data/></d:prop><c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VTODO"/></c:comp-filter></c:filter></c:calendar-query>'
			const res = await axios.request<string>({
				url,
				method: 'REPORT',
				data: body,
				headers: { Depth: '1', 'Content-Type': 'application/xml; charset=utf-8' },
				responseType: 'text',
				signal,
				timeout: 15000,
			})
			assertDavResponseText(res.data)
			return parseCalendarObjectsXml(res.data, 'VTODO', this.calendarCollectionUrl(calendarId))
		},
		getTask: async (calendarId: string, filename: string, signal?: AbortSignal) => {
			await this.assertIdentity(signal)
			const url = `${this.davBase()}calendars/${encodeURIComponent(this.initial.userId)}/${davSegment(calendarId)}/${davSegment(filename)}`
			const res = await axios.get<string>(url, {
				headers: { Accept: 'text/calendar' },
				responseType: 'text',
				signal,
				timeout: 15000,
			})
			assertDavResponseText(res.data)
			const etag = davRevision(res.headers.etag)
			const raw = res.data
			const parsed = parseDavProperties(raw, 'VTODO')
			if (!parsed.instances) {
				throw new Error('Malformed native component content.')
			}
			const values = parsed.values
			return { etag, raw, values }
		},
		createTask: async (calendarId: string, filename: string, icsData: string, signal?: AbortSignal) => {
			await this.assertIdentity(signal)
			const url = `${this.davBase()}calendars/${encodeURIComponent(this.initial.userId)}/${davSegment(calendarId)}/${davSegment(filename)}`
			const res = await axios.put<string>(url, icsData, {
				headers: { 'Content-Type': 'text/calendar; charset=utf-8', 'If-None-Match': '*' },
				signal,
				timeout: 15000,
			})
			const etag = (res.headers.etag ?? '').replace(/^"|"$/g, '')
			return { etag, href: url }
		},
		updateTask: async (calendarId: string, filename: string, icsData: string, expectedEtag: string, signal?: AbortSignal) => {
			await this.assertIdentity(signal)
			const url = `${this.davBase()}calendars/${encodeURIComponent(this.initial.userId)}/${davSegment(calendarId)}/${davSegment(filename)}`
			const etagHeader = strongEtagHeader(expectedEtag)
			const res = await axios.put<string>(url, icsData, {
				headers: { 'Content-Type': 'text/calendar; charset=utf-8', 'If-Match': etagHeader },
				signal,
				timeout: 15000,
			})
			const etag = (res.headers.etag ?? expectedEtag).replace(/^"|"$/g, '')
			return { etag, href: url }
		},
		deleteTask: async (calendarId: string, filename: string, expectedEtag: string, signal?: AbortSignal) => {
			await this.assertIdentity(signal)
			const url = `${this.davBase()}calendars/${encodeURIComponent(this.initial.userId)}/${davSegment(calendarId)}/${davSegment(filename)}`
			const etagHeader = strongEtagHeader(expectedEtag)
			await axios.delete(url, {
				headers: { 'If-Match': etagHeader },
				signal,
				timeout: 15000,
			})
		},
	}

	readonly contacts: ContactsApi = {
		listAddressBooks: async (signal?: AbortSignal): Promise<DavAddressBook[]> => {
			await this.assertIdentity(signal)
			const base = `${this.davBase()}addressbooks/users/${encodeURIComponent(this.initial.userId)}/`
			const body = '<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav"><d:prop><d:displayname/><d:resourcetype/><d:current-user-privilege-set/></d:prop></d:propfind>'
			const res = await axios.request<string>({
				url: base,
				method: 'PROPFIND',
				data: body,
				headers: { Depth: '1', 'Content-Type': 'application/xml; charset=utf-8' },
				responseType: 'text',
				signal,
				timeout: 15000,
			})
			assertDavResponseText(res.data)
			return parseAddressBooksXml(res.data, this.addressBookHomeUrl())
		},
		findContacts: async (query: string, signal?: AbortSignal): Promise<{ contacts: DavContact[], complete: boolean }> => {
			await this.assertIdentity(signal)
			const books = await this.contacts.listAddressBooks(signal)
			const found: DavContact[] = []
			let complete = books.complete === true
			for (const book of books.slice(0, 10)) {
				const body = `<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav"><d:prop><d:getetag/><c:address-data/></d:prop><c:filter><c:prop-filter name="FN"><c:text-match collation="i;unicode-casemap" match-type="contains">${escapeXml(query)}</c:text-match></c:prop-filter></c:filter></c:addressbook-query>`
				const bookTargetUrl = this.addressBookHref(book.href)
				const res = await axios.request<string>({
					url: bookTargetUrl,
					method: 'REPORT',
					data: body,
					headers: { Depth: '1', 'Content-Type': 'application/xml; charset=utf-8' },
					responseType: 'text',
					signal,
					timeout: 15000,
				})
				assertDavResponseText(res.data)
				const expectedBookUrl = new URL(bookTargetUrl, typeof location !== 'undefined' ? location.href : 'https://localhost/')
				const contacts = parseContactsXml(res.data, book.title, expectedBookUrl)
				complete &&= contacts.complete === true
				for (const c of contacts) {
					found.push(c)
					if (found.length >= 20) {
						return { contacts: found.slice(0, 20), complete: false }
					}
				}
			}
			return { contacts: found, complete }
		},
		readContact: async (bookId: string, filename?: string, signal?: AbortSignal) => {
			await this.assertIdentity(signal)
			if (filename) {
				const url = `${this.davBase()}addressbooks/users/${encodeURIComponent(this.initial.userId)}/${davSegment(bookId)}/${davSegment(filename)}`
				const res = await axios.get<string>(url, {
					headers: { Accept: 'text/vcard' },
					responseType: 'text',
					signal,
					timeout: 15000,
				})
				assertDavResponseText(res.data)
				const etag = davRevision(res.headers.etag)
				const raw = res.data
				const parsed = parseDavProperties(raw, 'VCARD')
				if (!parsed.instances) {
					throw new Error('Malformed native component content.')
				}
				const values = parsed.values
				return { etag, raw, values }
			}
			const url = `${this.davBase()}addressbooks/users/${encodeURIComponent(this.initial.userId)}/${davSegment(bookId)}/`
			const body = '<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav"><d:prop><d:getetag/><c:address-data/></d:prop></c:addressbook-query>'
			const res = await axios.request<string>({
				url,
				method: 'REPORT',
				data: body,
				headers: { Depth: '1', 'Content-Type': 'application/xml; charset=utf-8' },
				responseType: 'text',
				signal,
				timeout: 15000,
			})
			assertDavResponseText(res.data)
			const contacts = parseContactsXml(res.data, bookId, this.addressBookCollectionUrl(bookId))
			return { etag: '', raw: '', values: {}, contacts: contacts.slice(0, 50), complete: contacts.complete === true }
		},
		createContact: async (bookId: string, filename: string, vcardData: string, signal?: AbortSignal) => {
			await this.assertIdentity(signal)
			const url = `${this.davBase()}addressbooks/users/${encodeURIComponent(this.initial.userId)}/${davSegment(bookId)}/${davSegment(filename)}`
			const res = await axios.put<string>(url, vcardData, {
				headers: { 'Content-Type': 'text/vcard; charset=utf-8', 'If-None-Match': '*' },
				signal,
				timeout: 15000,
			})
			const etag = (res.headers.etag ?? '').replace(/^"|"$/g, '')
			return { etag, href: url }
		},
		updateContact: async (bookId: string, filename: string, vcardData: string, expectedEtag: string, signal?: AbortSignal) => {
			await this.assertIdentity(signal)
			const url = `${this.davBase()}addressbooks/users/${encodeURIComponent(this.initial.userId)}/${davSegment(bookId)}/${davSegment(filename)}`
			const etagHeader = strongEtagHeader(expectedEtag)
			const res = await axios.put<string>(url, vcardData, {
				headers: { 'Content-Type': 'text/vcard; charset=utf-8', 'If-Match': etagHeader },
				signal,
				timeout: 15000,
			})
			const etag = (res.headers.etag ?? expectedEtag).replace(/^"|"$/g, '')
			return { etag, href: url }
		},
		deleteContact: async (bookId: string, filename: string, expectedEtag: string, signal?: AbortSignal) => {
			await this.assertIdentity(signal)
			const url = `${this.davBase()}addressbooks/users/${encodeURIComponent(this.initial.userId)}/${davSegment(bookId)}/${davSegment(filename)}`
			const etagHeader = strongEtagHeader(expectedEtag)
			await axios.delete(url, {
				headers: { 'If-Match': etagHeader },
				signal,
				timeout: 15000,
			})
		},
	}

	private addressBookHref(href: string): string {
		const base = this.addressBookHomeUrl()
		const target = new URL(href, base)
		if (target.origin !== base.origin || target.username || target.password || target.search || target.hash || !target.pathname.startsWith(base.pathname)) {
			throw new Error('The native address-book path is unavailable.')
		}
		return target.href
	}

	private historyPath(id: string, digest: string, operation: 'approve' | 'execute' | 'cancel'): string {
		if (!/^[a-f0-9]{48}$/.test(id) || !/^[a-f0-9]{64}$/.test(digest)) {
			throw new Error('Invalid history preview.')
		}
		return `/history/${id}/${operation}`
	}

	private async authenticatedPost<T>(path: string, body: unknown, signal?: AbortSignal): Promise<T> {
		signal?.throwIfAborted()
		await this.assertIdentity(signal)
		if (!this.#cloudIdentity) {
			throw new Error('Sign in to Fadenstack again.')
		}
		const token = await this.#cloudIdentity(signal)
		signal?.throwIfAborted()
		const url = generateUrl(`/apps/fadenstack_agent${path}`)
		if (new URL(url, location.href).origin !== location.origin) {
			throw new Error('The Nextcloud request origin changed.')
		}
		// After sending, a lost answer (a time-out, a dropped connection) or one that is not the app's JSON (a proxy's error page)
		// leaves the outcome open: it is reported as not confirmed, never as success, and not sent again. Stop stays a Stop.
		// ASVS 5.0 V16.5.
		const unconfirmed = (error: unknown): never => {
			if (signal?.aborted) {
				throw error
			}
			throw new Error(UNCONFIRMED, { cause: error })
		}
		const response = await fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			redirect: 'error',
			cache: 'no-store',
			headers: { 'Content-Type': 'application/json', requesttoken: getRequestToken() ?? '', 'X-Fadenstack-Session': this.initial.binding, 'X-Fadenstack-Agent-Token': token },
			body: JSON.stringify(body),
			signal: signal ? AbortSignal.any([signal, AbortSignal.timeout(20000)]) : AbortSignal.timeout(20000),
		}).catch(unconfirmed)
		const data = await response.json().catch((error: unknown) => response.ok ? unconfirmed(error) : {}) as T & { message?: unknown, code?: unknown }
		if (!response.ok) {
			const message = response.status === 409 && typeof data.code === 'string' && typeof HISTORY_CONFLICTS[data.code] === 'string'
				? HISTORY_CONFLICTS[data.code]!
				: typeof data.message === 'string' ? serverMessage(data.message) : UNCONFIRMED
			// The person reads the translated words; the off-switch stays recognisable by its flag.
			const off = response.status === 403 && data.message === AGENT_DISABLED
			throw Object.assign(new Error(message), { response: { status: response.status, data: { ...data, message } }, ...(off ? { agentDisabled: true } : {}) })
		}
		return data
	}

	readonly searchTransport: SearchTransport = {
		plan: (filters, signal) => this.post<SearchPlan>('/search/plan', { filters }, signal),
		resolve: (resourceIds, scope, signal, content = false, listing = false) => this.post<FileMetadata[]>('/search/resolve', { resourceIds, scope, content, listing }, signal),
		capabilities: (signal) => this.post<SearchCapabilities>('/search/capabilities', {}, signal),
		content: (query, limit, page, signal) => this.post<NativeContentResults>('/search/content', { query, limit, page }, signal),
		dav: async (xml, signal) => {
			await this.assertIdentity(signal)
			const response = await axios.request<string>({
				url: generateRemoteUrl('dav/'),
				method: 'SEARCH',
				data: xml,
				headers: { 'Content-Type': 'text/xml; charset=utf-8' },
				responseType: 'text',
				signal,
				timeout: 15000,
			})
			if (response.status !== 207) {
				throw new Error('Native WebDAV SEARCH is unavailable on this Nextcloud server.')
			}
			return response.data
		},
	}

	async identity(signal?: AbortSignal): Promise<Identity> {
		return (await axios.get<Identity>(generateUrl('/apps/fadenstack_agent/config'), { timeout: 10000, signal })).data
	}

	async assertIdentity(signal?: AbortSignal): Promise<void> {
		const now = await this.identity(signal)
		if (now.userId !== this.initial.userId || now.binding !== this.initial.binding
			|| now.historyEnabled !== this.initial.historyEnabled
			|| now.fileProvenanceEnabled !== this.initial.fileProvenanceEnabled
			|| now.providerReadsEnabled !== this.initial.providerReadsEnabled
			|| (now.providerSections ?? []).join(',') !== (this.initial.providerSections ?? []).join(',')
			|| now.development !== this.initial.development
			|| (['extendedFilesEnabled', 'tablesEnabled', 'deckEnabled', 'calendarEnabled', 'tasksEnabled', 'contactsEnabled', 'filesReadsEnabled', 'folderCreateEnabled', 'filesMutationsEnabled'] as const).some((key) => now[key] !== this.initial[key])
			|| now.scopePolicy?.version !== this.initial.scopePolicy?.version
			|| now.serverUrl !== this.initial.serverUrl || now.agent !== this.initial.agent || !now.enabled
			// Shared AI: another mode, AI service, model or kind of server starts the panel again.
			|| (now.aiMode ?? 'server') !== (this.initial.aiMode ?? 'server') || sharedAiKey(now) !== sharedAiKey(this.initial)) {
			throw new SettingsChanged(t('fadenstack_agent', 'The agent\'s configuration or your Nextcloud session changed. Reload the page to continue.'))
		}
	}

	async post<T>(path: string, body: unknown, signal?: AbortSignal): Promise<T> {
		if ((this.initial.historyEnabled || this.initial.fileProvenanceEnabled) && (/^\/proposals(?:\/|$)/.test(path) || /^\/files\/(?:folder|operations)(?:\/|$)/.test(path) || path === '/creations/finish')) {
			return this.authenticatedPost(path, body, signal)
		}
		// A marked calendar event, task or contact is signed at commit time with the person's short cloud token, as a file is.
		if (this.initial.fileProvenanceEnabled && /^\/providers\/(?:calendar|tasks|contacts)\/[^/]+\/commit$/.test(path)) {
			return this.authenticatedPost(path, body, signal)
		}
		try {
			return (await axios.post<T>(generateUrl(`/apps/fadenstack_agent${path}`), body, {
				headers: { 'X-Fadenstack-Session': this.initial.binding },
				signal,
				timeout: 20000,
			})).data
		} catch (error) { throw nextcloudError(error) }
	}

	select(fileId: number, signal?: AbortSignal): Promise<FileContext> { return this.post('/context', { fileId }, signal) }
	scopeResource(resourceId: string, purpose: ResourcePurpose, signal: AbortSignal): Promise<NativeResource> { return this.post('/scope/resource', { resourceId, purpose }, signal) }
	read(contextId: string, signal?: AbortSignal): Promise<ReadResult> { return this.post('/context/read', { contextId }, signal) }
	list(contextId: string, signal?: AbortSignal): Promise<Listing> { return this.post('/context/list', { contextId }, signal) }
	propose(contextId: string, args: WriteArguments, signal?: AbortSignal): Promise<Proposal> {
		return this.post('/proposals', { contextId, ...args }, signal)
	}

	async approve(id: string, signal?: AbortSignal): Promise<void> { await this.post(`/proposals/${encodeURIComponent(id)}/approve`, {}, signal) }
	async cancelProposal(id: string): Promise<void> { await this.post(`/proposals/${encodeURIComponent(id)}/cancel`, {}, AbortSignal.timeout(5000)) }
	async commit(id: string, signal?: AbortSignal, mark?: WriteMark): Promise<WriteResult> {
		if (mark) {
			throw new Error('Prepare marked content before approval; a commit cannot change it.')
		}
		const result = await this.post<WriteResult | DavCreatePlan>(`/proposals/${encodeURIComponent(id)}/commit`, { createProtocol: 1 }, signal)
		if (!('kind' in result)) {
			return result
		}
		const prefix = `/files/${encodeURIComponent(this.initial.userId)}/`
		if (result.kind !== 'dav-create' || !result.dav_path.startsWith(prefix) || /[?#\r\n]/.test(result.dav_path)) {
			throw new Error('Invalid approved Nextcloud creation plan.')
		}
		await this.assertIdentity(signal)
		const [parent] = await this.searchTransport.resolve([result.parent_resource_id], 'all', signal ?? AbortSignal.timeout(20000))
		if (!parent?.folder || parent.path !== result.parent_path || parent.etag !== result.parent_etag || !(parent.permissions & 4)) {
			throw new Error('The approved destination changed. No write was performed.')
		}
		const put = await axios.put(generateRemoteUrl('dav') + result.dav_path, result.content, {
			headers: { 'Content-Type': 'text/plain; charset=utf-8', 'If-None-Match': '*', 'X-OC-CTime': String(Math.floor(Date.now() / 1000)) },
			signal,
			timeout: 20000,
		}).catch((error) => {
			const failed = nextcloudError(error)
			// No answer to the PUT (a time-out, a dropped connection): the file may exist. If-None-Match keeps a later try from
			// overwriting it. ASVS 5.0 V16.5.
			throw failed !== error || signal?.aborted ? failed : new Error(UNCONFIRMED, { cause: error }) // an answer with a status stays that answer
		})
		if (put.status !== 201) {
			throw new Error('Nextcloud did not confirm a new file creation. No success is claimed.')
		}
		await this.assertIdentity(signal)
		return this.post('/creations/finish', { receiptId: result.receiptId }, signal)
	}

	async proposeFolderCreate(resourceId: string, name: string, expectedRevision?: string, signal?: AbortSignal): Promise<FolderCreateProposal> {
		await this.assertIdentity(signal)
		signal?.throwIfAborted()
		const clientRequestId = `request-${crypto.randomUUID()}`
		let cancelled = false
		const cancel = () => {
			if (cancelled) {
				return
			}
			cancelled = true
			this.cancelFolderCreate(clientRequestId).catch(() => {})
		}
		signal?.addEventListener('abort', cancel, { once: true })
		try {
			const result = await this.post<FolderCreateProposal>('/files/folder/propose', { resourceId, name, expectedRevision, clientRequestId }, signal)
			signal?.throwIfAborted()
			return result
		} catch (error) {
			cancel()
			throw error
		} finally {
			signal?.removeEventListener('abort', cancel)
		}
	}

	async approveFolderCreate(id: string, signal?: AbortSignal): Promise<void> {
		await this.assertIdentity(signal)
		await this.post(`/files/folder/${encodeURIComponent(id)}/approve`, {}, signal)
	}

	async cancelFolderCreate(id: string, signal?: AbortSignal): Promise<void> {
		// Cancelling only own native-session state remains possible after agent or
		// integration configuration changes. Never send a cloud token for cleanup.
		await axios.post(generateUrl(`/apps/fadenstack_agent/files/folder/${encodeURIComponent(id)}/cancel`), {}, {
			headers: { 'X-Fadenstack-Session': this.initial.binding },
			timeout: 5000,
			signal: signal ? AbortSignal.any([signal, AbortSignal.timeout(5000)]) : AbortSignal.timeout(5000),
		})
	}

	async commitFolderCreate(id: string, signal?: AbortSignal): Promise<FolderCreateOutcome> {
		await this.assertIdentity(signal)
		const planOrOutcome = await this.post<DavFolderCreatePlan | FolderCreateOutcome>(
			`/files/folder/${encodeURIComponent(id)}/commit`,
			{ folderProtocol: 1 },
			signal,
		)
		if (!('kind' in planOrOutcome) || planOrOutcome.kind !== 'dav-create-folder') {
			return planOrOutcome as FolderCreateOutcome
		}
		const plan = folderDavPlan(planOrOutcome, id, this.initial.userId)
		await this.assertIdentity(signal)
		const [parent] = await this.searchTransport.resolve([plan.parent_resource_id], 'all', signal ?? AbortSignal.timeout(20000))
		if (!parent?.folder || parent.path !== plan.parent_path || parent.etag !== plan.parent_etag || !(parent.permissions & 4)) {
			throw new Error('The approved destination changed. No write was performed.')
		}

		if (signal?.aborted) {
			throw new Error('Operation was cancelled before dispatch.')
		}

		const headers: Record<string, string> = { 'If-None-Match': '*', 'X-Fadenstack-Folder-Ticket': plan.receiptId, 'X-Fadenstack-Session': this.initial.binding, requesttoken: getRequestToken() ?? '' }
		if (this.initial.historyEnabled) {
			if (!this.#cloudIdentity) {
				throw new Error('Sign in to Fadenstack again.')
			}
			headers['X-Fadenstack-Agent-Token'] = await this.#cloudIdentity(signal)
		}
		signal?.throwIfAborted()
		const target = generateRemoteUrl('dav').replace(/\/$/, '') + '/' + plan.dav_path.replace(/^\//, '')
		if (new URL(target, location.href).origin !== location.origin) {
			throw new Error('The native DAV request origin changed.')
		}
		let mkcolRes: Response
		try {
			mkcolRes = await this.nativeFetch(target, {
				method: 'MKCOL',
				headers,
				credentials: 'same-origin',
				redirect: 'error',
				cache: 'no-store',
				signal: signal ? AbortSignal.any([signal, AbortSignal.timeout(20000)]) : AbortSignal.timeout(20000),
			})
		} catch {
			return {
				outcome: 'ambiguous',
				history: 'not-integrated',
				proposalId: plan.receiptId,
				name: plan.name,
				parentResourceId: plan.parent_resource_id,
				target: plan.target,
				message: 'Folder creation could not be confirmed. Inspect the destination before trying again.',
			}
		}

		if (mkcolRes.status === 201) {
			const ocFileId = mkcolRes.headers.get('oc-fileid')
			if (typeof ocFileId !== 'string' || !/^[a-zA-Z0-9]{1,128}$/.test(ocFileId)) {
				return { outcome: 'ambiguous', history: 'not-integrated', proposalId: plan.receiptId, name: plan.name, parentResourceId: plan.parent_resource_id, target: plan.target, message: 'Nextcloud did not provide a creation identity. Inspect the destination before trying again.' }
			}
			try {
				await this.assertIdentity()
				return await this.finishFolderCreate(plan.receiptId, ocFileId, AbortSignal.timeout(10000))
			} catch {
				return {
					outcome: 'ambiguous',
					history: 'not-integrated',
					proposalId: plan.receiptId,
					name: plan.name,
					parentResourceId: plan.parent_resource_id,
					target: plan.target,
					message: 'Folder was created on the server, but final verification could not be completed. Inspect the destination before continuing.',
				}
			}
		}

		// A dispatched request's error may originate after a write (hooks or a
		// lost/replaced response). Status alone is not proof that nothing changed.
		return {
			outcome: 'ambiguous',
			history: 'not-integrated',
			proposalId: plan.receiptId,
			name: plan.name,
			parentResourceId: plan.parent_resource_id,
			target: plan.target,
			message: `Nextcloud returned status ${mkcolRes.status}. Creation is not confirmed; inspect the destination before trying again.`,
		}
	}

	async finishFolderCreate(receiptId: string, createdFileId = '', signal?: AbortSignal): Promise<FolderCreateOutcome> {
		await this.assertIdentity(signal)
		return this.post<FolderCreateOutcome>('/files/folder/finish', { receiptId, createdFileId }, signal)
	}

	async pdf(contextId: string, signal?: AbortSignal): Promise<Uint8Array> {
		const response = await axios.post<ArrayBuffer>(generateUrl('/apps/fadenstack_agent/context/content'), { contextId }, {
			headers: { 'X-Fadenstack-Session': this.initial.binding },
			responseType: 'arraybuffer',
			signal,
			timeout: 20000,
		})
		return new Uint8Array(response.data)
	}

	async getAppCapabilities(signal?: AbortSignal): Promise<AppCapabilities> {
		await this.assertIdentity(signal)
		const response = await axios.get<{ ocs: { data: { capabilities: Record<string, unknown> } } }>(
			generateUrl('/ocs/v2.php/cloud/capabilities?format=json'),
			{ headers: { 'OCS-APIRequest': 'true' }, signal, timeout: 10000 },
		)
		return response.data?.ocs?.data?.capabilities ?? {}
	}

	async createFolder(folderPath: string, name: string, signal?: AbortSignal): Promise<FolderCreateResult> {
		await this.assertIdentity(signal)
		if (typeof name !== 'string' || !name.trim() || name.length > 100 || /[\x00-\x1f\x7f/\\:<>"|?*]/.test(name) || name === '.' || name === '..') {
			throw new Error('A valid folder name up to 100 characters without path separators is required.')
		}
		const cleanFolder = davFilePath(folderPath)
		const targetRel = cleanFolder ? `${cleanFolder}/${encodeURIComponent(name)}` : encodeURIComponent(name)
		const davUrl = `${generateRemoteUrl('dav')}files/${encodeURIComponent(this.initial.userId)}/${targetRel}`

		try {
			const check = await axios.request({ url: davUrl, method: 'PROPFIND', headers: { Depth: '0' }, signal, timeout: 10000 })
			if (check.status === 200 || check.status === 207) {
				throw new Error('Destination folder already exists; overwriting is excluded.')
			}
		} catch (error) {
			const status = (error as { response?: { status?: number } })?.response?.status
			if (status !== 404) {
				throw error
			}
		}

		const response = await axios.request({
			url: davUrl,
			method: 'MKCOL',
			signal,
			timeout: 15000,
		})
		if (response.status !== 201) {
			throw new Error('Nextcloud did not confirm folder creation.')
		}
		return { path: `/${targetRel}`, name }
	}

	async copyFile(sourcePath: string, destinationPath: string, expectedEtag: string, signal?: AbortSignal): Promise<FileCopyMoveResult> {
		return this.copyOrMove('COPY', sourcePath, destinationPath, expectedEtag, signal)
	}

	async moveFile(sourcePath: string, destinationPath: string, expectedEtag: string, signal?: AbortSignal): Promise<FileCopyMoveResult> {
		return this.copyOrMove('MOVE', sourcePath, destinationPath, expectedEtag, signal)
	}

	private async copyOrMove(method: 'COPY' | 'MOVE', sourcePath: string, destinationPath: string, expectedEtag: string, signal?: AbortSignal): Promise<FileCopyMoveResult> {
		await this.assertIdentity(signal)
		if (!expectedEtag) {
			throw new Error('The expected source ETag is required.')
		}
		const cleanSource = davFilePath(sourcePath)
		const destination = !destinationPath.startsWith('/') && !destinationPath.includes('/')
			? `${sourcePath.slice(0, sourcePath.lastIndexOf('/') + 1)}${destinationPath}`
			: destinationPath
		const cleanDest = davFilePath(destination)
		if (!cleanSource || !cleanDest) {
			throw new Error('Valid source and destination paths are required.')
		}
		if (cleanSource === cleanDest) {
			throw new Error('Choose a different destination.')
		}

		const baseDav = `${generateRemoteUrl('dav')}files/${encodeURIComponent(this.initial.userId)}/`
		const sourceUrl = `${baseDav}${cleanSource}`
		const destUrl = `${baseDav}${cleanDest}`

		try {
			const check = await axios.request({ url: destUrl, method: 'PROPFIND', headers: { Depth: '0' }, signal, timeout: 10000 })
			if (check.status === 200 || check.status === 207) {
				throw new Error('Destination exists; overwriting is excluded.')
			}
		} catch (error) {
			const status = (error as { response?: { status?: number } })?.response?.status
			if (status !== 404) {
				throw error
			}
		}

		const fullDest = destUrl.startsWith('http') ? destUrl : (typeof location !== 'undefined' ? `${location.origin}${destUrl}` : destUrl)
		const response = await axios.request({
			url: sourceUrl,
			method,
			headers: {
				Destination: fullDest,
				Overwrite: 'F',
				'If-Match': strongEtagHeader(expectedEtag),
			},
			signal,
			timeout: 20000,
		})
		if (response.status !== 201 && response.status !== 204) {
			throw new Error(`Nextcloud did not confirm ${method === 'COPY' ? 'copying' : 'moving'} the file.`)
		}
		return { operation: method === 'COPY' ? 'copy' : 'move', source: `/${cleanSource}`, destination: `/${cleanDest}` }
	}

	async sharesRead(resourceId: string, expectedRevisionOrSignal?: string | AbortSignal, signal?: AbortSignal): Promise<ShareListing> {
		const expectedRevision = typeof expectedRevisionOrSignal === 'string' ? expectedRevisionOrSignal : undefined
		const actualSignal = expectedRevisionOrSignal instanceof AbortSignal ? expectedRevisionOrSignal : signal
		await this.assertIdentity(actualSignal)
		return this.post<ShareListing>('/files/shares', { resourceId, expectedRevision }, actualSignal)
	}

	async shareReadonly(path: string, recipientUserId: string, expectedEtag: string, signal?: AbortSignal): Promise<ShareEntry> {
		await this.assertIdentity(signal)
		const revision = strongEtagHeader(expectedEtag)
		const targetUrl = `${generateRemoteUrl('dav')}files/${encodeURIComponent(this.initial.userId)}/${davFilePath(path)}`
		const current = await axios.request<string>({ url: targetUrl, method: 'PROPFIND', data: '<d:propfind xmlns:d="DAV:"><d:prop><d:getetag/></d:prop></d:propfind>', headers: { Depth: '0', 'Content-Type': 'application/xml' }, responseType: 'text', signal, timeout: 10000 })
		const doc = parseXmlDoc(current.data)
		const observed = doc ? findElements(doc, 'DAV:', 'getetag')[0]?.textContent?.trim() : undefined
		if (current.status !== 207 || !observed || strongEtagHeader(observed) !== revision) {
			throw new Error('The share target revision changed. No share was sent.')
		}
		if (!recipientUserId || typeof recipientUserId !== 'string' || recipientUserId.length > 80) {
			throw new Error('A valid recipient Nextcloud user ID is required.')
		}
		const clean = '/' + path.replace(/^\/+/, '')
		const url = generateUrl('/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json')
		const response = await axios.post<{ ocs: { data: Record<string, unknown> } }>(
			url,
			{
				path: clean,
				shareType: 0,
				shareWith: recipientUserId,
				permissions: 1,
				sendMail: false,
			},
			{
				headers: { 'OCS-APIRequest': 'true', 'Content-Type': 'application/json' },
				signal,
				timeout: 20000,
			},
		)
		const s = response.data?.ocs?.data ?? {}
		const permissions = Number(s.permissions)
		if (permissions !== 1) {
			throw new Error('Share could not be verified as read-only.')
		}
		return {
			id: Number(s.id),
			shareType: Number(s.share_type ?? s.shareType ?? 0),
			shareWith: String(s.share_with ?? s.shareWith ?? recipientUserId),
			shareWithDisplayName: typeof (s.share_with_displayname ?? s.shareWithDisplayName) === 'string' ? String(s.share_with_displayname ?? s.shareWithDisplayName) : undefined,
			permissions: 1,
			path: String(s.path ?? clean),
			fileTarget: typeof (s.file_target ?? s.fileTarget) === 'string' ? String(s.file_target ?? s.fileTarget) : undefined,
			expiration: typeof s.expiration === 'string' ? s.expiration : null,
			mailSend: false,
		}
	}

	async organizeRead(resourceIdOrSignal?: string | AbortSignal, expectedRevisionOrSignal?: string | AbortSignal, signal?: AbortSignal): Promise<FolderListing> {
		const resourceId = typeof resourceIdOrSignal === 'string' ? resourceIdOrSignal : undefined
		const expectedRevision = typeof expectedRevisionOrSignal === 'string' ? expectedRevisionOrSignal : undefined
		const actualSignal = resourceIdOrSignal instanceof AbortSignal ? resourceIdOrSignal : (expectedRevisionOrSignal instanceof AbortSignal ? expectedRevisionOrSignal : signal)
		await this.assertIdentity(actualSignal)
		return this.post<FolderListing>('/files/organize', { resourceId, expectedRevision }, actualSignal)
	}
}

export class NextcloudRequestError extends Error {
	constructor(readonly status: number, message: string, options?: { cause?: unknown }) {
		super(message, options)
		this.name = requestErrorName(status)
	}
}
/**
 * The HTTP status of a failed request: from the app's own error, which `post()` throws, or from a request error not
 * wrapped yet. Undefined when no answer came back (a time-out, a dropped connection).
 */
export function requestStatus(error: unknown): number | undefined {
	if (error instanceof NextcloudRequestError) {
		return error.status
	}
	const status = (error as { response?: { status?: unknown } } | undefined)?.response?.status
	return typeof status === 'number' ? status : undefined
}
/**
 * Nextcloud did not answer: no response came back (a lost request, a network that is not back yet, a time-out), or a
 * proxy answered in its place (502, 503, 504). Any other answer is Nextcloud's own, such as 401 or a changed setup.
 */
export function noAnswer(error: unknown): boolean {
	if (error instanceof SettingsChanged) {
		return false
	}
	const status = requestStatus(error)
	if (status !== undefined) {
		return status === 502 || status === 503 || status === 504
	}
	const code = (error as { code?: unknown } | undefined)?.code
	return code === 'ERR_NETWORK' || code === 'ECONNABORTED' || code === 'ETIMEDOUT'
}
export function requestErrorName(status: number): string {
	return ({ 403: 'NextcloudForbidden', 404: 'NextcloudNotFound', 409: 'NextcloudConflict', 412: 'NextcloudPreconditionFailed', 423: 'NextcloudLocked', 429: 'NextcloudTooManyRequests' } as Record<number, string>)[status] ?? (status >= 500 ? 'NextcloudServerError' : 'NextcloudRequestFailed')
}
/** The server's answer for "Send for me", checked: four booleans, nothing else read. */
function sendForMeState(value: unknown): SendForMe {
	const data = value as Partial<Record<keyof SendForMe, unknown>> | null
	if (!data || typeof data !== 'object' || (['available', 'on', 'mail', 'talk'] as const).some((key) => typeof data[key] !== 'boolean')) {
		throw new Error('Invalid Send for me setting.')
	}
	return { available: data.available as boolean, on: data.on as boolean, mail: data.mail as boolean, talk: data.talk as boolean }
}
export function nextcloudError(error: unknown): unknown {
	const status = (error as { response?: { status?: unknown } })?.response?.status
	return typeof status === 'number' ? new NextcloudRequestError(status, errorMessage(error), { cause: error }) : error
}
/** A write whose outcome is open: sent, but no answer of the app came back. */
const UNCONFIRMED = 'The Nextcloud operation could not be confirmed.'
/** The Fadenstack console's words when an organisation turns the agent off (PHP `CloudApi::AGENT_DISABLED`). */
export const AGENT_DISABLED = 'Your organisation turned this agent off.'
export function errorMessage(error: unknown): string {
	const response = (error as { response?: { data?: { message?: unknown } } })?.response
	const message = typeof response?.data?.message === 'string'
		? response.data.message
		: error instanceof Error ? error.message : 'The operation failed.'
	return serverMessage(message)
}
/**
 * A message from the app's PHP, or a refusal of the app's own, in the person's language where it is one the app
 * translates: the off-switch, and the refusals of where content may go (rule of 2 Dec 2026), which the person reads in
 * the tool row and the model as the tool result.
 */
export function serverMessage(message: string): string {
	switch (message) {
		case AGENT_DISABLED: return t('fadenstack_agent', 'Your organisation turned this agent off.')
		case 'This chat used content marked as protected, so it cannot go into a mail or a Talk message. Start a new chat for this message.':
			return t('fadenstack_agent', 'This chat used content marked as protected, so it cannot go into a mail or a Talk message. Start a new chat for this message.')
		case 'A file this chat used was deleted. While it is gone, content from this chat cannot go into a mail, a Talk message or a shared folder. Start a new chat for this message.':
			return t('fadenstack_agent', 'A file this chat used was deleted. While it is gone, content from this chat cannot go into a mail, a Talk message or a shared folder. Start a new chat for this message.')
		case 'This Talk conversation is public or listed, so the agent does not post there.':
			return t('fadenstack_agent', 'This Talk conversation is public or listed, so the agent does not post there.')
		case 'This app is set up for protected data, so the agent does not put content into it.':
			return t('fadenstack_agent', 'This app is set up for protected data, so the agent does not put content into it.')
		case "This mail account or Talk conversation is outside your organisation's data movement policy.":
			return t('fadenstack_agent', 'This mail account or Talk conversation is outside your organisation\'s data movement policy.')
		case 'This provider source cannot be processed under the configured policy.':
			return t('fadenstack_agent', 'This content cannot be used under your organisation\'s policy for the agent.')
		default: return message
	}
}
/** The error is Nextcloud's refusal because the organisation turned the agent off (PHP 403 `CloudApi::AGENT_DISABLED`). */
export function isAgentDisabled(error: unknown): boolean {
	let current = error
	for (let depth = 0; current && typeof current === 'object' && depth < 4; depth++) {
		if ((current as { agentDisabled?: unknown }).agentDisabled === true) {
			return true
		}
		const response = (current as { response?: { status?: unknown, data?: { message?: unknown } } }).response
		if (response?.status === 403 && response.data?.message === AGENT_DISABLED) {
			return true
		}
		current = (current as { cause?: unknown }).cause
	}
	return false
}

function parseXmlDoc(raw: string): Document | null {
	if (typeof DOMParser === 'undefined') {
		return null
	}
	const doc = new DOMParser().parseFromString(raw, 'application/xml')
	if (doc.querySelector('parsererror')) {
		return null
	}
	return doc
}

function findElements(parent: Document | Element, ns: string, localName: string): Element[] {
	return Array.from(parent.getElementsByTagNameNS(ns, localName))
}

function getElemText(parent: Element, ns: string, localName: string): string {
	const el = findElements(parent, ns, localName)[0]
	return el?.textContent?.trim() ?? ''
}

function escapeXml(value: string): string {
	return value.replace(/[&<>"']/g, (ch) => ({
		'&': '&amp;',
		'<': '&lt;',
		'>': '&gt;',
		'"': '&quot;',
		"'": '&apos;',
	}[ch]!))
}

function validateDavHref(href: string, expectedParentUrl?: URL): string {
	if (!href || typeof href !== 'string' || /[\\\\\x00-\x1f\x7f]/.test(href)) {
		throw new Error('Missing or invalid DAV href.')
	}
	const base = expectedParentUrl ?? (typeof location !== 'undefined' ? new URL(location.href) : new URL('https://localhost/'))
	let target: URL
	try {
		target = new URL(href, base)
	} catch {
		throw new Error('Malformed DAV href.')
	}
	if (expectedParentUrl) {
		if (target.origin !== expectedParentUrl.origin) {
			throw new Error(`DAV href origin mismatch: ${target.origin} does not match expected ${expectedParentUrl.origin}`)
		}
		if (target.username || target.password) {
			throw new Error('DAV href contains disallowed userinfo or credentials.')
		}
		if (target.search || target.hash) {
			throw new Error('DAV href contains disallowed query or fragment parameters.')
		}
		const expectedPath = expectedParentUrl.pathname.replace(/\/$/, '')
		const targetPath = target.pathname.replace(/\/$/, '')
		if (targetPath !== expectedPath && !targetPath.startsWith(expectedPath + '/')) {
			throw new Error(`DAV href outside expected collection: ${target.pathname} is outside ${expectedParentUrl.pathname}`)
		}
		const child = targetPath === expectedPath ? '' : targetPath.slice(expectedPath.length + 1)
		if (child.includes('/')) {
			throw new Error('DAV href must identify a direct child of the expected collection.')
		}
		if (child) {
			davSegment(decodeURIComponent(child))
		}
	}
	return target.pathname
}

function findSuccessfulPropstats(responseEl: Element): Element[] {
	const propstats = Array.from(responseEl.children).filter((el) => el.namespaceURI === 'DAV:' && el.localName === 'propstat')
	const successfulProps: Element[] = []
	for (const ps of propstats) {
		const statusEl = Array.from(ps.children).find((el) => el.namespaceURI === 'DAV:' && el.localName === 'status')
		const status = statusEl?.textContent?.trim()
		if (status && /^HTTP\/\d(?:\.\d)?[ \t]+200(?:[ \t]|$)/.test(status)) {
			const propEl = Array.from(ps.children).find((el) => el.namespaceURI === 'DAV:' && el.localName === 'prop')
			if (propEl) {
				successfulProps.push(propEl)
			}
		}
	}
	return successfulProps
}

function getPropText(props: Element[], ns: string, localName: string): string {
	for (const prop of props) {
		const text = getElemText(prop, ns, localName)
		if (text) {
			return text
		}
	}
	return ''
}

function hasPropElement(props: Element[], ns: string, localName: string): boolean {
	for (const prop of props) {
		if (findElements(prop, ns, localName).length > 0) {
			return true
		}
	}
	return false
}

function parseCalendarsXml(xmlText: string, expectedParentUrl?: URL): DavCollection<DavCalendar> {
	const doc = parseDavMultistatus(xmlText)
	const responses = Array.from(doc.documentElement.children).filter((el) => el.namespaceURI === 'DAV:' && el.localName === 'response')
	const result: DavCalendar[] = []
	let complete = true
	for (const r of responses) {
		const props = findSuccessfulPropstats(r)
		if (!props.length) {
			complete = false
			continue
		}
		const isCalendar = hasPropElement(props, 'urn:ietf:params:xml:ns:caldav', 'calendar')
		if (!isCalendar) {
			continue
		}
		const rawHref = getElemText(r, 'DAV:', 'href')
		const validPath = validateDavHref(rawHref, expectedParentUrl)
		if (!validPath) {
			continue
		}
		const id = decodeURIComponent(validPath.replace(/\/$/, '').split('/').pop() ?? '')
		if (!id) {
			continue
		}
		const title = getPropText(props, 'DAV:', 'displayname') || id
		const comps: string[] = []
		for (const prop of props) {
			for (const c of findElements(prop, 'urn:ietf:params:xml:ns:caldav', 'comp')) {
				const name = c.getAttribute('name')
				if (name && !comps.includes(name)) {
					comps.push(name)
				}
			}
		}
		const canWrite = hasPropElement(props, 'DAV:', 'write')
		const color = getPropText(props, 'http://apple.com/ns/ical/', 'calendar-color')
		result.push({
			id,
			title,
			href: validPath,
			components: comps.length ? comps : ['VEVENT', 'VTODO'],
			canWrite,
			color: color || undefined,
		})
		if (result.length >= 10) {
			complete &&= r === responses.at(-1)
			break
		}
	}
	return davCollection(result, complete)
}

function scalarTimezone(value: unknown): string | undefined {
	if (value === undefined || value === null) {
		return undefined
	}
	if (typeof value !== 'string') {
		throw new Error('Invalid timezone parameter.')
	}
	return value
}

interface DavParsedTime {
	zone?: { tzid?: string }
	isUtc?: boolean
	isDate?: boolean
	timezone?: string
	toString(): string
}

function parseCalendarObjectsXml(xmlText: string, component: 'VEVENT' | 'VTODO', expectedParentUrl?: URL): DavCollection<DavCalendarObject> {
	const doc = parseDavMultistatus(xmlText)
	const responses = Array.from(doc.documentElement.children).filter((el) => el.namespaceURI === 'DAV:' && el.localName === 'response')
	const result: DavCalendarObject[] = []
	let complete = true
	for (const r of responses) {
		const rawHref = getElemText(r, 'DAV:', 'href')
		const validPath = validateDavHref(rawHref, expectedParentUrl)
		if (!validPath) {
			continue
		}

		// Collections are collections, not leaf calendar objects
		const isCollection = hasPropElement(findSuccessfulPropstats(r), 'DAV:', 'collection') || validPath.endsWith('/')
		if (isCollection) {
			continue
		}

		const props = findSuccessfulPropstats(r)
		if (!props.length) {
			complete = false
			continue
		}

		const rawEtag = getPropText(props, 'DAV:', 'getetag')
		const etag = davRevision(rawEtag)

		const rawData = getPropText(props, 'urn:ietf:params:xml:ns:caldav', 'calendar-data')
		if (!rawData) {
			complete = false
			continue
		}

		const filename = decodeURIComponent(validPath.split('/').pop() ?? '')
		if (!filename.endsWith('.ics')) {
			continue
		}

		try {
			const comp = parseDavDocument(rawData)
			const sub = comp.getFirstSubcomponent(component.toLowerCase())
			if (!sub) {
				continue
			}

			const dtstartProp = sub.getFirstProperty('dtstart')
			const dtendProp = sub.getFirstProperty('dtend')
			const dueProp = sub.getFirstProperty('due')

			let startUtc: string | undefined
			let startDate: string | undefined
			let endUtc: string | undefined
			let endDate: string | undefined
			let timezone: string | undefined
			let startTimezone: string | undefined
			let endTimezone: string | undefined
			let dueTimezone: string | undefined
			let dueDate: string | undefined
			let dueUtc: string | undefined

			if (dtstartProp) {
				const time = dtstartProp.getFirstValue() as unknown as DavParsedTime
				const tzid = scalarTimezone(dtstartProp.getParameter('tzid')) || (time.zone && time.zone.tzid !== 'floating' && time.zone.tzid !== 'UTC' ? time.zone.tzid : undefined)
				startTimezone = tzid || time.zone?.tzid || 'floating'
				if (time.zone?.tzid === 'UTC' || time.isUtc) {
					startUtc = time.toString()
				} else {
					startDate = time.toString()
					timezone = tzid || 'floating'
				}
			}
			if (dtendProp) {
				const time = dtendProp.getFirstValue() as unknown as DavParsedTime
				endTimezone = scalarTimezone(dtendProp.getParameter('tzid')) || time.zone?.tzid || 'floating'
				if (time.zone?.tzid === 'UTC' || time.isUtc) {
					endUtc = time.toString()
				} else {
					endDate = time.toString()
				}
			}
			if (dueProp) {
				const time = dueProp.getFirstValue() as unknown as DavParsedTime
				dueTimezone = scalarTimezone(dueProp.getParameter('tzid')) || time.zone?.tzid || 'floating'
				if (time.isDate) {
					dueDate = time.toString()
				} else if (time.zone?.tzid === 'UTC' || time.isUtc) {
					dueUtc = time.toString()
				} else {
					dueDate = time.toString()
					timezone = scalarTimezone(dueProp.getParameter('tzid')) || time.timezone || 'floating'
				}
			}

			const summary = sub.getFirstPropertyValue('summary')
			const description = sub.getFirstPropertyValue('description')
			const location = sub.getFirstPropertyValue('location')
			const status = sub.getFirstPropertyValue('status')
			const percentComplete = sub.getFirstPropertyValue('percent-complete')
			const priority = sub.getFirstPropertyValue('priority')
			const uid = sub.getFirstPropertyValue('uid')

			const isRecurring = !!sub.getFirstProperty('rrule')
				|| !!sub.getFirstProperty('recurrence-id')
				|| !!sub.getFirstProperty('rdate')
				|| !!sub.getFirstProperty('exdate')
				|| comp.getAllSubcomponents(component.toLowerCase()).length > 1

			const hasAttendees = !!sub.getFirstProperty('attendee') || !!sub.getFirstProperty('organizer')

			const propertyParameters: Record<string, string> = {}
			for (const prop of sub.getAllProperties()) {
				const key = prop.name.toUpperCase()
				const property = contentProperty(prop.toICALString())
				if (property) {
					propertyParameters[key] = property.header
				}
			}

			result.push({
				href: validPath,
				filename,
				etag,
				summary: typeof summary === 'string' ? summary : undefined,
				description: typeof description === 'string' ? description : undefined,
				location: typeof location === 'string' ? location : undefined,
				startUtc,
				startDate,
				endUtc,
				endDate,
				timezone,
				startTimezone,
				endTimezone,
				dueTimezone,
				dueDate,
				dueUtc,
				status: typeof status === 'string' ? status : undefined,
				percentComplete: percentComplete !== undefined && percentComplete !== null ? String(percentComplete) : undefined,
				priority: priority !== undefined && priority !== null ? String(priority) : undefined,
				uid: typeof uid === 'string' ? uid : undefined,
				recurring: isRecurring,
				hasAttendees,
				propertyParameters,
			})
			if (result.length >= 50) {
				complete &&= r === responses.at(-1)
				break
			}
		} catch {
			complete = false
			continue
		}
	}
	return davCollection(result, complete)
}

function parseAddressBooksXml(xmlText: string, expectedParentUrl?: URL): DavCollection<DavAddressBook> {
	const doc = parseDavMultistatus(xmlText)
	const responses = Array.from(doc.documentElement.children).filter((el) => el.namespaceURI === 'DAV:' && el.localName === 'response')
	const result: DavAddressBook[] = []
	let complete = true
	for (const r of responses) {
		const props = findSuccessfulPropstats(r)
		if (!props.length) {
			complete = false
			continue
		}
		const isBook = hasPropElement(props, 'urn:ietf:params:xml:ns:carddav', 'addressbook')
		if (!isBook) {
			continue
		}
		const rawHref = getElemText(r, 'DAV:', 'href')
		const validPath = validateDavHref(rawHref, expectedParentUrl)
		if (!validPath) {
			continue
		}
		const id = decodeURIComponent(validPath.replace(/\/$/, '').split('/').pop() ?? '')
		if (!id) {
			continue
		}
		const title = getPropText(props, 'DAV:', 'displayname') || id
		const canWrite = hasPropElement(props, 'DAV:', 'write')
		result.push({ id, title, href: validPath, canWrite })
		if (result.length >= 10) {
			complete &&= r === responses.at(-1)
			break
		}
	}
	return davCollection(result, complete)
}

function parseContactsXml(xmlText: string, bookTitle: string, expectedParentUrl?: URL): DavCollection<DavContact> {
	const doc = parseDavMultistatus(xmlText)
	const responses = Array.from(doc.documentElement.children).filter((el) => el.namespaceURI === 'DAV:' && el.localName === 'response')
	const result: DavContact[] = []
	let complete = true
	for (const r of responses) {
		const rawHref = getElemText(r, 'DAV:', 'href')
		const validPath = validateDavHref(rawHref, expectedParentUrl)
		if (!validPath) {
			continue
		}

		// Collections are not leaf contacts
		const isCollection = hasPropElement(findSuccessfulPropstats(r), 'DAV:', 'collection') || validPath.endsWith('/')
		if (isCollection) {
			continue
		}

		const props = findSuccessfulPropstats(r)
		if (!props.length) {
			complete = false
			continue
		}

		const rawEtag = getPropText(props, 'DAV:', 'getetag')
		const etag = davRevision(rawEtag)

		const rawData = getPropText(props, 'urn:ietf:params:xml:ns:carddav', 'address-data')
		if (!rawData) {
			complete = false
			continue
		}

		const filename = decodeURIComponent(validPath.split('/').pop() ?? '')
		if (!filename.endsWith('.vcf')) {
			continue
		}

		try {
			const comp = parseDavDocument(rawData)
			if (comp.name !== 'vcard') {
				continue
			}

			const uid = comp.getFirstPropertyValue('uid')
			const fn = comp.getFirstPropertyValue('fn')
			const email = comp.getFirstPropertyValue('email')
			const tel = comp.getFirstPropertyValue('tel')
			const note = comp.getFirstPropertyValue('note')
			const catProp = comp.getFirstProperty('categories')
			const categories = catProp ? (catProp.getValues().join(',') || catProp.getFirstValue()) : undefined

			result.push({
				href: validPath,
				filename,
				book: bookTitle,
				uid: typeof uid === 'string' ? uid : undefined,
				name: typeof fn === 'string' ? fn : undefined,
				email: typeof email === 'string' ? email : undefined,
				tel: typeof tel === 'string' ? tel : undefined,
				note: typeof note === 'string' ? note : undefined,
				categories: typeof categories === 'string' ? categories : undefined,
				etag,
			})
			if (result.length >= 50) {
				complete &&= r === responses.at(-1)
				break
			}
		} catch {
			complete = false
			continue
		}
	}
	return davCollection(result, complete)
}

/** What identifies shared AI's service for the panel: its origin, model and kind (the check result may change). */
function sharedAiKey(identity: Identity): string {
	const shared = identity.sharedAi
	return shared ? JSON.stringify([shared.origin, shared.model, shared.kind]) : ''
}
