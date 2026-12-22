import { t } from '@nextcloud/l10n'
import { COLLECTIVES_MUTATIONS, FORMS_MUTATIONS } from '../integrations/nextcloud/collaborativeApps.ts'
import { MAIL_MUTATIONS, TALK_MUTATIONS } from '../integrations/nextcloud/mailTalk.ts'
import { BOOKMARKS_MUTATIONS, NOTES_MUTATIONS } from '../integrations/nextcloud/workflowAgentfile.ts'

interface View {
	/** The app's read tools: the hint shows only when the chat offers one of them. */
	readonly reads: readonly string[]
	readonly read: () => string
	/** The app's write tools: the hint speaks of a change only when the chat offers one of them. */
	readonly writes?: ReadonlySet<string>
	readonly write?: () => string
}

const VIEWS: Readonly<Record<string, View>> = {
	calendar: { reads: ['nc_calendar_read'], read: () => t('fadenstack_agent', 'Calendar view · Ask about an event by name.') },
	tasks: { reads: ['nc_tasks_read'], read: () => t('fadenstack_agent', 'Tasks view · Ask about a task by name.') },
	contacts: { reads: ['nc_contacts_find', 'nc_contacts_read'], read: () => t('fadenstack_agent', 'Contacts view · Ask about a contact by name.') },
	tables: { reads: ['nc_tables_read'], read: () => t('fadenstack_agent', 'Tables view · Ask about a table or a row by its name.') },
	deck: { reads: ['nc_deck_read'], read: () => t('fadenstack_agent', 'Deck view · Ask about a card by name.') },
	mail: {
		reads: ['nc_mail_read'],
		read: () => t('fadenstack_agent', 'Mail view · Ask about a message.'),
		writes: MAIL_MUTATIONS,
		write: () => t('fadenstack_agent', 'Mail view · Read messages or prepare a draft. Sending needs your approval.'),
	},
	spreed: {
		reads: ['nc_talk_read'],
		read: () => t('fadenstack_agent', 'Talk view · Paste the link of the conversation you ask about.'),
		writes: TALK_MUTATIONS,
		write: () => t('fadenstack_agent', 'Talk view · Paste the link of the conversation, to ask about it or to prepare a message.'),
	},
	collectives: {
		reads: ['nc_collectives_read'],
		read: () => t('fadenstack_agent', 'Collectives view · Ask about a page by its title.'),
		writes: COLLECTIVES_MUTATIONS,
		write: () => t('fadenstack_agent', 'Collectives view · Read the page hierarchy or prepare a page change. Body editing stays in the native app.'),
	},
	forms: {
		reads: ['nc_forms_read'],
		read: () => t('fadenstack_agent', 'Forms view · Ask about a form\'s questions. The agent does not read answers.'),
		writes: FORMS_MUTATIONS,
		write: () => t('fadenstack_agent', 'Forms view · Prepare a private form or review a response before submitting it.'),
	},
	notes: {
		reads: ['nc_notes_read'],
		read: () => t('fadenstack_agent', 'Notes view · Ask about a note by its title.'),
		writes: NOTES_MUTATIONS,
		write: () => t('fadenstack_agent', 'Notes view · Read notes or create a new one. Switch native editors to Preview before an automatic refresh.'),
	},
	bookmarks: {
		reads: ['nc_bookmarks_read'],
		read: () => t('fadenstack_agent', 'Bookmarks view · Ask about a saved link by its title.'),
		writes: BOOKMARKS_MUTATIONS,
		write: () => t('fadenstack_agent', 'Bookmarks view · Read saved links or prepare a bookmark. Native URL fetching needs your approval.'),
	},
}

/**
 * The hint above the text field in an app's view: none when the chat does not offer the app's read tool, and a change
 * only when it offers one of the app's write tools. `undefined`: an app without such a hint (the workflow apps).
 */
export function viewHint(app: string | undefined, offered: readonly string[]): string | undefined {
	const view = app === undefined ? undefined : VIEWS[app]
	if (!view) {
		return undefined
	}
	if (!view.reads.some((name) => offered.includes(name))) {
		return ''
	}
	return view.write && [...view.writes ?? []].some((name) => offered.includes(name)) ? view.write() : view.read()
}
