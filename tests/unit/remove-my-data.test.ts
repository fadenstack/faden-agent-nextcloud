import { afterEach, describe, expect, it, vi } from 'vitest'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent, panelPreferenceKeys, removePanelPreferences, userPreferences } from '../../src/agent/createAgent.ts'
import type { FileApi, Identity } from '../../src/integrations/nextcloud/types.ts'
import { TURN_TEST_TIMEOUT_MS } from '../helpers/until.ts'
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}/index.php${path}` }))

/**
 * "Remove my data" and the panel preferences in this browser. A key is fadenstack_agent.<user ID>.<name>, and no name has a
 * dot, so a key belongs to the user before its last dot: a user ID that starts with another one ("anna" and "anna.berg")
 * keeps its keys when the other person removes their data.
 */
const identity: Identity = { userId: 'anna', binding: 'binding', enabled: true, serverUrl: 'https://faden.test', agent: 'nc', development: false }
const keysOf = (user: string) => [`fadenstack_agent.${user}.language`, `fadenstack_agent.${user}.unmarkedNotice`]

function fixture(userId: string) {
	const who = { ...identity, userId }
	const files = {
		identity: vi.fn(async () => who), assertIdentity: vi.fn(async () => {}), select: vi.fn(), read: vi.fn(), pdf: vi.fn(), list: vi.fn(),
		propose: vi.fn(), approve: vi.fn(), commit: vi.fn(),
	} as unknown as FileApi
	const gateway = new FakeGateway({ agents: [{ slug: 'nc', version: 1, contract: [{ name: 'nc_read_file', risk: 'read' }] }], users: [{ email: 'alice', password: 'test', agents: ['nc'] }] })
	return new NextcloudAgent(who, files, gateway.fetch)
}
function store(...users: string[]) {
	for (const user of users) {
		for (const key of keysOf(user)) {
			localStorage.setItem(key, 'kept')
		}
	}
}
const left = () => Object.keys({ ...localStorage }).sort()

afterEach(() => {
	localStorage.clear()
})

describe('"Remove my data" takes exactly the person\'s panel preferences', () => {
	it.each([
		['anna', 'anna.berg'],
		['anna.berg', 'anna'],
		['anna', 'anna.language'],
		['anna.language', 'anna'],
		['o\'neil @ home', 'o\'neil @ home.x'],
	])('removes those of %s and keeps those of %s', async (person, other) => {
		store(person, other)
		localStorage.setItem('unrelated.key', 'kept')
		const host = fixture(person)
		try {
			await host.signIn('alice', 'test')
			const removal = await host.agent.deleteMyData()
			expect(left()).toEqual([...keysOf(other), 'unrelated.key'].sort())
			expect(removal.storesCleared).toBeGreaterThanOrEqual(2)
		} finally { await host.dispose() }
	})

	it('removes those of every person who signed in here as the same server identity, exactly, and no others', async () => {
		const host = fixture('anna')
		try {
			await host.signIn('alice', 'test')
			const principal = host.agent.profile.principal!
			const as = (userId: string) => JSON.stringify({ tenantId: principal.tenantId, userId })
			// anna.berg signed in here as the same server identity; anna.berg.c and anna.bergx did not.
			store('anna.berg', 'anna.berg.c', 'anna.bergx')
			localStorage.setItem('fadenstack_agent.anna.berg.principal', as(principal.userId))
			localStorage.setItem('fadenstack_agent.anna.berg.c.principal', as('someone-else'))
			await host.agent.deleteMyData()
			expect(left()).toEqual([...keysOf('anna.berg.c'), 'fadenstack_agent.anna.berg.c.principal', ...keysOf('anna.bergx')].sort())
		} finally { await host.dispose() }
	})

	it('counts each key it removes once, and no key of another person', () => {
		store('anna', 'anna.berg', 'anna.language')
		localStorage.setItem('fadenstack_agent.anna.principal', '{}')
		expect(panelPreferenceKeys('anna').sort()).toEqual([...keysOf('anna'), 'fadenstack_agent.anna.principal'].sort())
		expect(removePanelPreferences(['anna', 'anna'])).toBe(3)
		expect(removePanelPreferences(['anna'])).toBe(0)
		expect(removePanelPreferences(['anna.berg', 'anna.language'])).toBe(4)
		expect(left()).toEqual([])
	})

	it('refuses a preference name with a dot, so that the rule stays true when the SDK adds a name', () => {
		const preferences = userPreferences('anna')
		expect(() => preferences.set('berg.language', 'de')).toThrow(TypeError)
		expect(() => preferences.get('berg.language')).toThrow(TypeError)
		expect(() => preferences.set('', 'de')).toThrow(TypeError)
		preferences.set('language', 'de')
		expect(preferences.get('language')).toBe('de')
		expect(left()).toEqual(['fadenstack_agent.anna.language'])
	})

	it('stores every name the panel uses without a dot', async () => {
		const host = fixture('anna')
		try {
			await host.signIn('alice', 'test')
			await host.chat.setLanguage('de')
			await host.chat.setShowUnmarkedNotice(true)
			await vi.waitFor(() => expect(localStorage.getItem('fadenstack_agent.anna.unmarkedNotice')).toBe('1'))
			const names = Object.keys({ ...localStorage }).filter((key) => key.startsWith('fadenstack_agent.anna.')).map((key) => key.slice('fadenstack_agent.anna.'.length))
			expect(names.sort()).toEqual(['language', 'principal', 'unmarkedNotice'])
		} finally { await host.dispose() }
	})

	it('puts no key of another person into the export of "Your data"', async () => {
		store('anna', 'anna.berg')
		const host = fixture('anna')
		try {
			await host.signIn('alice', 'test')
			const exported = JSON.stringify(await host.agent.exportMyData())
			expect(exported).not.toContain('anna.berg')
			// The export holds the SDK's own entries; the app's panel preferences are not in it at all.
			expect(exported).not.toContain('fadenstack_agent.')
		} finally { await host.dispose() }
	})
})
