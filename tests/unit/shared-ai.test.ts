import { readFileSync, writeFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import { EndpointDialect, endpointRequest } from '@fadenstack/client'
import { sharedAiInstructions } from '../../src/agent/sharedAi.ts'
import contract from '../../contracts/nextcloud-agent.json'

// Shared AI's PHP relay passes a chat body only when every top-level field is one the SDK sends (lib/SharedAi/RequestBody.php).
// These requests come from the SDK's own builder for every dialect; tests/unit/SharedAiRequestBodyTest.php sends each one
// through the relay's check. Run with UPDATE_SHARED_AI_FIXTURE=1 after an SDK update to write the file again.
const root = resolve(process.cwd())
const fixture = resolve(root, 'tests/fixtures/shared-ai/requests.json')
const php = (file: string) => readFileSync(resolve(root, file), 'utf8')
const phpList = (source: string, name: string): string[] => {
	const match = source.match(new RegExp(String.raw`const ${name} = \[([^\]]*)\]`))
	expect(match, name).not.toBeNull()
	return [...match![1]!.matchAll(/'([^']+)'/g)].map((m) => m[1]!)
}

const tool = { name: 'nc_read_file', description: 'Reads a file.', parameters: { type: 'object', properties: { resource_id: { type: 'string' } }, required: ['resource_id'] } }
const messages = [
	{ role: 'user', content: 'Summarise the report.', name: 'Person' },
	{ role: 'assistant', content: '', tool_calls: [{ id: 'call_1', type: 'function', function: { name: 'nc_read_file', arguments: '{"resource_id":"nextcloud:files:12"}' } }] },
	{ role: 'tool', tool_call_id: 'call_1', content: 'The report says 3 %.' },
	{ role: 'user', content: [{ type: 'text', text: 'And this picture?' }, { type: 'image_url', image_url: { url: 'data:image/png;base64,iVBORw0KGgo=' } }] },
]
const cases: Record<string, Record<string, unknown>> = {
	plain: {},
	full: { instructions: 'Answer in English.', temperature: 0.2, topP: 0.9, maxTokens: 512, seed: 7, stop: ['END'], reasoningEffort: 'low',
		tools: [tool], toolChoice: 'auto', extra: { top_k: 40, min_p: 0.05, repetition_penalty: 1.1, parallel_tool_calls: false, user: 'dropped' } },
	thinkingOff: { reasoningEffort: 'none', toolChoice: { name: 'nc_read_file' }, tools: [tool] },
	thinkingHighest: { reasoningEffort: 'xhigh' },
	schema: { responseFormat: { type: 'json_schema', name: 'answer', schema: {} } },
	jsonObject: { responseFormat: { type: 'json_object' }, temperature: 0 },
	unread: { unread: true, maxTokens: 64 },
	gatewayOnly: { sessionId: 'never-sent', skills: ['never-sent'] },
}

function build(): { dialect: string, case: string, stream: boolean, body: Record<string, unknown> }[] {
	const out = []
	for (const dialect of [...EndpointDialect.all, { ...EndpointDialect.vllm, name: 'vllm-thinks-when-off', thinksWhenOff: true }]) {
		for (const [name, options] of Object.entries(cases)) {
			for (const stream of [true, false]) {
				out.push({ dialect: dialect.name, case: name, stream, body: endpointRequest(messages as never, options as never, 'browser-model', stream, dialect) })
			}
		}
	}
	return out
}

describe('shared AI relay matches the SDK', () => {
	it('keeps the request fixture current with the SDK builder', () => {
		const requests = JSON.parse(JSON.stringify(build()))
		if (process.env.UPDATE_SHARED_AI_FIXTURE === '1') {
			writeFileSync(fixture, '[\n' + requests.map((request: unknown) => JSON.stringify(request)).join(',\n') + '\n]\n')
		}
		expect(JSON.parse(readFileSync(fixture, 'utf8'))).toEqual(requests)
	})

	it('passes exactly the top-level fields the SDK sends in some dialect', () => {
		const sent = new Set(build().flatMap((request) => Object.keys(request.body)))
		expect([...sent].sort()).toEqual(phpList(php('lib/SharedAi/RequestBody.php'), 'FIELDS').sort())
	})

	it('offers every SDK dialect as a server kind, and no other', () => {
		expect(phpList(php('lib/SharedAi/Settings.php'), 'KINDS')).toEqual(EndpointDialect.all.map((dialect) => dialect.name))
	})

	it('offers only the contract read tools', () => {
		const contract = JSON.parse(php('contracts/nextcloud-agent.json')) as { version: { host_tool_contract: { name: string, risk: string }[] } }
		const reads = contract.version.host_tool_contract.filter((entry) => entry.risk === 'read').map((entry) => entry.name)
		expect(phpList(php('lib/SharedAi/Settings.php'), 'READ_TOOLS').sort()).toEqual(reads.sort())
	})
})

describe('shared AI instructions name an app only when its tool is offered', () => {
	it('tells the model to list first when one of the six read-only apps is offered, in the contract\'s words', () => {
		const line = 'Call the tool without an ID first; it lists what the person has, with the IDs.'
		for (const tool of ['nc_notes_read', 'nc_deck_read', 'nc_bookmarks_read', 'nc_forms_read', 'nc_tables_read', 'nc_collectives_read']) {
			expect(sharedAiInstructions(['nc_read_file', tool]), tool).toContain(line)
		}
		expect(sharedAiInstructions(['nc_read_file', 'nc_mail_read', 'nc_calendar_read'])).not.toContain(line)
		expect(contract.version.instructions).toContain(line)
	})

	it('names notes with the Notes read tool, and not without it', () => {
		expect(sharedAiInstructions(['nc_read_file', 'nc_notes_read'])).toContain('In this chat you can read files and notes.')
		expect(sharedAiInstructions(['nc_read_file'])).not.toMatch(/notes/i)
	})

	it('names Collectives pages with the Collectives read tool, and not without it', () => {
		expect(sharedAiInstructions(['nc_read_file', 'nc_collectives_read'])).toContain('In this chat you can read files and Collectives pages.')
		expect(sharedAiInstructions(['nc_read_file'])).not.toMatch(/collective/i)
	})

	it('names tables with the Tables read tool, and not without it', () => {
		expect(sharedAiInstructions(['nc_read_file', 'nc_tables_read'])).toContain('In this chat you can read files and tables.')
		expect(sharedAiInstructions(['nc_read_file'])).not.toMatch(/\btables?\b/i)
	})

	it('names forms with the Forms read tool, and not without it', () => {
		expect(sharedAiInstructions(['nc_read_file', 'nc_forms_read'])).toContain('In this chat you can read files and forms.')
		expect(sharedAiInstructions(['nc_read_file'])).not.toMatch(/form/i)
	})

	it('names bookmarks with the Bookmarks read tool, and not without it', () => {
		expect(sharedAiInstructions(['nc_read_file', 'nc_bookmarks_read'])).toContain('In this chat you can read files and bookmarks.')
		expect(sharedAiInstructions(['nc_read_file'])).not.toMatch(/bookmark/i)
	})

	it('names Deck boards with the Deck read tool, and not without it', () => {
		expect(sharedAiInstructions(['nc_read_file', 'nc_deck_read'])).toContain('In this chat you can read files and Deck boards.')
		expect(sharedAiInstructions(['nc_read_file', 'nc_notes_read', 'nc_deck_read'])).toContain('In this chat you can read files, notes and Deck boards.')
		expect(sharedAiInstructions(['nc_read_file'])).not.toMatch(/deck/i)
	})
})
