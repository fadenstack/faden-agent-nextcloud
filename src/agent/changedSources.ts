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
 * The model request with every tool message that holds a withheld result replaced. It runs at the last point
 * before the request leaves, after the sources were authorized again. The fence's random tag names the result, so a
 * repeated call id, a cut or a preview of an older result change nothing. Only tool messages are touched.
 */
export function withoutChanged(body: unknown, markers: readonly string[]): unknown {
	if (!markers.length || typeof body !== 'string') {
		return body
	}
	const request = JSON.parse(body) as { messages?: { role?: unknown, content?: unknown }[] }
	let replaced = false
	for (const message of request.messages ?? []) {
		if (message.role === 'tool' && holdsWithheld(message.content, markers)) {
			message.content = CHANGED_RESULT
			replaced = true
		}
	}
	return replaced ? JSON.stringify(request) : body
}
