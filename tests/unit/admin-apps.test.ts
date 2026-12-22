import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'
import AdminSettings from '../../src/components/AdminSettings.vue'

/**
 * The administrator's cards for the other Nextcloud apps. An app the agent only reads has no switch to propose changes,
 * and a save never asks for its changes, whatever the page held before.
 */
const { put, states } = vi.hoisted(() => ({ put: vi.fn(), states: {} as Record<string, unknown> }))
vi.mock('@nextcloud/axios', () => ({ default: { put, get: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `/index.php${path}` }))
vi.mock('@nextcloud/initial-state', () => ({ loadState: (_app: string, key: string, fallback?: unknown) => key in states ? states[key] : fallback }))

const app = (enabled: boolean, writesEnabled = false) => ({ enabled, writesEnabled, collections: enabled ? ['personal'] : [], sourceClass: 'standard' })

function mount(apps: Record<string, ReturnType<typeof app>>, readOnly: string[], unsupported: Record<string, unknown> = {}) {
	Object.assign(states, {
		'admin-config': { enabled: true, serverUrl: 'https://faden.example', agent: 'nc', development: false },
		'admin-providers': { apps, policyValid: true, organisationDomains: [], readOnly },
		'admin-unsupported-versions': unsupported,
	})
	const root = document.createElement('div')
	document.body.append(root)
	const view = createApp(AdminSettings)
	view.mount(root)
	return { root, unmount: () => { view.unmount(); root.remove() } }
}

const card = (root: HTMLElement, name: string) => [...root.querySelectorAll('section.fadenstack-app')].find((section) => section.querySelector('h3')?.textContent?.trim() === name) as HTMLElement | undefined

afterEach(() => {
	put.mockReset()
})

describe('the card of an app the agent only reads', () => {
	it('has its name, its read switch and no switch to propose changes', async () => {
		const { root, unmount } = mount({ talk: app(false), notes: app(true, true) }, ['notes'])
		try {
			await nextTick()
			const notes = card(root, 'Notes')
			expect(notes).toBeDefined()
			expect(notes!.textContent).toContain('The agent may read in Notes')
			expect(notes!.textContent).not.toContain('propose changes')
			expect(notes!.querySelector('.fadenstack-app__state')?.textContent?.trim()).toBe('Read only')
			expect(notes!.textContent).toContain('Enter personal for the notes each person sees in Notes, including shared ones.')
			expect(notes!.querySelector('svg path')?.getAttribute('d')).toBeTruthy()
			// An app that may write keeps its switch.
			expect(card(root, 'Talk')!.textContent).toContain('The agent may propose changes in Talk')
		} finally { unmount() }
	})

	it('is saved without changes, whatever the page held', async () => {
		put.mockResolvedValue({ data: { apps: { notes: app(true) }, policyValid: true, organisationDomains: [] } })
		const { root, unmount } = mount({ notes: app(true, true) }, ['notes'])
		try {
			await nextTick()
			const save = [...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Save' && button.closest('.fadenstack-settings--apps'))
			save!.click()
			await vi.waitFor(() => expect(put).toHaveBeenCalled())
			const [url, body] = put.mock.calls[0]! as [string, { apps: Record<string, { writesEnabled: boolean }> }]
			expect(url).toBe('/index.php/apps/fadenstack_agent/config/providers')
			expect(body.apps.notes!.writesEnabled).toBe(false)
		} finally { unmount() }
	})

	it('says when the installed Notes version is not supported, as for Mail and Talk', async () => {
		const { root, unmount } = mount({ notes: app(true) }, ['notes'], { notes: { version: '4.11.0', supported: ['5.0.2', '6.1.0'], laterMinorRead: true } })
		try {
			await nextTick()
			const notes = card(root, 'Notes')!
			expect(notes.querySelector('.fadenstack-app__state')?.textContent?.trim()).toBe('Version not supported')
			expect(notes.querySelector('.fadenstack-app__version')?.textContent).toContain('Notes 4.11.0 is installed, and this release of Fadenstack Agent does not support it.')
			expect(notes.querySelector('.fadenstack-app__version')?.textContent).toContain('Supported versions: 5.0.2–5.0.x, 6.1.0–6.1.x.')
		} finally { unmount() }
	})

	it('has a card for Deck: boards, read only, and the version notice', async () => {
		const { root, unmount } = mount({ notes: app(false), deck: app(true, true) }, ['notes', 'deck'], { deck: { version: '1.15.2', supported: ['1.16.9', '1.17.8', '1.18.7', '1.19.0'], laterMinorRead: false } })
		try {
			await nextTick()
			const deck = card(root, 'Deck')!
			expect(deck.textContent).toContain('The agent may read in Deck')
			expect(deck.textContent).not.toContain('propose changes')
			expect(deck.textContent).toContain('Boards')
			expect(deck.textContent).toContain('Enter personal for the boards each person can open. To narrow it, enter board IDs, separated by commas.')
			expect(deck.querySelector('svg path')?.getAttribute('d')).toBeTruthy()
			expect(deck.querySelector('.fadenstack-app__version')?.textContent).toContain('Deck 1.15.2 is installed')
		} finally { unmount() }
	})

	it('has a card for Collectives: the person\'s collectives or listed IDs, read only, and the version notice', async () => {
		const { root, unmount } = mount({ notes: app(false), collectives: app(true, true) }, ['notes', 'collectives'], { collectives: { version: '4.6.0', supported: ['4.7.1'], laterMinorRead: true } })
		try {
			await nextTick()
			const collectives = card(root, 'Collectives')!
			expect(collectives.textContent).toContain('The agent may read in Collectives')
			expect(collectives.textContent).not.toContain('propose changes')
			expect(collectives.textContent).toContain('Enter personal for the collectives each person is a member of. To narrow it, enter collective IDs, separated by commas.')
			expect(collectives.querySelector('svg path')?.getAttribute('d')).toBeTruthy()
			expect(collectives.querySelector('.fadenstack-app__version')?.textContent).toContain('Collectives 4.6.0 is installed')
		} finally { unmount() }
	})

	it('has a card for Tables: the person\'s tables or listed IDs, read only, and the version notice', async () => {
		const { root, unmount } = mount({ notes: app(false), tables: app(true, true) }, ['notes', 'tables'], { tables: { version: '0.9.0', supported: ['1.0.10', '2.4.0'], laterMinorRead: true } })
		try {
			await nextTick()
			const tables = card(root, 'Tables')!
			expect(tables.textContent).toContain('The agent may read in Tables')
			expect(tables.textContent).not.toContain('propose changes')
			expect(tables.textContent).toContain('Enter personal for the tables each person can open. To narrow it, enter table IDs, separated by commas.')
			expect(tables.querySelector('svg path')?.getAttribute('d')).toBeTruthy()
			expect(tables.querySelector('.fadenstack-app__version')?.textContent).toContain('Tables 0.9.0 is installed')
		} finally { unmount() }
	})

	it('has a card for Forms: the person\'s own and shared forms, read only, and the version notice', async () => {
		const { root, unmount } = mount({ notes: app(false), forms: app(true, true) }, ['notes', 'forms'], { forms: { version: '4.3.0', supported: ['5.3.11'], laterMinorRead: true } })
		try {
			await nextTick()
			const forms = card(root, 'Forms')!
			expect(forms.textContent).toContain('The agent may read in Forms')
			expect(forms.textContent).not.toContain('propose changes')
			expect(forms.textContent).toContain('Enter personal for the forms each person owns and those shared with them.')
			expect(forms.querySelector('svg path')?.getAttribute('d')).toBeTruthy()
			expect(forms.querySelector('.fadenstack-app__version')?.textContent).toContain('Forms 4.3.0 is installed')
		} finally { unmount() }
	})

	it('has a card for Bookmarks: the person\'s own, read only, and the version notice', async () => {
		const { root, unmount } = mount({ notes: app(false), bookmarks: app(true, true) }, ['notes', 'bookmarks'], { bookmarks: { version: '15.4.0', supported: ['16.2.8', '17.0.0'], laterMinorRead: false } })
		try {
			await nextTick()
			const bookmarks = card(root, 'Bookmarks')!
			expect(bookmarks.textContent).toContain('The agent may read in Bookmarks')
			expect(bookmarks.textContent).not.toContain('propose changes')
			expect(bookmarks.textContent).toContain('Enter personal for the bookmarks each person sees in Bookmarks, including those in shared folders.')
			expect(bookmarks.querySelector('svg path')?.getAttribute('d')).toBeTruthy()
			expect(bookmarks.querySelector('.fadenstack-app__version')?.textContent).toContain('Bookmarks 15.4.0 is installed')
		} finally { unmount() }
	})
})
