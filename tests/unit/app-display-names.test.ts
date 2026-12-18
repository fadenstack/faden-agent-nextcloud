import { describe, expect, it, vi } from 'vitest'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import type { FileApi, Identity } from '../../src/integrations/nextcloud/types.ts'
import { TURN_TEST_TIMEOUT_MS } from '../helpers/until.ts'
// These tests run whole agent turns; a turn takes longer on a busy machine (tests/helpers/until.ts).
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => `${location.origin}${path}` }))
vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'test-csrf' }))
vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

// "Your data in this browser" and "Remove my data" name whose data a row is: our product, in the panel's language
// (Compliance, 2 Dec 2026). The records stay under the app's own name, so earlier records keep their key.
describe('the app as the data lists name it', () => {
	it('keeps "Nextcloud Files" as its key and shows "Fadenstack Agent for Nextcloud"', async () => {
		const identity: Identity = { userId: 'alice', binding: 'binding', enabled: true, serverUrl: 'https://faden.test', agent: 'nc', development: false }
		const gateway = new FakeGateway({ agents: [{ slug: 'nc', version: 1, contract: [{ name: 'nc_read_file', risk: 'read' }] }], users: [{ email: 'alice', password: 'test', agents: ['nc'] }] })
		const files = { identity: vi.fn(async () => identity), assertIdentity: vi.fn(async () => {}) } as unknown as FileApi
		const host = new NextcloudAgent(identity, files, gateway.fetch)
		try {
			expect(host.agent.appName).toBe('Nextcloud Files')
			expect(host.agent.appDisplayNames).toEqual({ en: 'Fadenstack Agent for Nextcloud', de: 'Fadenstack Agent für Nextcloud',
				fr: 'Fadenstack Agent for Nextcloud', es: 'Fadenstack Agent for Nextcloud', 'zh-Hans': 'Fadenstack Agent for Nextcloud' })
		} finally {
			await host.dispose()
		}
	})
})
