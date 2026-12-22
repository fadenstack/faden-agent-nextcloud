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
	it('tells the model which offered tool reads what, not to guess an ID, and to read the list before it says nothing exists', () => {
		const rules = ['Never guess an ID or the name of a list. If you do not have it, get it first: call the tool without an ID when that is allowed',
			'If a search finds nothing, read the list without a search before you say that something does not exist.']
		const routed: Record<string, string> = {
			nc_calendar_read: 'an event, meeting or appointment', nc_tasks_read: 'a task or to-do', nc_contacts_find: 'a person\'s contact details', nc_mail_read: 'a mail',
			nc_talk_read: 'a Talk message', nc_notes_read: 'a note', nc_deck_read: 'a board or card', nc_bookmarks_read: 'a bookmark or saved link',
			nc_forms_read: 'a form or its questions', nc_tables_read: 'a table or one of its rows', nc_collectives_read: 'a collective or wiki page',
		}
		const file = 'a document, contract, PDF or any other file: nc_read_file'
		for (const [tool, what] of Object.entries(routed)) {
			const instructions = sharedAiInstructions(['nc_read_file', tool])
			expect(instructions, tool).toContain(`Choose the tool by where the thing is kept: ${file}; ${what}: ${tool}. Never guess`)
			expect(instructions, tool).not.toContain('Search the files only for documents')
			for (const rule of rules) expect(instructions, tool).toContain(rule)
			expect(instructions.indexOf('Choose the tool'), tool).toBeGreaterThan(instructions.indexOf('In this chat you can read files and '))
			expect(instructions.indexOf('Choose the tool'), tool).toBeLessThan(instructions.indexOf('Use resource IDs from authorized results'))
		}
		expect(sharedAiInstructions(['nc_calendar_list', 'nc_calendar_read', 'nc_tasks_read'])).toContain('Choose the tool by where the thing is kept: an event, meeting or appointment: '
			+ 'nc_calendar_list, then nc_calendar_read; a task or to-do: nc_calendar_list, then nc_tasks_read. ')
		// How to get an ID names only the tools offered: the calendar list, and Talk's token from the person.
		const calendarList = 'nc_calendar_list gives the calendars and task lists'
		const talk = 'a Talk conversation needs its token, so ask the person to give its link'
		expect(sharedAiInstructions(['nc_read_file', 'nc_deck_read'])).toContain('get it first: call the tool without an ID when that is allowed. If a search')
		expect(sharedAiInstructions(['nc_calendar_list', 'nc_calendar_read', 'nc_talk_read'])).toContain(`get it first: call the tool without an ID when that is allowed; ${calendarList}; ${talk}. If a search`)
		expect(sharedAiInstructions(['nc_calendar_read', 'nc_tasks_read'])).not.toContain('nc_calendar_list')
		expect(sharedAiInstructions(['nc_notes_read', 'nc_mail_read'])).not.toContain('Talk conversation')
		// Files alone: the search first, then the read.
		expect(sharedAiInstructions(['nc_search_files', 'nc_read_file'])).toContain('Choose the tool by where the thing is kept: a document, contract, PDF or any other file: '
			+ 'nc_search_files, then nc_read_file. ')
	})

	it('ends with the call to answer with a tool, when a tool is offered', () => {
		const act = 'Answer with a tool call when you need something from Nextcloud for the person\'s question. Never reply that you will search or look something up: do it now, with the tool.'
		for (const tools of [['nc_search_files', 'nc_read_file'], ['nc_read_file', 'nc_collectives_read'], contract.version.host_tool_contract.map((tool) => tool.name)]) {
			expect(sharedAiInstructions(tools).endsWith(` ${act}`), tools.join()).toBe(true)
		}
		expect(sharedAiInstructions([])).not.toContain(act)
		expect(contract.version.instructions.endsWith(` ${act}`)).toBe(true)
		expect(contract.version.instructions).not.toContain('do not only say that you will')
	})

	it('gives the server\'s agent definition the same tool choice and rules, for all its tools', () => {
		const all = sharedAiInstructions(contract.version.host_tool_contract.filter((tool) => tool.risk === 'read').map((tool) => tool.name))
		const end = 'before you say that something does not exist.'
		const rules = all.slice(all.indexOf('Choose the tool by where the thing is kept: '), all.indexOf(end) + end.length)
		expect(rules).toMatch(/^Choose the tool by where the thing is kept: a document, contract, PDF or any other file: nc_search_files, then nc_read_file; .*nc_collectives_read\. Never guess .* does not exist\.$/)
		expect(contract.version.instructions).toContain(rules)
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
