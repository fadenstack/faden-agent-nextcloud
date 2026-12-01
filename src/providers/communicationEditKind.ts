/**
 * The edit kind of a Mail draft or Talk message the agent writes, decided on the device as the SDK's provenance
 * pipeline decides it, with the SDK's own classifier. The server applies the AI line and marks for that kind; the
 * text the person dictated stays on the device (`original` is never sent).
 */
import { DEFAULT_EXEMPT_EDIT_KINDS, EDIT_KINDS, isEditKind } from '@fadenstack/client'
import type { EditKind } from '@fadenstack/client'
import { similarityClassifier, suggestEditKind } from '@fadenstack/provenance'
import { standsInOwnMessage } from '../integrations/nextcloud/caldav.ts'

/** The tools that write a message's text, and the argument that holds it. */
const TEXT_ARGUMENT: Readonly<Record<string, string>> = { nc_mail_save_draft: 'body', nc_talk_send_message: 'message' }
const MAX_ORIGINAL = 65536

export interface CommunicationEdit {
	readonly editKind: EditKind
	/** Translated, corrected, formatted and extracted text gets no AI marks (Talk still gets the line). */
	readonly exempt: boolean
	/** Why the classifier changed the declared kind, kept on the device. */
	readonly reason?: string
}

/**
 * The kind the model declared (`generated` when it declared none); for `rewritten` and `corrected` with the text it
 * revises (`original`: the person's own words or the earlier draft), the SDK's similarity classifier decides between a
 * small change (`corrected`, exempt) and a rewrite. A correction that names no original is marked as `rewritten`:
 * when in doubt, mark.
 *
 * An exempt kind (translated, corrected, formatted, extracted) stands only on the person's own words, never on the
 * model's say alone: the text it revises (`original`) stands in the person's message of this turn, and the result stays
 * close to it (the SDK's suggestEditKind finds a small change; a translation keeps a comparable length). Text the person
 * dictated outright stands in their message itself. Anything else is marked as `rewritten`.
 */
export async function communicationEdit(toolName: string, args: Readonly<Record<string, unknown>>, personText?: string): Promise<CommunicationEdit> {
	const argument = TEXT_ARGUMENT[toolName]
	if (!argument) {
		throw new Error('This tool writes no message text.')
	}
	const declared = args.edit_kind ?? 'generated'
	if (!isEditKind(declared)) {
		throw new Error(`edit_kind must be one of: ${EDIT_KINDS.join(', ')}.`)
	}
	const content = args[argument]
	if (typeof content !== 'string') {
		throw new Error(`${argument} must be text.`)
	}
	if (args.original !== undefined && (typeof args.original !== 'string' || args.original.length > MAX_ORIGINAL)) {
		throw new Error('original must be the text this message revises, at most 65,536 characters.')
	}
	const original = args.original as string | undefined
	const decision = await similarityClassifier().classify({ tool: toolName, declared, mediaType: 'text/plain', content, original })
	const decided = (decision?.kind ?? declared) === 'corrected' && original === undefined ? 'rewritten' : decision?.kind ?? declared
	const editKind = DEFAULT_EXEMPT_EDIT_KINDS.includes(decided) && !ownWords(decided, content, original, personText) ? 'rewritten' : decided
	const reason = editKind !== decided ? "An exempt kind needs the person's own words in this turn; marked as rewritten." : decision?.reason
	return { editKind, exempt: DEFAULT_EXEMPT_EDIT_KINDS.includes(editKind), ...(reason ? { reason } : {}) }
}

/** The person's own words behind an exempt kind: see communicationEdit. */
function ownWords(kind: EditKind, content: string, original: string | undefined, personText: string | undefined): boolean {
	if (original === undefined) {
		return kind === 'extracted' && standsInOwnMessage(content, personText)
	}
	if (!standsInOwnMessage(original, personText)) {
		return false
	}
	if (kind === 'translated') {
		const ratio = content.trim().length / Math.max(1, original.trim().length)
		return ratio >= 0.5 && ratio <= 2
	}
	return content.trim() === original.trim() || suggestEditKind(original, content) === 'corrected'
}

/** The arguments the server gets: the decided `editKind` for a tool that writes text, never `edit_kind` or `original`. */
export async function communicationArguments(toolName: string, args: Readonly<Record<string, unknown>>, personText?: string): Promise<Record<string, unknown>> {
	const rest = Object.fromEntries(Object.entries(args).filter(([key]) => key !== 'edit_kind' && key !== 'original'))
	return TEXT_ARGUMENT[toolName] ? { ...rest, editKind: (await communicationEdit(toolName, args, personText)).editKind } : rest
}
