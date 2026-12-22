import { ScopeViolation } from './limits.ts'
import { communicationAllows, MOVEMENT_GONE, MOVEMENT_PROTECTED } from './scope.ts'
import type { DestinationAudience, NativeResource, ScopePolicy, SourceClass } from './scope.ts'

/** Calls one chat may remember for its files; more need a new conversation, as the 200 sources do. */
const CALL_LIMIT = 1000

/** What one read of files put into the chat: which files at which version, in which turn, and the fence of its text. */
export interface FileCall {
	readonly id: string
	readonly turn: number
	open: boolean
	readonly reads: { readonly resourceId: string, readonly revision: string }[]
	marker?: string
}

/**
 * The version of a deleted file: no read ever has it. A read whose version is unknown, such as an excerpt of the search
 * index, has '' and so never matches either.
 */
const GONE = '\u0000deleted'

/**
 * Content already in a conversation keeps its original classification after a file moves or changes. A file that changed
 * since it was read does not lock the chat: the text read before is withheld from the model from the next turn on, as for
 * the other apps (changedSources.ts). Its fence names it, so a repeated call id or a cut changes nothing.
 */
export class SourceLedger {
	readonly #classes = new Map<string, Set<SourceClass>>()
	readonly #shareSources = new Set<string>()
	/**
	 * Files whose text or excerpt the chat has: they are checked again as read. Any other file gave only its name and
	 * details, in a file name search, a folder list or its details, so it is checked again for that, as a file shared
	 * without download permission may be listed and not read. OWASP ASVS 5.0 V8.2.2.
	 */
	readonly #reads = new Set<string>()
	/** The version of each file as last authorized: at its read, then again before every model request. */
	readonly #revisions = new Map<string, string>()
	readonly #calls: FileCall[] = []
	/**
	 * Files the person deleted: asked for again before each request, as they may be back. Their class stays for the checks
	 * of this chat. While one is gone, its class now is unknown, so nothing goes to Mail, Talk or a shared folder.
	 */
	readonly #gone = new Set<string>()
	/** Each turn starts a new ledger from the last one; a read of this turn stays until its answer is done. */
	readonly turn: number

	constructor(previous?: SourceLedger) {
		this.turn = previous ? previous.turn + 1 : 0
		if (previous) {
			for (const [reference, classes] of previous.#classes) {
				this.#classes.set(reference, new Set(classes))
			}
			for (const reference of previous.#shareSources) {
				this.#shareSources.add(reference)
			}
			for (const reference of previous.#reads) {
				this.#reads.add(reference)
			}
			for (const [reference, revision] of previous.#revisions) {
				this.#revisions.set(reference, revision)
			}
			for (const call of previous.#calls) {
				this.#calls.push({ ...call, open: false, reads: [...call.reads] })
			}
			for (const reference of previous.#gone) {
				this.#gone.add(reference)
			}
		}
	}

