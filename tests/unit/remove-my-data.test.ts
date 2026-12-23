import { afterEach, describe, expect, it, vi } from 'vitest'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent, nextcloudUsersSignedInAs, panelPreferenceKeys, removePanelPreferences, userPreferences } from '../../src/agent/createAgent.ts'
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

	it('with ids this browser gives the person: also finds those recorded before by the server\'s own ids, and no stranger', async () => {
		const host = fixture('anna')
		try {
			await host.signIn('alice', 'test')
			const server = { ...host.agent.profile.principal! }
			// From SDK 0.3.4 on, a person without earlier data in this browser gets ids of this browser; the server's own
			// ids stay readable. A record without them was written before, with the server's own ids.
			const here = { tenantId: server.tenantId, userId: `s.k1.${server.userId}` }
			const profile = host.agent.profile
			vi.spyOn(host.agent, 'profile', 'get').mockReturnValue({ ...profile, principal: here })
			Object.defineProperty(host.agent, 'serverPrincipal', { value: server, configurable: true })
			store('bert', 'carl', 'dora', 'emma', 'fred')
			localStorage.setItem('fadenstack_agent.bert.principal', JSON.stringify(server))
			localStorage.setItem('fadenstack_agent.carl.principal', JSON.stringify({ tenantId: server.tenantId, userId: 'someone-else' }))
			localStorage.setItem('fadenstack_agent.dora.principal', JSON.stringify({ ...here, userId: `s.k2.${server.userId}`, server }))
			localStorage.setItem('fadenstack_agent.emma.principal', JSON.stringify({ ...here, server }))
			localStorage.setItem('fadenstack_agent.fred.principal', JSON.stringify({ ...here, server: { tenantId: server.tenantId, userId: 'someone-else' } }))
			await host.agent.deleteMyData()
			// bert: recorded before, by the server's own ids of the person in use. emma and fred: by the ids of this browser.
			// carl: another person. dora: another browser key, so not the person in use, even with the same server ids.
			expect(left()).toEqual([
				...keysOf('carl'), 'fadenstack_agent.carl.principal', ...keysOf('dora'), 'fadenstack_agent.dora.principal',
			].sort())
		} finally { await host.dispose() }
	})

	it('with the server\'s own ids from the SDK itself: finds the record 0.2.0 wrote with them, and no other person', async () => {
		// 0.2.0 recorded the server's own ids, without `server`. The SDK's own getter gives them here; nothing stands in for it.
		store('anna', 'bert', 'carl')
		localStorage.setItem('fadenstack_agent.bert.principal', JSON.stringify({ tenantId: 'tenant-1', userId: 'user-1' }))
		localStorage.setItem('fadenstack_agent.carl.principal', JSON.stringify({ tenantId: 'tenant-1', userId: 'someone-else' }))
		const host = fixture('anna')
		try {
			await host.signIn('alice', 'test')
			expect(host.agent.profile.principal!.userId).toMatch(/^s\.[0-9a-f]{24}\.user-1$/)
			await host.agent.deleteMyData()
			expect(left()).toEqual([...keysOf('carl'), 'fadenstack_agent.carl.principal'].sort())
		} finally { await host.dispose() }
	})

	it('for a ticked identity: finds a record from before by the server\'s own ids only when its records here agree on them', () => {
		const server = { tenantId: 'acme', userId: 'u-7' }
		const ticked = { tenantId: 'acme', userId: 's.k1.u-7' }
		const record = (user: string, value: object) => localStorage.setItem(`fadenstack_agent.${user}.principal`, JSON.stringify(value))
		record('bert', server)
		record('emma', { ...ticked, server })
		expect(nextcloudUsersSignedInAs(ticked).sort()).toEqual(['bert', 'emma'])
		record('fred', { ...ticked, server: { tenantId: 'acme', userId: 'u-8' } })
		expect(nextcloudUsersSignedInAs(ticked).sort()).toEqual(['emma', 'fred'])
		record('fred', ticked)
		expect(nextcloudUsersSignedInAs(ticked).sort()).toEqual(['emma', 'fred'])
		expect(nextcloudUsersSignedInAs(ticked, server).sort()).toEqual(['bert', 'emma', 'fred'])
	})

	it('records the ids the person signed in with here, and the server\'s own ids when the SDK gives them', async () => {
		const host = fixture('anna')
		try {
			await host.signIn('alice', 'test')
			// This browser's ids (s.<key>.<the server's user id>), and the server's own ids apart, as the SDK gives them.
			const principal = host.agent.profile.principal!
			expect(principal.userId).toMatch(/^s\.[0-9a-f]{24}\.user-1$/)
			expect(JSON.parse(localStorage.getItem('fadenstack_agent.anna.principal')!)).toEqual({
				tenantId: 'tenant-1', userId: principal.userId, server: { tenantId: 'tenant-1', userId: 'user-1' },
			})
		} finally { await host.dispose() }
		const server = { tenantId: 'acme', userId: 'u-7' }
		const later = fixture('anna')
		try {
			const initialize = later.chat.initialize.bind(later.chat)
			vi.spyOn(later.chat, 'initialize').mockImplementation(async () => {
				await initialize()
				Object.defineProperty(later.agent, 'serverPrincipal', { value: server, configurable: true })
			})
			await later.signIn('alice', 'test')
			const principal = later.agent.profile.principal!
			expect(JSON.parse(localStorage.getItem('fadenstack_agent.anna.principal')!)).toEqual({ tenantId: principal.tenantId, userId: principal.userId, server })
		} finally { await later.dispose() }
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
