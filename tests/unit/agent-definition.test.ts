import { describe, expect, it } from 'vitest'
import definition from '../../contracts/nextcloud-assistant.json'
import {
	CALENDAR_CAPABILITIES, CONTACTS_CAPABILITIES, EXTENDED_FILE_CAPABILITIES, FILE_CAPABILITIES, HISTORY_CAPABILITIES,
	MAIL_CAPABILITIES, TALK_CAPABILITIES, TASKS_CAPABILITIES,
} from '../../src/platform/catalog.ts'
import { APP_UI } from '../../src/agent/appUi.ts'

// The agent definition an administrator creates on the Fadenstack server: its contract must allow every tool this
// release can offer (a published contract that omits a tool hides it), and no development-only app's tool.
const released = [
	...FILE_CAPABILITIES, ...HISTORY_CAPABILITIES, ...EXTENDED_FILE_CAPABILITIES.filter((tool) => tool.risk === 'read'),
	...CALENDAR_CAPABILITIES, ...TASKS_CAPABILITIES, ...CONTACTS_CAPABILITIES, ...MAIL_CAPABILITIES, ...TALK_CAPABILITIES,
]
const contract = definition.version.host_tool_contract as { name: string, risk: string, approval?: string }[]

describe('contracts/nextcloud-assistant.json', () => {
	it('allows exactly the released tools', () => {
		expect(contract.map((tool) => tool.name).sort()).toEqual(released.map((tool) => tool.name).sort())
	})

	it('classes every change and every message as destructive, always approved one by one', () => {
		for (const tool of released) {
			const entry = contract.find((item) => item.name === tool.name)!
			expect(entry.risk, tool.name).toBe(tool.risk === 'read' ? 'read' : 'destructive')
			expect(entry.approval, tool.name).toBe(tool.risk === 'read' ? undefined : 'always')
		}
		for (const name of ['nc_mail_send_draft', 'nc_talk_send_message', 'nc_mail_save_draft', 'nc_calendar_delete']) {
			expect(contract.find((tool) => tool.name === name)).toEqual({ name, risk: 'destructive', approval: 'always' })
		}
	})

	it('names no model, turns the device\'s own tools off, and greets as the app does', () => {
		expect(definition.version).not.toHaveProperty('model_alias')
		expect(definition.version.local_mcp_mode).toBe('disable')
		expect(definition.version.local_skills_mode).toBe('disable')
		expect(definition.version.ui).toEqual(APP_UI)
	})
})
