<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, shallowRef, watch } from 'vue'
import type { PairingStart } from '@fadenstack/client'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { AgentAvatar } from '@fadenstack/ui-vue'
import type { Runtime } from '../agent/runtime.ts'
import { sharedAiOf } from '../agent/sharedAi.ts'
import { errorMessage } from '../integrations/nextcloud/files.ts'
import type { FileContext } from '../integrations/nextcloud/types.ts'
import AgentChat from './AgentChat.vue'

const props = defineProps<{ runtime: Runtime, fileId?: number, documentName?: string, selectionEpoch?: number }>()
const email = ref('')
const password = ref('')
const busy = ref(false)
const problem = ref('')
const selected = ref<FileContext>()
const loadingContext = ref(false)
const pairing = shallowRef<PairingStart>()
let pairingStop: AbortController | undefined
let selectionRevision = 0
// Shared AI: no sign-in; the panel starts the chat with the Nextcloud session (brief section 5 C).
const shared = computed(() => !!sharedAiOf(props.runtime.config))

async function select(id?: number) {
	const revision = ++selectionRevision
	problem.value = ''
	selected.value = undefined
	loadingContext.value = false
	props.runtime.state.host?.offerSelection()
	if (!id) {
		props.runtime.state.host?.offerSelection()
		return
	}
	loadingContext.value = true
	try {
		const context = await props.runtime.ensure().selection.select(id)
		if (revision === selectionRevision && props.documentName && (!context || context.file.folder || context.file.name !== props.documentName)) {
			props.runtime.state.host?.offerSelection()
			throw new Error(t('fadenstack_agent', 'The active document changed. Reopen the assistant to attach it.'))
		}
		if (revision === selectionRevision) {
			selected.value = context
			props.runtime.state.host?.offerSelection(context)
		}
	} catch (error) {
		if (revision === selectionRevision) {
			problem.value = errorMessage(error)
		}
	} finally {
		if (revision === selectionRevision) {
			loadingContext.value = false
		}
	}
}
watch(() => [props.fileId, props.selectionEpoch] as const, ([id]) => select(id), { immediate: true })
watch(() => props.runtime.state.host, (host) => {
	if (host) {
		void select(props.fileId)
	} else {
		selected.value = undefined
	}
})

async function signIn() {
	if (busy.value || props.runtime.state.reload) {
		return
	}
	busy.value = true
	problem.value = ''
	const secret = password.value
	password.value = ''
	try {
		await props.runtime.ensure().signIn(email.value.trim(), secret)
		props.runtime.connected()
	} catch (error) {
		problem.value = errorMessage(error)
		props.runtime.clear()
	} finally { busy.value = false }
}
const clear = () => props.runtime.clear()
async function pair() {
	if (busy.value || props.runtime.state.reload) {
		return
	}
	const stop = new AbortController()
	pairingStop = stop
	busy.value = true
	problem.value = ''
	password.value = ''
	const host = props.runtime.ensure()
	try {
		const start = await host.startPairing(stop.signal)
		stop.signal.throwIfAborted()
		pairing.value = start
		await host.completePairing(start, stop.signal)
		stop.signal.throwIfAborted()
		if (props.runtime.state.host !== host) {
			throw new Error('The native session changed. Sign in again.')
		}
		props.runtime.connected()
	} catch (error) {
		if (!stop.signal.aborted) {
			problem.value = errorMessage(error)
		}
		if (props.runtime.state.host === host) {
			props.runtime.clear()
		}
	} finally {
		pairing.value = undefined
		pairingStop = undefined
		busy.value = false
	}
}
function cancelPairing() {
	pairingStop?.abort(new DOMException('Pairing cancelled.', 'AbortError'))
}
async function connectShared() {
	if (busy.value || props.runtime.state.reload) {
		return
	}
	busy.value = true
	problem.value = ''
	const host = props.runtime.ensure()
	try {
		await host.connectShared()
		if (props.runtime.state.host !== host) {
			throw new Error('The native session changed. Reload the page.')
		}
		props.runtime.connected()
	} catch (error) {
		problem.value = errorMessage(error)
		if (props.runtime.state.host === host) {
			props.runtime.clear()
		}
	} finally {
		busy.value = false
	}
}
/** The new configuration takes effect only with a new page load (see SettingsChanged). */
function reloadPage() {
	window.location.reload()
}
onMounted(() => {
	void props.runtime.verify()
	if (shared.value && !props.runtime.state.signedIn && !props.runtime.state.reload) {
		void connectShared()
	}
})
onUnmounted(() => {
	++selectionRevision
	cancelPairing()
})
</script>

