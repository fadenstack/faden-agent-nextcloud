<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import type { SendForMe, SendForMeApi } from '../integrations/nextcloud/types.ts'
import { errorMessage } from '../integrations/nextcloud/files.ts'

// "Send for me (preview)" in the panel's settings: the person's own switch, with the administrator's "Allow sending"
// the condition for the agent to send a mail or post a Talk message. Each message still waits for their Allow. The
// server keeps the choice while it is on (when, and this text's version); the next message uses it.
const props = defineProps<{ api: SendForMeApi, initial?: SendForMe }>()
const emit = defineEmits<{ close: [] }>()
const state = ref<SendForMe | undefined>(props.initial)
const busy = ref(true)
const problem = ref('')

onMounted(async () => {
	try {
		state.value = await props.api.get()
	} catch (error) {
		problem.value = errorMessage(error)
	} finally {
		busy.value = false
	}
})

function opened(open: boolean) {
	if (!open) {
		emit('close')
	}
}

async function change(event: Event) {
	const input = event.target as HTMLInputElement
	busy.value = true
	problem.value = ''
	try {
		state.value = await props.api.set(input.checked)
	} catch (error) {
		problem.value = errorMessage(error)
	} finally {
		// The switch shows what the server keeps, also after a refusal.
		input.checked = state.value?.on === true
		busy.value = false
	}
}
</script>

<template>
	<NcDialog :open="true"
		:name="t('fadenstack_agent', 'Send for me (preview)')"
		@update:open="opened">
		<div class="fadenstack-send-for-me">
			<label class="fadenstack-send-for-me-switch">
				<input type="checkbox"
					role="switch"
					:checked="state?.on === true"
					:disabled="busy"
					aria-describedby="fadenstack-send-for-me-text"
					@change="change">
				<span>{{ t('fadenstack_agent', 'Let the agent send mail and Talk messages for me') }}</span>
			</label>
			<p id="fadenstack-send-for-me-text">
				{{ t('fadenstack_agent', 'When you turn this on, the agent can send a mail or post a Talk message in your name. Each one still waits for your Allow and shows who will receive it. Once sent, it cannot be called back. This is a preview and can make mistakes: read each message before you allow it. You can turn this off at any time.') }}
			</p>
			<p v-if="problem" role="alert">
				{{ problem }}
			</p>
		</div>
	</NcDialog>
</template>

<style>
.fadenstack-send-for-me { padding: 0 4px 12px; line-height: 1.5; }

.fadenstack-send-for-me-switch { display: flex; align-items: center; gap: 10px; margin: 8px 0 14px; font-weight: bold; }
</style>
