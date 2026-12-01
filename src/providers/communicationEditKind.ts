/**
 * The edit kind of a Mail draft or Talk message the agent writes, decided on the device as the SDK's provenance
 * pipeline decides it, with the SDK's own classifier. The server applies the AI line and marks for that kind; the
 * text the person dictated stays on the device (`original` is never sent).
 */
import { DEFAULT_EXEMPT_EDIT_KINDS, EDIT_KINDS, isEditKind } from '@fadenstack/client'
import type { EditKind } from '@fadenstack/client'
import { similarityClassifier } from '@fadenstack/provenance'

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
 */
export async function communicationEdit(toolName: string, args: Readonly<Record<string, unknown>>): Promise<CommunicationEdit> {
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
	const editKind = (decision?.kind ?? declared) === 'corrected' && original === undefined ? 'rewritten' : decision?.kind ?? declared
	return { editKind, exempt: DEFAULT_EXEMPT_EDIT_KINDS.includes(editKind), ...(decision?.reason ? { reason: decision.reason } : {}) }
}

/** The arguments the server gets: the decided `editKind` for a tool that writes text, never `edit_kind` or `original`. */
export async function communicationArguments(toolName: string, args: Readonly<Record<string, unknown>>): Promise<Record<string, unknown>> {
	const rest = Object.fromEntries(Object.entries(args).filter(([key]) => key !== 'edit_kind' && key !== 'original'))
	return TEXT_ARGUMENT[toolName] ? { ...rest, editKind: (await communicationEdit(toolName, args)).editKind } : rest
}