	/** The files to authorize again before their text goes out; a deleted file too, as it may be back. */
	get references(): readonly string[] { return [...this.#classes.keys()] }
	/**
	 * Share metadata requires current inspection permission even when file READ remains. Only a file this chat has by its
	 * name and details alone is checked for those; any other is checked as read.
	 */
	purpose(reference: string): 'read' | 'metadata' | 'shares' {
		return this.#shareSources.has(reference) ? 'shares' : this.#classes.has(reference) && !this.#reads.has(reference) ? 'metadata' : 'read'
	}

	/**
	 * `purpose`: what the chat got from the file. Only 'metadata' means its name and details alone; they never lower a
	 * file checked as read. Any other purpose makes it checked as read from then on. Without one, a file stays as it was,
	 * and a new file counts as read.
	 * `callId`: the read that put the file into the chat, passed on by name, so two reads keep their own files. `read`:
	 * the version the read's result came with, where the file was checked after it.
	 */
	record(resource: NativeResource, purpose?: 'read' | 'metadata' | 'shares', callId?: string, read = resource.revision): void {
		let classes = this.#classes.get(resource.resourceId)
		if (!classes) {
			if (this.#classes.size >= 200) {
				throw new ScopeViolation('resource_limit', 'Start a new conversation to use more sources.')
			}
			classes = new Set()
			this.#classes.set(resource.resourceId, classes)
			if (purpose === undefined) {
				this.#reads.add(resource.resourceId)
			}
		}
		classes.add(resource.sourceClass)
		if (purpose === 'shares') {
			this.#shareSources.add(resource.resourceId)
		}
		if (purpose !== undefined && purpose !== 'metadata') {
			this.#reads.add(resource.resourceId)
		}
		this.#revisions.set(resource.resourceId, resource.revision)
		this.#gone.delete(resource.resourceId)
		if (callId !== undefined) {
			for (const call of this.#calls) {
				if (call.id === callId && call.open) {
					call.reads.push({ resourceId: resource.resourceId, revision: read })
				}
			}
		}
	}

	/**
	 * The person deleted the file: it is gone for everyone while it lies in their trash. Every earlier text of it is left
	 * out from the next turn on, and the chat goes on. A check that finds it again records it again, after a restore.
	 */
	gone(reference: string): void {
		this.#gone.add(reference)
		this.#revisions.set(reference, GONE)
	}

	/** Whether the file was found deleted at its last check. */
	isGone(reference: string): boolean { return this.#gone.has(reference) }

	/** A read of files starts: a tool call, or the file the person included. An AI service may repeat an id: each gets its entry. */
	beginCall(id: string): FileCall {
		if (this.#calls.length >= CALL_LIMIT) {
			throw new ScopeViolation('resource_limit', 'Start a new conversation to use more sources.')
		}
		const call: FileCall = { id, turn: this.turn, open: true, reads: [] }
		this.#calls.push(call)
		return call
	}

	/** The read ended; `marker` is the opening of the fence the model got its text in. */
	endCall(call: FileCall, marker: string | undefined): void {
		call.open = false
		if (marker) {
			call.marker = marker
		}
	}

	/** The fences of earlier turns' reads whose file changed since. */
	withheldMarkers(): string[] {
		return this.#calls.filter((call) => call.marker && this.#withheld(call)).map((call) => call.marker!)
	}

	/**
	 * The withheld fences that hold only excerpts without a version of their own, such as those of the search index: their
	 * files may be unchanged, so they are not said to have changed.
	 */
	excerptMarkers(): string[] {
		return this.#calls.filter((call) => call.marker && this.#withheld(call)
			&& call.reads.filter((read) => this.#revisions.get(read.resourceId) !== read.revision).every((read) => read.revision === '' && !this.#gone.has(read.resourceId)))
			.map((call) => call.marker!)
	}

	/** Whether a result with this call id is withheld: for `read_result` by id. */
	isWithheld(id: string): boolean {
		return this.#calls.some((call) => call.id === id && this.#withheld(call))
	}

	/**
	 * Whether a withheld result of Files has a changed file that was not read again since, and whether one of its files
	 * was deleted. A later read of the file whose text the model got counts, also one of the running answer. A deleted
	 * file cannot be read, so it counts apart. An excerpt without a version of its own counts apart as well: its file may
	 * be unchanged.
	 */
	changedSince(): { readonly changed: boolean, readonly deleted: boolean, readonly excerpts: boolean } {
		let changed = false
		let deleted = false
		let excerpts = false
		this.#calls.forEach((call, at) => {
			if (!call.marker || !this.#withheld(call)) {
				return
			}
			for (const read of call.reads.filter((each) => this.#revisions.get(each.resourceId) !== each.revision)) {
				if (this.#gone.has(read.resourceId)) {
					deleted = true
				} else if (!this.#calls.slice(at + 1).some((later) => later.marker && !this.#withheld(later)
					&& later.reads.some((again) => again.resourceId === read.resourceId))) {
					if (read.revision === '') {
						excerpts = true
					} else {
						changed = true
					}
				}
			}
		})
		return { changed, deleted, excerpts }
	}

	#withheld(call: FileCall): boolean {
		return !call.open && call.turn !== this.turn && call.reads.some((read) => this.#revisions.get(read.resourceId) !== read.revision)
	}

	assertProcessing(policy: ScopePolicy): void {
		for (const classes of this.#classes.values()) {
			for (const source of classes) {
				if (source === 'unknown' || !policy.sourceClasses.includes(source)
					|| (source === 'protected' && policy.downstreamPolicy !== 'configured')) { throw new ScopeViolation('processing_forbidden', 'Earlier conversation content is outside the current processing policy. Start a new conversation.') }
			}
		}
	}

	assertMovement(policy: ScopePolicy, audience: DestinationAudience): void {
		if (this.#gone.size > 0 && audience !== 'private') {
			throw new ScopeViolation('movement_forbidden', MOVEMENT_GONE)
		}
		for (const classes of this.#classes.values()) {
			for (const source of classes) {
				if (source === 'unknown' || !policy.movements.some((rule) => rule.source === source && rule.destination === audience)) {
					throw new ScopeViolation('movement_forbidden', 'Earlier conversation content cannot be copied to this destination audience.')
				}
			}
		}
	}

	/** Mail or Talk: every file this chat read must be allowed into that audience (communicationAllows). */
	assertCommunication(policy: ScopePolicy, audience: DestinationAudience): void {
		if (this.#gone.size > 0) {
			throw new ScopeViolation('movement_forbidden', MOVEMENT_GONE)
		}
		for (const classes of this.#classes.values()) {
			for (const source of classes) {
				if (!communicationAllows(policy, source, audience)) {
					throw new ScopeViolation('movement_forbidden', MOVEMENT_PROTECTED)
				}
			}
		}
	}

	clear(): void {
		this.#classes.clear()
		this.#shareSources.clear()
		this.#reads.clear()
		this.#revisions.clear()
		this.#calls.length = 0
		this.#gone.clear()
	}
}
