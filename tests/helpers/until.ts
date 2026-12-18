import type { AgentChatViewModel, Observable } from '@fadenstack/ui'

/**
 * The test timeout of a file whose tests run whole agent turns. A turn runs the fake gateway, the SDK's loop, its 33 ms
 * render batches and often Vue: alone it takes about 0.2 s, in the parallel suite about 0.7 s, and several times that
 * on a busy machine. Vitest's 5 s default then cuts off a test that would pass.
 */
export const TURN_TEST_TIMEOUT_MS = 30_000

/** How long `until` waits before it fails with the check's own error: below the test timeout, so that error is reported. */
export const UNTIL_LIMIT_MS = 20_000

const POLL_MS = 50

/**
 * Waits until `check` stops throwing and returns its value, like `vi.waitFor`, without its 1 s limit: that limit
 * measures the machine's load, not the code. With `chat`, the check runs again on each change of the chat, its turns
 * and their parts (the SDK's `Observable`), so it sees an approval card or the end of a turn as it happens. A 50 ms
 * poll covers state without an event: mocks, counters and the DOM Vue renders after a change. The test's timeout and
 * `UNTIL_LIMIT_MS` bound the wait.
 */
export function until<T>(check: () => T, { chat }: { chat?: AgentChatViewModel } = {}): Promise<T> {
	return new Promise<T>((resolve, reject) => {
		const watched = new Map<Observable, () => void>()
		let last: unknown
		let finished = false
		const finish = (settle: () => void) => {
			if (finished) {
				return
			}
			finished = true
			clearInterval(poll)
			clearTimeout(limit)
			for (const unsubscribe of watched.values()) {
				unsubscribe()
			}
			settle()
		}
		const watch = () => {
			if (!chat) {
				return
			}
			for (const item of [chat, ...chat.turns, ...chat.turns.flatMap((turn) => [...turn.parts])]) {
				if (!watched.has(item)) {
					watched.set(item, item.subscribe(attempt))
				}
			}
		}
		function attempt() {
			if (finished) {
				return
			}
			watch()
			try {
				const value = check()
				finish(() => resolve(value))
			} catch (error) {
				last = error
			}
		}
		const poll = setInterval(attempt, POLL_MS)
		const limit = setTimeout(() => finish(() => reject(last ?? new Error(`The condition did not hold within ${UNTIL_LIMIT_MS} ms.`))), UNTIL_LIMIT_MS)
		attempt()
	})
}
