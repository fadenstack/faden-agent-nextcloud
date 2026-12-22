import { t } from '@nextcloud/l10n'
import { ScopeViolation } from '../platform/limits.ts'
import { requestStatus } from '../integrations/nextcloud/files.ts'

/**
 * Why a source used earlier in a chat stops it. Before a message goes to the model, every earlier source is checked again
 * (createAgent.ts). A change of its content does not stop the chat (changedSources.ts), nor does a deleted file. These do.
 */
export type RefusalReason = 'access' | 'audience' | 'policy' | 'changed' | 'switched'

/** What the person is told: why, and that a new chat helps. A fixed text of the app: nothing from the source or the server. */
export const REFUSAL_TEXT: Readonly<Record<RefusalReason, string>> = {
	get access() { return t('fadenstack_agent', 'A source used earlier in this chat is no longer available to the agent. Start a new chat to go on.') },
	get audience() { return t('fadenstack_agent', 'Who can see a source used earlier in this chat has changed. Start a new chat to go on.') },
	get policy() { return t('fadenstack_agent', 'The rules for the agent changed after this chat began. Start a new chat to go on.') },
	get changed() { return t('fadenstack_agent', 'A source used earlier in this chat changed. Start a new chat to go on.') },
	get switched() { return t('fadenstack_agent', 'The chat changed while your message was on its way. Please send it again.') },
}

/** The earlier source's check stopped the chat. Its message is the text for the person; `cause` keeps the check's own error. */
export class ChatRefusal extends Error {
	constructor(readonly reason: RefusalReason, options?: { cause?: unknown }) {
		super(REFUSAL_TEXT[reason], options)
		this.name = 'ChatRefusal'
	}
}

/**
 * The reason, from where the check of an earlier source stopped. Anything else is not a refusal of a source and keeps its
 * own text: a sign-in that ended (401), a deleted file (410), a network failure, a stop, a limit.
 */
export function refusalReason(error: unknown): RefusalReason | undefined {
	if (error instanceof ScopeViolation) {
		switch (error.code) {
			case 'source_forbidden':
			case 'unknown_reference':
				return 'access'
			case 'audience_changed':
				return 'audience'
			case 'policy_changed':
			case 'processing_forbidden':
			case 'movement_forbidden':
				return 'policy'
			case 'revision_changed':
				return 'changed'
			default:
				return undefined
		}
	}
	// The Files check of the server: 404 says the file is not available to the agent, 403 that it may not be used now.
	// Both read as no longer available, since the server does not say which it was.
	const status = requestStatus(error)
	return status === 403 || status === 404 ? 'access' : undefined
}

/** The check's error as the refusal for the person, or the error itself when it is not a refusal of a source. */
export function asRefusal(error: unknown): unknown {
	if (error instanceof ChatRefusal) {
		return error
	}
	const reason = refusalReason(error)
	return reason ? new ChatRefusal(reason, { cause: error }) : error
}
