import { vi } from 'vitest'
import type { NextcloudAgent } from '../../src/agent/createAgent.ts'

/** How a send ends before its request goes out. */
export type EarlyEnd = 'a request that is lost at once' | 'Stop at once' | 'a connection error of the workflow view'

/** The Nextcloud session check of a send, as a test controls it. */
export class IdentityCheck {
	#check: (signal?: AbortSignal) => Promise<void> = async () => {}
	#started = false
	readonly run = (signal?: AbortSignal): Promise<void> => {
		this.#started = true
		return this.#check(signal)
	}

	/** Whether a check ran since the last hold. */
	get started(): boolean { return this.#started }

	/** Holds the next check (a send's own) until the returned function runs; later checks pass at once. */
	hold(): () => void {
		let release!: () => void
		const held = new Promise<void>((resolve) => { release = resolve })
		this.#started = false
		this.#check = async () => {
			this.#check = async () => {}
			await held
		}
		return release
	}

	/** Sends `text` in the chat that is open, and lets the send end the way `end` says. */
	async endEarly(host: NextcloudAgent, text: string, end: EarlyEnd): Promise<void> {
		const page = window as unknown as { __fadenstackEngineSurface?: unknown }
		try {
			if (end === 'a request that is lost at once') {
				this.#check = async () => { throw new TypeError('Failed to fetch') }
				await host.send(text, false).catch(() => {})
			} else if (end === 'Stop at once') {
				this.#started = false
				this.#check = (signal) => new Promise((_resolve, reject) => signal?.addEventListener('abort', () => reject(signal.reason)))
				const work = host.send(text, false).catch(() => {})
				while (!this.#started) {
					await new Promise((resolve) => setTimeout(resolve, 5))
				}
				host.stop()
				await work
			} else {
				page.__fadenstackEngineSurface = { state: { connectionError: 'The workflow connection failed.' } }
				await host.send(text, false).catch(() => {})
			}
		} finally {
			this.#check = async () => {}
			delete page.__fadenstackEngineSurface
		}
	}
}

/** Opens a chat whose answer from the server comes only when `release` runs, as on a slow connection. */
export function openLater(host: NextcloudAgent, sessionId: string): { done: Promise<void>, release: () => void } {
	let release!: () => void
	const gate = new Promise<void>((resolve) => { release = resolve })
	const open = host.agent.openSession.bind(host.agent)
	const spy = vi.spyOn(host.agent, 'openSession').mockImplementation(async (id: string) => {
		await gate
		spy.mockRestore()
		return open(id)
	})
	return { done: host.chat.openSession(sessionId), release }
}
