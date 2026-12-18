import { describe, expect, it, vi } from 'vitest'
import * as sdkAgents from '@fadenstack/agents'
import { lastToolResults } from '@fadenstack/testing'
import { FakeGateway } from '../helpers/gateway071.ts'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { scopedModelTools, TRANSCRIPT_TOOLS } from '../../src/agent/transcriptTools.ts'
import type { FileApi, Identity } from '../../src/integrations/nextcloud/types.ts'
import type { ScopePolicy } from '../../src/platform/scope.ts'
import { TURN_TEST_TIMEOUT_MS } from '../helpers/until.ts'
// These tests run whole agent turns; a turn takes longer on a busy machine (tests/helpers/until.ts).
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

const tool = (name: string) => ({ name })

describe('the SDK\'s transcript tools under the Nextcloud scope', () => {
	it('keeps read_result and the scope\'s own tools, and narrows every other tool, the SDK\'s other reserved ones included', () => {
		const offered = ['nc_read_file', 'nc_create_text_file', 'read_result', 'find_tool', 'load_skill', 'read_skill_resource', 'run_skill_script', 'web_search'].map(tool)
		expect(scopedModelTools(offered, (name) => name === 'nc_read_file')?.map(t => t.name)).toEqual(['nc_read_file', 'read_result'])
		expect(scopedModelTools(undefined, () => true)).toBeUndefined()
		expect([...TRANSCRIPT_TOOLS]).toEqual(['read_result'])
	})

	// From SDK 0.3.1-rc.4, with the model's window known: the SDK offers read_result. Earlier SDKs have no such tool.
	it.skipIf(!('READ_RESULT_NAME' in sdkAgents))('offers read_result under the server\'s default scope policy and runs it without a scope refusal', async () => {
		const policy: ScopePolicy = {
			version: 'legacy-files-v1', gatewayOrigin: 'https://faden.test', sources: [{ kind: 'user-files' }], destinations: [{ kind: 'user-files' }],
			tools: ['nc_get_file_metadata', 'nc_search_in_file', 'nc_search_content', 'nc_search_files', 'nc_get_selected_file', 'nc_read_file', 'nc_list_folder', 'nc_create_text_file', 'nc_update_text_file'],
			sourceClasses: ['standard'], downstreamPolicy: 'unverified', destinationAudiences: ['private'], movements: [{ source: 'standard', destination: 'private' }],
			developmentLoopback: true,
		}
		let round = 0
		const gateway = new FakeGateway({
			agents: [{ slug: 'nc', version: 1, contextLength: 32768, contract: [{ name: 'nc_read_file', risk: 'read' }, { name: 'nc_list_folder', risk: 'read' }] } as never],
			users: [{ email: 'alice', password: 'test', agents: ['nc'] }],
			model: () => ++round === 1 ? { toolCalls: [{ id: 'back', name: 'read_result', arguments: { id: 'call_none', find: 'penalty' } }] } : { text: 'Done.' },
		})
		const identity: Identity = { userId: 'alice', binding: 'binding', enabled: true, serverUrl: 'https://faden.test', agent: 'nc', development: false, scopePolicy: policy }
		const files = {
			identity: async () => identity,
			assertIdentity: async () => {},
			scopeResource: async (reference: string) => ({ resourceId: reference, revision: 'revision-1', sourceClass: 'standard', audience: 'private', scope: policy.sources[0] }),
		} as unknown as FileApi
		const host = new NextcloudAgent(identity, files, gateway.fetch)
		try {
			await host.signIn('alice', 'test')
			await host.send('What did the first result say about the penalty?')
			expect(gateway.modelCalls[0].tools.map(t => t.name)).toEqual(['nc_read_file', 'nc_list_folder', 'read_result'])
			// The SDK ran it and answered for an id this chat does not have; the scope did not refuse it as unavailable.
			const result = lastToolResults(gateway.modelCalls[1]).get('back') ?? ''
			expect(result).not.toBe('')
			expect(result).not.toMatch(/unavailable in the current scope/i)
		} finally { host.stop(); await host.dispose() }
	})
})
