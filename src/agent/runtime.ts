import { markRaw, shallowReactive } from 'vue'
import { getCanonicalLocale, getLanguage } from '@nextcloud/l10n'
import { NextcloudAgent } from './createAgent.ts'
import { errorMessage, NextcloudFiles, SettingsChanged } from '../integrations/nextcloud/files.ts'
import type { Identity } from '../integrations/nextcloud/types.ts'
import { NativeWorkspace } from '../workspace/nativeWorkspace.ts'
import { WorkspaceCoordinator } from '../workspace/coordinator.ts'
import { refreshFiles } from '../workspace/filesRefresh.ts'
import { currentEngineSurface } from '../workspace/engineSurface.ts'

/** One runtime per authenticated page, retained when Files unmounts a tab. */
export function createRuntime(config: Identity) {
	const native = new NativeWorkspace()
	const workspace = new WorkspaceCoordinator({ guard: native, prepareProvider: (app, signal) => native.prepare(app, signal), refresh: (result, signal) => result.provider ? native.refresh(result, signal) : refreshFiles(result, signal) })
	const files = new NextcloudFiles(config)
	const state = shallowReactive({ host: undefined as NextcloudAgent | undefined, signedIn: false, checking: false, error: '', reload: false })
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
		state.error = reason
		void host?.dispose()
	}
	const verify = async () => {
		if (!state.host || state.reload) {
			return
		}
		state.checking = true
		try {
			await files.assertIdentity()
		} catch (error) {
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
		document.removeEventListener('visibilitychange', onVisibility)
	}, { once: true })
	const connected = () => {
		if (state.reload) {
			return
		}
		state.signedIn = true
		state.error = ''
	}
	return { config, files, workspace, state, ensure, clear, verify, connected }
}
export type Runtime = ReturnType<typeof createRuntime>
