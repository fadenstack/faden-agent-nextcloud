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
 * same person and setup brings it back. Measured by the clock (Date.now), not by timers, which stand still while a
 * laptop sleeps.
 */
export const UNANSWERED_LIMIT_MS = 5 * 60 * 1000

/** One runtime per authenticated page, retained when Files unmounts a tab. */
export function createRuntime(config: Identity) {
	const native = new NativeWorkspace()
	const workspace = new WorkspaceCoordinator({ guard: native, prepareProvider: (app, signal) => native.prepare(app, signal), refresh: (result, signal) => result.provider ? native.refresh(result, signal) : refreshFiles(result, signal) })
	const files = new NextcloudFiles(config)
	// unreachable: the last check got no answer from Nextcloud; the chat stays until a check gets one.
	// hidden: no good check for UNANSWERED_LIMIT_MS; the chat is off the screen, but kept.
	const state = shallowReactive({ host: undefined as NextcloudAgent | undefined, signedIn: false, checking: false, error: '', reload: false, unreachable: false, hidden: false })
	let retry: ReturnType<typeof setTimeout> | undefined
	// The last good check, or the start of the chat.
	let answered = Date.now()
	const overdue = () => Date.now() - answered >= UNANSWERED_LIMIT_MS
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
			answered = Date.now()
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
			}
			clear(errorMessage(error))
		} finally {
			state.checking = false
		}
	}
	const timer = setInterval(() => {
		void verify()
	}, 15000)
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
		clearTimeout(retry)
		document.removeEventListener('visibilitychange', onVisibility)
	}, { once: true })
	const connected = () => {
		if (state.reload) {
			return
		}
		answered = Date.now()
		state.signedIn = true
		state.hidden = false
		state.error = ''
	}
	return { config, files, workspace, state, ensure, clear, verify, connected }
}
export type Runtime = ReturnType<typeof createRuntime>
