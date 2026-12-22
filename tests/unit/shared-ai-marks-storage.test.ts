import { createHash } from 'node:crypto'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, markRaw, nextTick } from 'vue'
import AgentChat from '../../src/components/AgentChat.vue'
import { OpenAiFake } from '@fadenstack/testing'
import { DeviceSigner } from '@fadenstack/provenance'
import type { FetchLike } from '@fadenstack/client'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import type { FileApi, FileContext, Identity } from '../../src/integrations/nextcloud/types.ts'
import { TURN_TEST_TIMEOUT_MS } from '../helpers/until.ts'
// These tests run whole agent turns; a turn takes longer on a busy machine (tests/helpers/until.ts).
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

// The relay's address on this Nextcloud, as a root install gives it (jsdom has no webroot).
vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}/index.php${path}` }))

/**
 * Release gate M1: the marks on copied answers with shared AI when the browser's storage fails. The device key, the kept
 * records and the placement log live in IndexedDB (the SDK's LocalProvenanceBackend and DeviceSigner, src/agent/sharedAi.ts).
 * Whatever fails there, a copy leaves either with a mark that checks out and whose record is kept, or with no mark at all and
 * the panel's note; never with a mark that points nowhere. The log holds no content. ASVS 5.0 V16.5 (errors fail safe),
 * V14.2 (data kept on the device).
 *
 * jsdom has no IndexedDB, so this file brings a small one in memory with the faults a browser shows: storage switched off
 * (the property throws), an open that fails or is blocked by another tab, a quota that aborts a write at commit, and the
 * database deleted by another tab.
 */

const sharedAi = { origin: 'http://ai.lan:11434', host: 'ai.lan', model: 'qwen3:4b', kind: 'ollama', check: null }
const identity: Identity = { userId: 'pilot-alice', binding: 'binding-1', enabled: true, serverUrl: '', agent: '', development: false, aiMode: 'shared', sharedAi }
const selected: FileContext = { id: 'opaque-context', parentId: 1, expires: 9999999999, file: { id: 2, name: 'report.md', path: '/report.md', etag: 'revision-1', mime: 'text/markdown', size: 20, folder: false, permissions: 31, url: 'https://cloud.test/f/2' } }
const ANSWER = 'A confidential answer: the budget for the project is 41,500 and travel is above plan.'
const HTML = `<p>${ANSWER}</p>`
const DATABASE = `fadenstack-provenance:nextcloud:${createHash('sha256').update('pilot-alice').digest('hex')}`

function fixture(answers: ReturnType<typeof OpenAiFake.text>[]) {
	const ai = new OpenAiFake()
	ai.answers.push(...answers)
	const fetchImpl: FetchLike = (input, init) => ai.fetch(input, init)
	const files: FileApi = {
		identity: vi.fn(async () => identity),
		assertIdentity: vi.fn(async () => {}),
		select: vi.fn(async () => selected),
		read: vi.fn(async () => ({ file: selected.file, text: 'The report says 3 %.', partial: false, totalCharacters: 20, processedCharacters: 20 })),
		pdf: vi.fn(async () => new Uint8Array()),
		list: vi.fn(async () => ({ folder: { ...selected.file, folder: true }, files: [], partial: false })),
		propose: vi.fn(),
		approve: vi.fn(),
		commit: vi.fn(),
	}
	return new NextcloudAgent(identity, files, fetchImpl)
}

// --- A small IndexedDB in memory, with a browser's faults --------------------------------------------------------------

type Rows = Map<unknown, unknown>
type Entry = { version: number, stores: Map<string, { rows: Rows, next: number }> }
type Handler = ((event: unknown) => void) | null
/** `open`: 'blocked', or the DOMException name the open fails with. `write`: per store, the DOMException a commit aborts with. */
type Faults = { open?: string, write?: Partial<Record<'keys' | 'records' | 'placements', string>> }

class FakeRequest {
	result: unknown = undefined
	error: DOMException | null = null
	onsuccess: Handler = null
	onerror: Handler = null
	onupgradeneeded: Handler = null
	onblocked: Handler = null
}

class FakeStore {
	constructor(private readonly tx: FakeTransaction, private readonly name: string) {}
	#store() {
		return this.tx.db.entry.stores.get(this.name)!
	}

	get(key: unknown) { return this.tx.request(this.name, false, () => this.#store().rows.get(key)) }
	put(value: unknown, key: unknown) { return this.tx.request(this.name, true, () => { this.#store().rows.set(key, value); return key }) }
	add(value: unknown) { return this.tx.request(this.name, true, () => { const store = this.#store(); store.rows.set(++store.next, value); return store.next }) }
	delete(key: unknown) { return this.tx.request(this.name, true, () => { this.#store().rows.delete(key) }) }
	count() { return this.tx.request(this.name, false, () => this.#store().rows.size) }
	getAll() { return this.tx.request(this.name, false, () => [...this.#store().rows.values()]) }
	getAllKeys(_query: unknown, count?: number) { return this.tx.request(this.name, false, () => [...this.#store().rows.keys()].slice(0, count)) }
}

/** Requests run one by one; at the end the transaction commits, or aborts with the store's fault and keeps nothing it wrote. */
class FakeTransaction {
	oncomplete: Handler = null
	onerror: Handler = null
	onabort: Handler = null
	error: DOMException | null = null
	#pending = 0
	#ended = false
	readonly #before = new Map<string, Rows>()
	constructor(readonly db: FakeDatabase) {}

	objectStore(name: string) {
		return new FakeStore(this, name)
	}

	request(store: string, write: boolean, op: () => unknown): FakeRequest {
		if (this.#ended) {
			throw new DOMException('The transaction has finished.', 'TransactionInactiveError')
		}
		if (write && !this.#before.has(store)) {
			this.#before.set(store, new Map(this.db.entry.stores.get(store)!.rows))
		}
		const request = new FakeRequest()
		this.#pending++
		setTimeout(() => {
			this.#pending--
			request.result = op()
			request.onsuccess?.({})
			setTimeout(() => this.#settle(), 0)
		}, 0)
		return request
	}

	#settle() {
		if (this.#ended || this.#pending > 0) {
			return
		}
		this.#ended = true
		const fault = [...this.#before.keys()].map((store) => this.db.factory.faults.write?.[store as 'keys']).find(Boolean)
		if (fault) {
			for (const [store, rows] of this.#before) {
				this.db.entry.stores.get(store)!.rows = rows
			}
			this.error = new DOMException('The browser could not store this.', fault)
			this.onabort?.({})
			return
		}
		this.oncomplete?.({})
	}
}

class FakeDatabase {
	onversionchange: Handler = null
	#closed = false
	constructor(readonly factory: FakeIndexedDb, readonly name: string, readonly entry: Entry) {}
	get objectStoreNames() {
		return { contains: (name: string) => this.entry.stores.has(name) }
	}

	createObjectStore(name: string) {
		this.entry.stores.set(name, { rows: new Map(), next: 0 })
	}

	transaction(_stores: string[], _mode: string) {
		if (this.#closed) {
			throw new DOMException('The database connection is closing.', 'InvalidStateError')
		}
		return new FakeTransaction(this)
	}

	close() {
		this.#closed = true
		this.factory.connections.delete(this)
	}
}

class FakeIndexedDb {
	readonly databases = new Map<string, Entry>()
	readonly connections = new Set<FakeDatabase>()
	faults: Faults = {}

	open(name: string, version: number) {
		const request = new FakeRequest()
		setTimeout(() => {
			if (this.faults.open === 'blocked') {
				request.onblocked?.({})
				return
			}
			if (this.faults.open) {
				request.error = new DOMException('The browser did not open the database.', this.faults.open)
				request.onerror?.({})
				return
			}
			let entry = this.databases.get(name)
			if (!entry) {
				entry = { version: 0, stores: new Map() }
				this.databases.set(name, entry)
			}
			const db = new FakeDatabase(this, name, entry)
			request.result = db
			if (entry.version < version) {
				request.onupgradeneeded?.({ oldVersion: entry.version })
				entry.version = version
			}
			this.connections.add(db)
			request.onsuccess?.({})
		}, 0)
		return request
	}

	/** What another tab does for "Remove my data": open connections are told, and the database goes. */
	deleteDatabase(name: string) {
		const request = new FakeRequest()
		setTimeout(() => {
			for (const db of [...this.connections]) {
				if (db.name === name) {
					db.onversionchange?.({})
				}
			}
			const entry = this.databases.get(name)
			this.databases.delete(name)
			request.onsuccess?.({ oldVersion: entry?.version ?? 0 })
		}, 0)
		return request
	}

	rows(store: 'keys' | 'records' | 'placements'): Rows {
		return this.databases.get(DATABASE)?.stores.get(store)?.rows ?? new Map()
	}
}

// --- The checks -----------------------------------------------------------------------------------------------------------

type Copied = Awaited<ReturnType<NextcloudAgent['agent']['markCopy']>>

/** No mark: the text and HTML as they were, no record id, and the panel's note counted. */
function expectUnmarked(copied: Copied, host: NextcloudAgent, notes: number) {
	expect(copied.marked).toBe(false)
	expect(copied.text).toBe(ANSWER)
	expect(copied.html).toBe(HTML)
	expect(copied.html).not.toContain('data-ai-generated')
	expect(copied.recordId).toBeUndefined()
	expect(host.copyNotes.unmarked).toBe(notes)
}

/** A mark that checks out: the HTML carries the record's id, the record is kept on the device, and its signature verifies. */
async function expectMarked(copied: Copied, host: NextcloudAgent, notes: number) {
	expect(copied.marked).toBe(true)
	expect(copied.text).toBe(ANSWER)
	expect(copied.recordId).toMatch(/^[0-9a-f-]{36}$/)
	expect(copied.html).toContain(`data-ai-generated="${copied.recordId}"`)
	const kept = await (await host.marks!.backend()).keptRecords()
	const record = kept.find((entry) => entry.signed.record.id === copied.recordId)
	expect(record, 'the mark points to a record this browser keeps').toBeDefined()
	expect(await DeviceSigner.verify(record!.signed.signature)).not.toBeNull()
	expect(host.copyNotes.unmarked).toBe(notes)
}

/** The app's own log lines name no content. */
function expectNoContentLogged(warn: ReturnType<typeof vi.spyOn>) {
	const logged = JSON.stringify(warn.mock.calls)
	expect(logged).not.toContain('confidential')
	expect(logged).not.toContain('41,500')
}

async function answered() {
	const host = fixture([OpenAiFake.text(ANSWER), OpenAiFake.text(ANSWER)])
	await host.connectShared()
	await host.send('What does the report say?')
	return host
}

afterEach(() => {
	vi.unstubAllGlobals()
	vi.restoreAllMocks()
	delete (globalThis as { indexedDB?: unknown }).indexedDB
})

describe('shared AI: marks on copies when the browser\'s storage fails (release gate M1)', () => {
	it('storage switched off in the browser (reading indexedDB throws): no mark, the note, no content in the log', async () => {
		const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
		const host = await answered()
		try {
			Object.defineProperty(globalThis, 'indexedDB', { configurable: true, get() { throw new DOMException('The operation is insecure.', 'SecurityError') } })
			expectUnmarked(await host.agent.markCopy({ text: ANSWER, html: HTML }), host, 1)
			expectNoContentLogged(warn)
		} finally { host.stop(); await host.dispose() }
	})

	it.each([
		['the open fails (a private window, a broken profile)', 'InvalidStateError'],
		['the open is blocked by another tab', 'blocked'],
	])('%s: no mark, the note, and nothing is stored', async (_case, fault) => {
		const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
		const db = new FakeIndexedDb()
		db.faults = { open: fault }
		vi.stubGlobal('indexedDB', db)
		const host = await answered()
		try {
			expectUnmarked(await host.agent.markCopy({ text: ANSWER, html: HTML }), host, 1)
			expect(db.databases.size).toBe(0)
			expectNoContentLogged(warn)
		} finally { host.stop(); await host.dispose() }
	})

	it('storage full before the key could be kept: no key in memory only, no mark, the note', async () => {
		const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
		const db = new FakeIndexedDb()
		db.faults = { write: { keys: 'QuotaExceededError' } }
		vi.stubGlobal('indexedDB', db)
		const host = await answered()
		try {
			expectUnmarked(await host.agent.markCopy({ text: ANSWER, html: HTML }), host, 1)
			expect(db.rows('keys').size).toBe(0)
			expect(db.rows('records').size).toBe(0)
			expectNoContentLogged(warn)
		} finally { host.stop(); await host.dispose() }
	})

	it('storage full when the record is kept: that copy has no mark and the note; the mark made before still checks out', async () => {
		const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
		const db = new FakeIndexedDb()
		vi.stubGlobal('indexedDB', db)
		const host = await answered()
		try {
			const first = await host.agent.markCopy({ text: ANSWER, html: HTML })
			await expectMarked(first, host, 0)
			expect(db.rows('keys').size).toBe(1)

			db.faults = { write: { records: 'QuotaExceededError' } }
			const second = await host.agent.markCopy({ text: ANSWER, html: HTML })
			expectUnmarked(second, host, 1)
			// No record of the second copy is kept, so no mark may point to one; the first record is untouched.
			expect([...db.rows('records').keys()]).toEqual([first.recordId])
			db.faults = {}
			await expectMarked(first, host, 1)
			expectNoContentLogged(warn)
		} finally { host.stop(); await host.dispose() }
	})

	it('placement log full: the copy keeps its mark, which checks out, and no note claims it has none', async () => {
		// A report that fails never fails the placement (the SDK's pipeline): the record is kept and signed, so the mark is true.
		const db = new FakeIndexedDb()
		db.faults = { write: { placements: 'QuotaExceededError' } }
		vi.stubGlobal('indexedDB', db)
		const host = await answered()
		try {
			await expectMarked(await host.agent.markCopy({ text: ANSWER, html: HTML }), host, 0)
			expect(db.rows('placements').size).toBe(0)
		} finally { host.stop(); await host.dispose() }
	})

	it('the database deleted in another tab between two copies: the next copy is marked, and its record is kept again', async () => {
		const db = new FakeIndexedDb()
		vi.stubGlobal('indexedDB', db)
		const host = await answered()
		try {
			const first = await host.agent.markCopy({ text: ANSWER, html: HTML })
			await expectMarked(first, host, 0)
			expect(db.databases.has(DATABASE)).toBe(true)

			await new Promise<void>((resolve) => { db.deleteDatabase(DATABASE).onsuccess = () => resolve() })
			expect(db.databases.has(DATABASE)).toBe(false)
			expect(db.connections.size).toBe(0) // the open connection closed for the deletion and held nothing up

			const second = await host.agent.markCopy({ text: ANSWER, html: HTML })
			await expectMarked(second, host, 0)
			// The deleted record stays deleted: only the new copy's record is in the database made again.
			expect([...db.rows('records').keys()]).toEqual([second.recordId])
		} finally { host.stop(); await host.dispose() }
	})

	it('after a failure the next copy is marked again once the storage works, and only the failed copy got the note', async () => {
		const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
		const db = new FakeIndexedDb()
		db.faults = { open: 'UnknownError' }
		vi.stubGlobal('indexedDB', db)
		const host = await answered()
		try {
			expectUnmarked(await host.agent.markCopy({ text: ANSWER, html: HTML }), host, 1)
			db.faults = {}
			await expectMarked(await host.agent.markCopy({ text: ANSWER, html: HTML }), host, 1)
			expectNoContentLogged(warn)
		} finally { host.stop(); await host.dispose() }
	})

	it('the person sees the note in the panel when a copy could not be marked', async () => {
		vi.spyOn(console, 'warn').mockImplementation(() => {})
		const db = new FakeIndexedDb()
		db.faults = { write: { keys: 'QuotaExceededError' } }
		vi.stubGlobal('indexedDB', db)
		const host = await answered()
		const root = document.createElement('div')
		document.body.append(root)
		const app = createApp(AgentChat, { host: markRaw(host) })
		app.mount(root)
		try {
			await nextTick()
			expect(root.querySelector('.fadenstack-copy-note')).toBeNull()
			expectUnmarked(await host.agent.markCopy({ text: ANSWER, html: HTML }), host, 1)
			await nextTick()
			const note = root.querySelector<HTMLElement>('.fadenstack-copy-note')
			expect(note).not.toBeNull()
			expect(note!.getAttribute('role')).toBe('alert')
			expect(note!.textContent).toContain('No AI mark: it could not be signed.')
		} finally { app.unmount(); root.remove(); host.stop(); await host.dispose() }
	})
})
