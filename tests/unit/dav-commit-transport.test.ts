import { afterEach, describe, expect, it, vi } from 'vitest'
import axios from '@nextcloud/axios'
import { NextcloudFiles } from '../../src/integrations/nextcloud/files.ts'
import type { Identity } from '../../src/integrations/nextcloud/types.ts'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => path, generateRemoteUrl: () => '/remote.php/dav' }))
vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'native-csrf-token' }))
vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

describe('the commit of a marked entry carries the person\'s short cloud token, as a file write does', () => {
	const identity: Identity = { userId: 'alice', binding: 'native-session', serverUrl: 'https://faden.test', agent: 'agent', enabled: true, development: false, fileProvenanceEnabled: true }
	afterEach(() => { vi.unstubAllGlobals(); vi.clearAllMocks() })

	it.each(['calendar', 'tasks', 'contacts'] as const)('%s commit: same-origin, CSRF, the token only in a header', async (provider) => {
		vi.mocked(axios.get).mockResolvedValue({ data: identity })
		const files = new NextcloudFiles(identity)
		files.setCloudIdentity(vi.fn(async () => 'synthetic-ephemeral-device-token'))
		const fetcher = vi.fn(async () => new Response(JSON.stringify({ status: 'saved', outcome: 'verified', target: 't', recordId: 'rec-1' }), { status: 200 }))
		vi.stubGlobal('fetch', fetcher)
		const commit = provider === 'calendar' ? files.nativeProviders.calendarCommit : provider === 'tasks' ? files.nativeProviders.tasksCommit! : files.nativeProviders.contactsCommit!
		expect(await commit('a'.repeat(48), new AbortController().signal)).toMatchObject({ recordId: 'rec-1' })
		expect(fetcher).toHaveBeenCalledWith(`/apps/fadenstack_agent/providers/${provider}/${'a'.repeat(48)}/commit`, expect.objectContaining({
			credentials: 'same-origin', redirect: 'error',
			headers: expect.objectContaining({ 'X-Fadenstack-Agent-Token': 'synthetic-ephemeral-device-token', requesttoken: 'native-csrf-token' }),
		}))
		expect(axios.post).not.toHaveBeenCalled()
	})

	it('reads and proposals keep the ordinary session request without a token', async () => {
		vi.mocked(axios.get).mockResolvedValue({ data: identity })
		vi.mocked(axios.post).mockResolvedValue({ data: { events: [], complete: true, withheld: 0, range: { start: 's', end: 'e' } } })
		const files = new NextcloudFiles(identity)
		const fetcher = vi.fn()
		vi.stubGlobal('fetch', fetcher)
		await files.nativeProviders.calendarEvents('work', new AbortController().signal)
		expect(axios.post).toHaveBeenCalledWith('/apps/fadenstack_agent/providers/calendar/events', { collectionId: 'work' }, expect.anything())
		expect(fetcher).not.toHaveBeenCalled()
	})
})
