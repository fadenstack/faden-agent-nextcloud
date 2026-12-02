/**
 * What the app offers to show in an empty chat: sent in its manifest, so an administrator can take it in on the
 * agent's Apps tab (with the tools) and the panel starts with ready questions instead of an empty page. One
 * suggestion per thing the tools do (the panel shows six); the agent's own version decides what is shown, and
 * `contracts/nextcloud-agent.json` (the agent definition an administrator imports) carries the same words.
 */
/**
 * The app's name in the panel's texts ("Your data in this browser", "Remove my data"), per language: whose data a row is.
 * Our product's name, untranslated except German's "für" (Compliance, 2 Dec 2026: clear and plain, GDPR Art. 12(1)). The
 * app's own `name` stays "Nextcloud Files", the key its records in the browser are kept under (describeApp in createAgent).
 */
export const APP_DISPLAY_NAMES = {
	en: 'Fadenstack Agent for Nextcloud',
	de: 'Fadenstack Agent für Nextcloud',
	fr: 'Fadenstack Agent for Nextcloud',
	es: 'Fadenstack Agent for Nextcloud',
	'zh-Hans': 'Fadenstack Agent for Nextcloud',
} as const

export const APP_UI = {
	greeting: 'I work with your Nextcloud files. Ask me to find a document, check what it says, or write a note.',
	suggestions: [
		// nc_search_files: names and metadata, newest first
		'Find the latest supplier contract',
		// nc_search_files sorted by modification
		'Show my ten most recently changed documents',
		// nc_get_selected_file and nc_read_file
		'Summarize the selected document',
		// nc_search_in_file
		'Search the selected document for "termination"',
		// nc_list_folder
		'What is in the selected folder?',
		// nc_create_text_file, after the approval card
		'Write a summary of the selected document as a new note',
	],
} as const
