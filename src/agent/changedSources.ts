import { isTimeNote } from './timeNote.ts'

/**
 * A source that changed since it was read does not lock the chat. Its earlier result is
 * withheld from the model instead, and the model gets this sentence in its place. A fixed sentence of ours, outside any
 * fence: it carries no text of the source.
 */
export const CHANGED_RESULT = '[The source changed since it was read, so its earlier text is left out. Call the tool again if you need it.]'

/** The sentence in place of search excerpts without a version of their own: the search index may be older than the files. */
export const EXCERPT_RESULT = '[These search excerpts are left out here, as the search index may be older than the files. Read a file if you need its text.]'

/** The note on such excerpts, when Files has nothing else to say and its read tool is offered. */
export const EXCERPT_NOTE = '[Note from the app: the search excerpts from Nextcloud Files are left out here. Call nc_read_file before you answer about them.]'

/** The opening line of an SDK fence (`fenceUntrusted`): its kind and the random tag of that one result. */
const FENCE_OPEN = /^<<untrusted-[a-z0-9-]{1,32} [0-9a-f]{16}>>/u

/** The fence opening that names one result: the key a changed result is withheld by, whatever call id the AI service gave. */
export function fenceMarker(result: unknown): string | undefined {
	return typeof result === 'string' ? FENCE_OPEN.exec(result)?.[0] : undefined
}

/** Whether a message's content holds one of the withheld results, whole, cut or as the SDK's preview of it. */
export function holdsWithheld(content: unknown, markers: readonly string[]): boolean {
	if (typeof content === 'string') {
		return markers.some((marker) => content.includes(marker))
	}
	return Array.isArray(content) && content.some((part) => holdsWithheld((part as { text?: unknown })?.text, markers))
}

/**
 * The fenced texts that one of the markers opens, each up to the end of its own fence, as the fixed sentence. A fence
 * without its end (a cut) is replaced up to the end of its attachment block. The marker alone, in the person's own words,
 * stays as it is.
 */
function withoutFenced(text: string, markers: readonly string[], excerpts: readonly string[]): string {
	let out = text
	for (const marker of markers) {
		const sentence = excerpts.includes(marker) ? EXCERPT_RESULT : CHANGED_RESULT
		const close = `<<end ${marker.slice(2)}`
		let start = out.indexOf(marker)
		while (start !== -1) {
			const end = out.indexOf(close, start)
			const block = out.indexOf('\n</attachment>', start)
			const stop = end !== -1 ? end + close.length : block
			if (stop === -1) {
				start = out.indexOf(marker, start + marker.length)
				continue
			}
			out = out.slice(0, start) + sentence + out.slice(stop)
			start = out.indexOf(marker, start + sentence.length)
		}
	}
	return out
}

/**
 * The model request with every withheld result replaced. It runs at the last point before the request leaves, after the
 * sources were authorized again. The fence's random tag names the result, so a repeated call id, a cut or a preview of
 * an older result change nothing. A tool message is replaced whole. In a person's message only the fenced text of a
 * file they included is replaced: their own words stay. `excerpts`: the markers of search excerpts without a version of
 * their own, which get their own sentence.
 */
export function withoutChanged(body: unknown, markers: readonly string[], excerpts: readonly string[] = []): unknown {
	if (!markers.length || typeof body !== 'string') {
		return body
	}
	const request = JSON.parse(body) as { messages?: { role?: unknown, content?: unknown }[] }
	let replaced = false
	for (const message of request.messages ?? []) {
		if (!holdsWithheld(message.content, markers)) {
			continue
		}
		if (message.role === 'tool') {
			const changed = markers.filter((marker) => !excerpts.includes(marker))
			message.content = holdsWithheld(message.content, changed) ? CHANGED_RESULT : EXCERPT_RESULT
			replaced = true
		} else if (message.role === 'user' && typeof message.content === 'string') {
			const content = withoutFenced(message.content, markers, excerpts)
			replaced ||= content !== message.content
			message.content = content
		} else if (message.role === 'user' && Array.isArray(message.content)) {
			for (const part of message.content as { text?: unknown }[]) {
				if (typeof part?.text === 'string') {
					const text = withoutFenced(part.text, markers, excerpts)
					replaced ||= text !== part.text
					part.text = text
				}
			}
		}
	}
	return replaced ? JSON.stringify(request) : body
}

