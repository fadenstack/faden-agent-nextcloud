import { markRaw, shallowReactive } from 'vue'
import { getCanonicalLocale, getLanguage } from '@nextcloud/l10n'
import { NextcloudAgent } from './createAgent.ts'
import { errorMessage, NextcloudFiles, noAnswer, SettingsChanged } from '../integrations/nextcloud/files.ts'
import type { Identity } from '../integrations/nextcloud/types.ts'
import { NativeWorkspace } from '../workspace/nativeWorkspace.ts'
import { WorkspaceCoordinator } from '../workspace/coordinator.ts'
import { refreshFiles } from '../workspace/filesRefresh.ts'
import { currentEngineSurface } from '../workspace/engineSurface.ts'

/**
 * Without a good session check for this long, the chat leaves the screen; it stays in memory, and a good check for the
 * same person and setup brings it back. Measured by two clocks, not by timers, which stand still while a laptop sleeps:
 * the wall clock (Date.now), which goes on during a sleep, and the steady clock (performance.now), which a clock set
 * back does not move. Either one at the limit counts, and so does a wall clock set back before the last good check.
 */
export const UNANSWERED_LIMIT_MS = 5 * 60 * 1000

/** How often the panel looks at the clocks: the chat leaves the screen within a second of the limit. */
const CLOCK_TICK_MS = 1000

/** A look at the clocks this much later than due: the computer slept, and the session is checked at once. */
const WAKE_GAP_MS = 10 * 1000

/** One runtime per authenticated page, retained when Files unmounts a tab. */
export function createRuntime(config: Identity) {
	const native = new NativeWorkspace()
	const workspace = new WorkspaceCoordinator({ guard: native, prepareProvider: (app, signal) => native.prepare(app, signal), refresh: (result, signal) => result.provider ? native.refresh(result, signal) : refreshFiles(result, signal) })
	const files = new NextcloudFiles(config)
	// unreachable: the last check got no answer from Nextcloud; the chat stays until a check gets one.
	// hidden: no good check for UNANSWERED_LIMIT_MS; the chat is off the screen, but kept.
	const state = shallowReactive({ host: undefined as NextcloudAgent | undefined, signedIn: false, checking: false, error: '', reload: false, unreachable: false, hidden: false })
	let retry: ReturnType<typeof setTimeout> | undefined
	// The last good check, or the start of the chat, by both clocks.
	let answered = { wall: Date.now(), steady: performance.now() }
	const answeredNow = () => {
		answered = { wall: Date.now(), steady: performance.now() }
	}
	const overdue = () => {
		const wall = Date.now() - answered.wall
		return wall < 0 || wall >= UNANSWERED_LIMIT_MS || performance.now() - answered.steady >= UNANSWERED_LIMIT_MS
	}
	const ensure = () => {
		if (!state.host) {
			state.host = markRaw(new NextcloudAgent({ ...config, locale: getCanonicalLocale(), language: getLanguage().replaceAll('_', '-') }, files, undefined, workspace))
			currentEngineSurface(document)?.bind(state.host.chat, files.nativeProviders)
		}
		return state.host
	}
	const clear = (reason = '') => {
		currentEngineSurface(document)?.unbind()
		const host = state.host
		state.host = undefined
		state.signedIn = false
		state.unreachable = false
		state.hidden = false
		state.error = reason
		void host?.dispose()
	}
	const verify = async () => {
		if (!state.host || state.reload) {
			return
		}
		state.checking = true
		// After a sleep or a long time without an answer, the chat leaves the screen before this check answers.
		if (overdue()) {
			state.hidden = true
		}
		try {
			await files.assertIdentity()
			answeredNow()
			state.unreachable = false
			state.hidden = false
		} catch (error) {
			if (noAnswer(error)) {
				// No answer from Nextcloud, such as a lost request or a laptop that wakes before its network is back: the
				// chat stays. The first check after a good one is followed by another after 3 s, then the usual pace.
				// Nothing goes out unchecked meanwhile: a send and every request check the session first (NextcloudAgent), and
				// Nextcloud checks it again on each request (ASVS 5.0 V7.2.1). Nextcloud's maintenance mode answers 503 too, so
				// it counts as no answer: the chat leaves the screen at the limit and comes back once maintenance ends.
				if (!state.unreachable) {
					clearTimeout(retry)
					retry = setTimeout(() => {
						void verify()
					}, 3000)
				}
				state.unreachable = true
				if (overdue()) {
					state.hidden = true
				}
				return
			}
			if (error instanceof SettingsChanged) {
				// Another setup than the one this page loaded: the panel stops once and asks for a reload, instead of
				// starting again from the old setup and being cleared every 15 s.
				state.reload = true
				clearInterval(timer)
				clearInterval(clock)
			}
			clear(errorMessage(error))
		} finally {
			state.checking = false
		}
	}
	const timer = setInterval(() => {
		void verify()
	}, 15000)
	// Timers stand still while the computer sleeps. A look at the clocks each second takes the chat off the screen at
	// the limit, and after a sleep with the tab in front (no visibilitychange) it checks the session at once.
	let looked = Date.now()
	const clock = setInterval(() => {
		const now = Date.now()
		const woke = now - looked > WAKE_GAP_MS
		looked = now
		if (!state.host || state.reload) {
			return
		}
		if (overdue()) {
			state.hidden = true
		}
		if (woke && !document.hidden) {
			void verify()
		}
	}, CLOCK_TICK_MS)
	const onVisibility = () => {
		if (!document.hidden) {
			void verify()
		}
	}
	document.addEventListener('visibilitychange', onVisibility)
	window.addEventListener('pagehide', () => {
		clear()
		workspace.dispose()
		clearInterval(timer)
		clearInterval(clock)
		clearTimeout(retry)
		document.removeEventListener('visibilitychange', onVisibility)
	}, { once: true })
	const connected = () => {
		if (state.reload) {
			return
		}
		answeredNow()
		state.signedIn = true
		state.hidden = false
		state.error = ''
	}
	return { config, files, workspace, state, ensure, clear, verify, connected }
}
export type Runtime = ReturnType<typeof createRuntime>
