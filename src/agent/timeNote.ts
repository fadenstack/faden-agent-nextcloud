import type { ChatMessage, ContentPart } from '@fadenstack/client'

/**
 * One line for the model at each turn: the person's time zone and their local date and time now. The gateway tells the
 * model only today's date in UTC, so "tomorrow at 10" became a guess (plain-20261202-b9e6628; rule of 2 Dec 2026, finding
 * 5). The zone is the person's Nextcloud setting, else the browser's own. It goes with each request, like the rest of the
 * chat. With a Fadenstack server it goes to the organisation's server and its model. With shared AI it goes through this
 * Nextcloud's relay to the administrator's AI service and its model. The app keeps nothing of it.
 */
/** Whether a text part is the time note: the note on changed sources goes right after it (changedSources.ts). */
export function isTimeNote(text: unknown): boolean {
	return typeof text === 'string' && text.startsWith(TIME_NOTE_START)
}

const TIME_NOTE_START = 'The person\'s time zone is '

export function timeNote(zone: string | undefined, now: Date = new Date()): string {
	const tz = validZone(zone) ?? validZone(Intl.DateTimeFormat().resolvedOptions().timeZone) ?? 'UTC'
	const local = new Intl.DateTimeFormat('en-GB', { timeZone: tz, weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZoneName: 'longOffset' }).format(now)
	return `${TIME_NOTE_START}${tz}. Their local date and time now: ${local}. Read and give times in this zone; where a tool takes UTC, convert to UTC first.`
}

/**
 * `messages` with the note as the first text part of the last user message, where the conversation changes anyway. As a
 * system message it went first: for a template that takes one system message, first (Qwen 3.5 and later), the gateway
 * merges every system message into one at the start, so a note that changes each minute changed the start of every
 * prompt and vLLM computed the whole conversation again (the gateway's own note on skills, `_with_skills`: 2.0 s instead
 * of 0.6 s to the first token at 4k tokens of history). Without a user message the messages stay as they are.
 */
export function withTimeNote(messages: readonly ChatMessage[], note: string): ChatMessage[] {
	const copy = [...messages]
	for (let at = copy.length - 1; at >= 0; at--) {
		const message = copy[at]
		if (message.role === 'user') {
			const parts: ContentPart[] = typeof message.content === 'string' ? [{ type: 'text', text: message.content }] : message.content
			copy[at] = { ...message, content: [{ type: 'text', text: note }, ...parts] }
			break
		}
	}
	return copy
}

function validZone(zone: string | undefined): string | undefined {
	if (!zone) {
		return undefined
	}
	try {
		return new Intl.DateTimeFormat('en-GB', { timeZone: zone }).resolvedOptions().timeZone
	} catch {
		return undefined
	}
}
