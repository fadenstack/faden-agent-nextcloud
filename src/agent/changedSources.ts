/**
 * A source that changed since it was read does not lock the chat. Its earlier result is
 * withheld from the model instead, and the model gets this sentence in its place. A fixed sentence of ours, outside any
 * fence: it carries no text of the source.
 */
export const CHANGED_RESULT = '[The source changed since it was read, so its earlier text is left out. Call the tool again if you need it.]'

/** The opening line of an SDK fence (`fenceUntrusted`): its kind and the random tag of that one result. */
const FENCE_OPEN = /^<<untrusted-[a-z0-9-]{1,32} [0-9a-f]{16}>>/u

/** The fence opening that names one result: the key a changed result is withheld by, whatever call id the AI service gave. */
export function fenceMarker(result: unknown): string | undefined {
	return typeof result === 'string' ? FENCE_OPEN.exec(result)?.[0] : undefined
}

/** Whether a message's content holds one of the withheld results, whole, cut or as the SDK's preview of it. */
export function holdsWithheld(content: unknown, markers: readonly string[]): boolean {
	if (typeof content === 'string') {
		return markers.some((marker) => content.includes(marker))
	}
	return Array.isArray(content) && content.some((part) => holdsWithheld((part as { text?: unknown })?.text, markers))
}

/**
 * The fenced texts that one of the markers opens, each up to the end of its own fence, as the fixed sentence. A fence
 * without its end (a cut) is replaced up to the end of its attachment block. The marker alone, in the person's own words,
 * stays as it is.
 */
function withoutFenced(text: string, markers: readonly string[]): string {
	let out = text
	for (const marker of markers) {
		const close = `<<end ${marker.slice(2)}`
		let start = out.indexOf(marker)
		while (start !== -1) {
			const end = out.indexOf(close, start)
			const block = out.indexOf('\n</attachment>', start)
			const stop = end !== -1 ? end + close.length : block
			if (stop === -1) {
				start = out.indexOf(marker, start + marker.length)
				continue
			}
			out = out.slice(0, start) + CHANGED_RESULT + out.slice(stop)
			start = out.indexOf(marker, start + CHANGED_RESULT.length)
		}
	}
	return out
}

/**
 * The model request with every withheld result replaced. It runs at the last point before the request leaves, after the
 * sources were authorized again. The fence's random tag names the result, so a repeated call id, a cut or a preview of
 * an older result change nothing. A tool message is replaced whole. In a person's message only the fenced text of a
 * file they included is replaced: their own words stay.
 */
export function withoutChanged(body: unknown, markers: readonly string[]): unknown {
	if (!markers.length || typeof body !== 'string') {
		return body
	}
	const request = JSON.parse(body) as { messages?: { role?: unknown, content?: unknown }[] }
	let replaced = false
	for (const message of request.messages ?? []) {
		if (!holdsWithheld(message.content, markers)) {
			continue
		}
		if (message.role === 'tool') {
			message.content = CHANGED_RESULT
			replaced = true
		} else if (message.role === 'user' && typeof message.content === 'string') {
			const content = withoutFenced(message.content, markers)
			replaced ||= content !== message.content
			message.content = content
		} else if (message.role === 'user' && Array.isArray(message.content)) {
			for (const part of message.content as { text?: unknown }[]) {
				if (typeof part?.text === 'string') {
					const text = withoutFenced(part.text, markers)
					replaced ||= text !== part.text
					part.text = text
				}
			}
		}
	}
	return replaced ? JSON.stringify(request) : body
}
