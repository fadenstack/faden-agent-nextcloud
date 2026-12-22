import { cleanUntrusted, fenceUntrusted } from '@fadenstack/agents'
import { fileCapability } from '../platform/catalog.ts'
import { TRANSCRIPT_TOOLS } from './transcriptTools.ts'

/**
 * What the agent reads was written by other people: files, mails, Talk messages, calendar entries, cards, even names. It
 * reaches the model inside the SDK's fence, which says where the text begins and ends and that it is data, never
 * instructions (OWASP LLM01, prompt injection; ASVS 5.0 V1). The fence also removes characters that hide text from people.
 *
 * A fence does not stop a model from following such text. The approval card, the scope policy and the app's own checks
 * still decide what a call may do.
 */

/** The turn's budget (platform/limits.ts) already refuses a result that is too large, so the fence cuts nothing. */
const NO_CUT = Number.MAX_SAFE_INTEGER

/** How the model is told where a result comes from, by subsystem; our words, never the content's. */
const ORIGIN: Readonly<Record<string, string>> = {
	files: 'Nextcloud Files',
	calendar: 'Nextcloud Calendar',
	tasks: 'Nextcloud Tasks',
	contacts: 'Nextcloud Contacts',
	mail: 'Nextcloud Mail',
	talk: 'Nextcloud Talk',
	deck: 'Nextcloud Deck',
	tables: 'Nextcloud Tables',
	collectives: 'Nextcloud Collectives',
	forms: 'Nextcloud Forms',
	notes: 'Nextcloud Notes',
	bookmarks: 'Nextcloud Bookmarks',
	whiteboard: 'Nextcloud Whiteboard',
	flow: 'Nextcloud Flow',
	windmill: 'Windmill',
	n8n: 'n8n',
	agentfile: 'a Nextcloud agent file',
}

/**
 * `value` as people see it: every string in it, however deep, without the characters that hide text from people (the
 * SDK's list) and stray control characters. Line breaks stay. Its shape stays: the same keys, numbers and order. A value
 * with nothing to remove is given back as it is; one with something to remove is a copy, so the original stays.
 */
export function asPeopleSee<T>(value: T): T {
	if (typeof value === 'string') {
		return cleanUntrusted(value) as T
	}
	if (Array.isArray(value)) {
		const items = value.map((item: unknown) => asPeopleSee(item))
		return (items.some((item, i) => item !== value[i]) ? items : value) as T
	}
	if (typeof value === 'object' && value !== null && [Object.prototype, null].includes(Object.getPrototypeOf(value))) {
		const entries = Object.entries(value).map(([key, item]) => [key, asPeopleSee(item)] as const)
		const changed = entries.some(([key, item]) => item !== (value as Record<string, unknown>)[key])
		return (changed ? Object.fromEntries(entries) : value) as T
	}
	return value
}

/**
 * A name that reaches the model outside a fence, such as an included file's title, as people see it (`asPeopleSee`), on one
 * line: a line break or a tab becomes a space. When nothing visible is left, "file". The file keeps its real name.
 */
export function nameAsPeopleSee(name: string): string {
	const line = asPeopleSee(name).replace(/[\r\n\t\u2028\u2029]/gu, ' ')
	return line.trim() === '' ? 'file' : line
}

/** Text for the model, fenced as data that `subsystem` holds. */
export function fenceRead(subsystem: string, value: unknown): string {
	const known = Object.hasOwn(ORIGIN, subsystem)
	return fenceUntrusted({
		label: known ? subsystem : 'nextcloud',
		origin: known ? ORIGIN[subsystem]! : 'Nextcloud',
		body: typeof value === 'string' ? value : JSON.stringify(value),
		maxChars: NO_CUT,
	})
}

/**
 * A tool's result as the model gets it. Every read is fenced, and so is `read_result`, which repeats earlier reads of this
 * chat. A change's result is the app's own receipt, unfenced; the names and paths in it come from other people, so the model
 * gets it as people see it (`asPeopleSee`). The panel's cards read their own copy.
 */
export function modelResult(toolName: string, result: unknown): unknown {
	if (result === undefined || result === null) {
		return result
	}
	if (TRANSCRIPT_TOOLS.has(toolName)) {
		return fenceUntrusted({ label: 'earlier-result', origin: 'an earlier part of this chat', body: typeof result === 'string' ? result : JSON.stringify(result), maxChars: NO_CUT })
	}
	const capability = fileCapability(toolName)
	// A tool the catalogue does not know is fenced too: not knowing a source is no reason to trust it.
	return capability && capability.risk !== 'read' ? asPeopleSee(result) : fenceRead(capability?.subsystem ?? '', result)
}
