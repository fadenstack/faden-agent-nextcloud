import { describe, expect, it } from 'vitest'
import { changedNote, withChangedNote } from '../../src/agent/changedSources.ts'
import { timeNote } from '../../src/agent/timeNote.ts'

const all = () => true

describe('the note on what changed since the model read it', () => {
	it('one app: the agreed sentence', () => {
		expect(changedNote(['talk'], false, all)).toBe('[Note from the app: something you read in Nextcloud Talk has changed since. What you said about it earlier may be out of date. Call nc_talk_read again before you answer about it.]')
	})

	it('several apps: one sentence with all of them, Files first with nc_read_file', () => {
		expect(changedNote(['talk', 'files', 'calendar'], false, all)).toBe('[Note from the app: something you read in Nextcloud Files, Nextcloud Talk and Nextcloud Calendar has changed since. What you said about it earlier may be out of date. Call nc_read_file, nc_talk_read and nc_calendar_read again before you answer about it.]')
	})

	it('an app whose read tool is not offered is left out', () => {
		expect(changedNote(['files', 'talk'], false, (tool) => tool !== 'nc_talk_read')).toBe('[Note from the app: something you read in Nextcloud Files has changed since. What you said about it earlier may be out of date. Call nc_read_file again before you answer about it.]')
		expect(changedNote(['talk'], false, () => false)).toBeUndefined()
	})

	it('a deleted file: said to be deleted, not to be read again', () => {
		expect(changedNote([], true, all)).toBe('[Note from the app: a file you read in Nextcloud Files was deleted. What you said about it earlier may be out of date.]')
		expect(changedNote(['talk'], true, all)).toBe('[Note from the app: a file you read in Nextcloud Files was deleted, and something you read in Nextcloud Talk has changed since. What you said about them earlier may be out of date. Call nc_talk_read again before you answer about it.]')
	})

	it('an app it does not know, or nothing: no note', () => {
		expect(changedNote(['unknown'], false, all)).toBeUndefined()
		expect(changedNote([], false, all)).toBeUndefined()
	})
})

describe('the note in the model request', () => {
	const tools = [{ type: 'function', function: { name: 'nc_talk_read' } }]
	const body = (content: unknown, offered: unknown[] = tools) => JSON.stringify({ messages: [{ role: 'user', content: 'Earlier' }, { role: 'assistant', content: 'Yes' }, { role: 'user', content }], tools: offered })
	const question = (sent: unknown) => (JSON.parse(String(sent)) as { messages: { content: unknown }[] }).messages.at(-1)!.content

	it('goes right after the time note of the current question', () => {
		const time = timeNote('Europe/Berlin')
		const sent = withChangedNote(body([{ type: 'text', text: time }, { type: 'text', text: 'And now?' }]), ['talk'], false)
		expect(question(sent)).toEqual([{ type: 'text', text: time }, { type: 'text', text: '[Note from the app: something you read in Nextcloud Talk has changed since. What you said about it earlier may be out of date. Call nc_talk_read again before you answer about it.]' }, { type: 'text', text: 'And now?' }])
		expect((JSON.parse(String(sent)) as { messages: { content: unknown }[] }).messages[0]!.content).toBe('Earlier')
	})

	it('goes first when the question has no time note', () => {
		expect(question(withChangedNote(body('And now?'), ['talk'], false))).toEqual([{ type: 'text', text: '[Note from the app: something you read in Nextcloud Talk has changed since. What you said about it earlier may be out of date. Call nc_talk_read again before you answer about it.]' }, { type: 'text', text: 'And now?' }])
	})

	it('names only the tools the request offers', () => {
		const sent = body('And now?', [])
		expect(withChangedNote(sent, ['talk'], false)).toBe(sent)
		expect(JSON.stringify(question(withChangedNote(sent, ['talk'], true)))).toContain('was deleted')
	})
})