/** The apps a note names, in this order: fixed words of ours, never a name, path or text of a source. */
const APPS: Readonly<Record<string, string>> = {
	files: 'Nextcloud Files',
	talk: 'Nextcloud Talk',
	mail: 'Nextcloud Mail',
	calendar: 'Nextcloud Calendar',
	tasks: 'Nextcloud Tasks',
	contacts: 'Nextcloud Contacts',
	deck: 'Nextcloud Deck',
	tables: 'Nextcloud Tables',
	notes: 'Nextcloud Notes',
	bookmarks: 'Nextcloud Bookmarks',
	forms: 'Nextcloud Forms',
	collectives: 'Nextcloud Collectives',
	whiteboard: 'Nextcloud Whiteboard',
	flow: 'Nextcloud Flow',
	windmill: 'Windmill',
	n8n: 'n8n',
	agentfile: 'Nextcloud agent files',
}

/** The tool that reads an app again. */
export function readTool(subsystem: string): string {
	return subsystem === 'files' ? 'nc_read_file' : `nc_${subsystem}_read`
}

function listed(items: readonly string[]): string {
	return items.length < 2 ? items.join('') : `${items.slice(0, -1).join(', ')} and ${items.at(-1)}`
}

/**
 * The note for the model on what changed since it read it, or undefined when there is nothing to say. `changed` names
 * the apps whose withheld text was not read again since; an app whose read tool this request does not offer is left
 * out. A deleted file is said to be deleted, and the note does not ask to read it again. `excerpts`: search excerpts of
 * Files without a version of their own are left out; they get their own note, unless Files changed and is named anyway.
 */
export function changedNote(changed: readonly string[], deleted: boolean, offered: (tool: string) => boolean, excerpts = false): string | undefined {
	const apps = Object.keys(APPS).filter((subsystem) => changed.includes(subsystem) && offered(readTool(subsystem)))
	const excerptNote = excerpts && !apps.includes('files') && offered(readTool('files')) ? EXCERPT_NOTE : undefined
	if (!apps.length && !deleted) {
		return excerptNote
	}
	const what = [
		...(deleted ? ['a file you read in Nextcloud Files was deleted'] : []),
		...(apps.length ? [`something you read in ${listed(apps.map((subsystem) => APPS[subsystem]!))} has changed since`] : []),
	]
	const call = apps.length ? ` Call ${listed(apps.map(readTool))} again before you answer about it.` : ''
	const note = `[Note from the app: ${what.join(', and ')}. What you said about ${what.length > 1 ? 'them' : 'it'} earlier may be out of date.${call}]`
	return excerptNote ? `${note} ${excerptNote}` : note
}

/**
 * The model request with the note at the front of the current question, right after the time note (timeNote.ts). Only
 * the request carries it: the chat the person sees stays as it is. The tools the request offers decide which apps the
 * note names.
 */
export function withChangedNote(body: unknown, changed: readonly string[], deleted: boolean, excerpts = false): unknown {
	if ((!changed.length && !deleted && !excerpts) || typeof body !== 'string') {
		return body
	}
	const request = JSON.parse(body) as { messages?: { role?: unknown, content?: unknown }[], tools?: { function?: { name?: unknown } }[] }
	const offered = new Set((request.tools ?? []).map((tool) => tool?.function?.name))
	const note = changedNote(changed, deleted, (tool) => offered.has(tool), excerpts)
	const question = [...request.messages ?? []].reverse().find((message) => message.role === 'user')
	if (!note || !question) {
		return body
	}
	const parts = typeof question.content === 'string' ? [{ type: 'text', text: question.content }] : Array.isArray(question.content) ? [...question.content as { text?: unknown }[]] : undefined
	if (!parts) {
		return body
	}
	parts.splice(isTimeNote(parts[0]?.text) ? 1 : 0, 0, { type: 'text', text: note })
	question.content = parts
	return JSON.stringify(request)
}