<template>
	<section class="fadenstack-panel" :aria-label="t('fadenstack_agent', 'Fadenstack Agent')">
		<div class="fadenstack-panel-body">
			<p v-if="!runtime.state.signedIn && (problem || runtime.state.error)" class="fadenstack-panel-message" role="alert">
				{{ runtime.state.reload ? runtime.state.error : problem || runtime.state.error }}
			</p>
			<div v-if="runtime.state.reload" class="fadenstack-signin">
				<AgentAvatar :size="40" />
				<NcButton type="button" variant="primary" @click="reloadPage">
					{{ t('fadenstack_agent', 'Reload page') }}
				</NcButton>
			</div>
			<div v-else-if="!runtime.state.signedIn && shared" class="fadenstack-signin">
				<AgentAvatar :size="40" />
				<NcLoadingIcon v-if="busy" />
				<NcButton v-else
					type="button"
					variant="primary"
					@click="connectShared">
					{{ t('fadenstack_agent', 'Try again') }}
				</NcButton>
			</div>
			<form v-else-if="!runtime.state.signedIn" class="fadenstack-signin" @submit.prevent="signIn">
				<AgentAvatar :size="40" />
				<h2>{{ t('fadenstack_agent', 'Sign in to Fadenstack') }}</h2>
				<p>{{ t('fadenstack_agent', 'Your Nextcloud session is active. Connect with your Fadenstack account to use the assistant.') }}</p>
				<div class="fadenstack-signin-destination">
					<span>{{ t('fadenstack_agent', 'Fadenstack server') }}</span>
					<strong>{{ runtime.config.serverUrl }}</strong>
				</div>
				<NcButton v-if="!pairing"
					type="button"
					variant="primary"
					:disabled="busy"
					@click="pair">
					{{ t('fadenstack_agent', 'Sign in with a code') }}
				</NcButton>
				<div v-else class="fadenstack-pairing" role="status">
					<p>{{ t('fadenstack_agent', 'Approve this code on the Fadenstack server. Your password stays there.') }}</p>
					<output class="fadenstack-pairing-code">{{ pairing.userCode }}</output>
					<a :href="pairing.verificationUriComplete.href" target="_blank" rel="noopener noreferrer">{{ t('fadenstack_agent', 'Open sign-in page') }}</a>
					<p>{{ t('fadenstack_agent', 'Waiting for approval…') }}</p>
					<p>{{ t('fadenstack_agent', 'The code expires at {time}.', { time: new Date(pairing.expiresAt).toLocaleTimeString() }) }}</p>
					<NcButton type="button" @click="cancelPairing">
						{{ t('fadenstack_agent', 'Cancel') }}
					</NcButton>
				</div>
				<label for="fadenstack-email">{{ t('fadenstack_agent', 'Email') }}</label>
				<input id="fadenstack-email"
					v-model="email"
					type="text"
					autocomplete="username"
					required
					:disabled="busy">
				<label for="fadenstack-password">{{ t('fadenstack_agent', 'Password') }}</label>
				<input id="fadenstack-password"
					v-model="password"
					type="password"
					autocomplete="current-password"
					required
					:disabled="busy">
				<NcButton type="submit" variant="primary" :disabled="busy">
					{{ t('fadenstack_agent', 'Sign in') }}
				</NcButton>
				<NcLoadingIcon v-if="busy" />
			</form>
			<template v-else-if="runtime.state.host">
				<!-- Nextcloud did not answer the session check: a small line, and after the limit the chat leaves the screen
					but stays as it is (runtime.ts, UNANSWERED_LIMIT_MS). -->
				<p v-if="runtime.state.hidden" class="fadenstack-panel-waiting" role="status">
					{{ t('fadenstack_agent', 'Waiting for Nextcloud. Your chat comes back when it answers.') }}
				</p>
				<p v-else-if="runtime.state.unreachable" class="fadenstack-panel-unreachable" role="status">
					{{ t('fadenstack_agent', 'Connection unavailable') }}
				</p>
				<AgentChat v-show="!runtime.state.hidden"
					:key="runtime.state.host.config.binding + (runtime.state.host.tokens?.deviceId ?? '')"
					:host="runtime.state.host"
					:hidden="runtime.state.hidden"
					:context="selected"
					:loading-context="loadingContext"
					:document-context="!!documentName"
					:context-error="problem || runtime.state.error"
					@signed-out="clear" />
			</template>
		</div>
	</section>
</template>

<style>
.fadenstack-panel { --fdn-agent-plate: var(--color-main-text); --fdn-agent-plate-side: var(--color-text-maxcontrast); --fdn-agent-eye: var(--color-main-background); --fdn-agent-pupil: var(--color-main-text); padding: 0; display: flex; flex-direction: column; gap: 8px; color: var(--color-main-text); background: var(--color-main-background); min-width: 0; min-height: 0; height: 100%; box-sizing: border-box; }

.fadenstack-panel-body { display: flex; flex-direction: column; flex: 1; min-height: 0; gap: 8px; }

.fadenstack-panel-unreachable { margin: 0; padding: 0 16px; color: var(--color-text-maxcontrast); font-size: var(--font-size-small, 13px); }

.fadenstack-panel-waiting { margin: 0; padding: 12px 16px; color: var(--color-text-maxcontrast); }

.fadenstack-panel-message { padding: 12px 16px; color: var(--color-error-text, var(--color-main-text)); background: var(--color-background-hover); }

.fadenstack-panel p { margin: 4px 0; }

.fadenstack-panel small { display: block; color: var(--color-text-maxcontrast); overflow-wrap: anywhere; }

.fadenstack-panel pre { white-space: pre-wrap; overflow-wrap: anywhere; font-family: monospace; max-height: 350px; overflow-y: auto; padding: 8px; background: var(--color-background-dark); border-radius: 6px; }

.fadenstack-panel a { color: var(--color-primary-element); text-decoration: underline; overflow-wrap: anywhere; }

.fadenstack-signin { display: flex; flex-direction: column; gap: 8px; padding: 16px; }

.fadenstack-signin h2 { margin: 8px 0 0; font-size: var(--default-font-size, 15px); font-weight: 600; }

.fadenstack-signin-destination { display: flex; flex-direction: column; gap: 4px; padding-block: 8px; overflow-wrap: anywhere; }

.fadenstack-signin-destination span { color: var(--color-text-maxcontrast); font-size: var(--font-size-small, 13px); }

.fadenstack-signin-destination strong { font-weight: 400; }

.fadenstack-pairing { display: flex; flex-direction: column; gap: 8px; }

.fadenstack-pairing-code { font-family: monospace; font-size: 1.25em; letter-spacing: 0.1em; }

.fadenstack-panel input:not([type=checkbox]), .fadenstack-panel textarea { width: 100%; box-sizing: border-box; }

.fadenstack-panel label { display: block; }
</style>
