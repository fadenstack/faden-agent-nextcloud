import type { ChatMessage, ContentPart } from '@fadenstack/client'

/**
 * One line for the model at each turn: the person's time zone, their local date and time now, and the coming days with
 * their weekdays. The gateway tells the
 * model only today's date in UTC, so "tomorrow at 10" became a guess (plain-20261202-b9e6628; rule of 2 Dec 2026, finding
 * 5). The zone is the person's Nextcloud setting, else the browser's own. It goes with each request to the organisation's
 * Fadenstack server and its model, like the rest of the chat; the app keeps nothing of it.
 */
export function timeNote(zone: string | undefined, now: Date = new Date()): string {
	const tz = validZone(zone) ?? validZone(Intl.DateTimeFormat().resolvedOptions().timeZone) ?? 'UTC'
	const local = new Intl.DateTimeFormat('en-GB', { timeZone: tz, weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZoneName: 'longOffset' }).format(now)
	return `The person's time zone is ${tz}. Their local date and time now: ${local}. Read and give times in this zone; where a tool takes UTC, convert to UTC first. `
		+ `The coming days: ${comingDays(tz, now).join(', ')}. For a weekday such as "Friday", take its date from this list.`
}

/**
 * The seven days after the person's local today, each as "Friday 4 December" (with the year when it changes). Derived from
 * the local date only. The 27B took 5 December 2026 for a Friday from the date alone, twice (gate-20261203-b8df65f and
 * rerun-20261202-fa559f0, p04): it knows weekdays of the year before better than the date's own.
 */
export function comingDays(tz: string, now: Date, count = 7): string[] {
	const parts = Object.fromEntries(new Intl.DateTimeFormat('en-GB', { timeZone: tz, year: 'numeric', month: 'numeric', day: 'numeric' }).formatToParts(now).map((part) => [part.type, part.value]))
	const [year, month, day] = [Number(parts.year), Number(parts.month), Number(parts.day)]
	const name = (date: Date, option: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat('en-GB', { timeZone: 'UTC', ...option }).format(date)
	const days: string[] = []
	for (let next = 1; next <= count; next++) {
		// Calendar arithmetic at noon UTC: a weekday belongs to the date, whatever the zone or a clock change.
		const date = new Date(Date.UTC(year, month - 1, day + next, 12))
		const yearPart = date.getUTCFullYear() === year ? '' : ` ${date.getUTCFullYear()}`
		days.push(`${name(date, { weekday: 'long' })} ${date.getUTCDate()} ${name(date, { month: 'long' })}${yearPart}`)
	}
	return days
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
