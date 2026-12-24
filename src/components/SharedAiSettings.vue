<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { getLanguage, t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { EndpointCheck, EndpointDialect } from '@fadenstack/client'
import type { EndpointReportData, EndpointWatermarkStatus } from '@fadenstack/client'
import { builtInStrings } from '@fadenstack/ui'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { errorMessage } from '../integrations/nextcloud/files.ts'
import { relayBase, relayEndpoint, relayFetch, watermarkMissingOf } from '../integrations/nextcloud/relay.ts'
import type { SharedAiAdminView, WatermarkStep } from '../integrations/nextcloud/relay.ts'
import { isNextcloudOriginRefused, nextcloudOrigin } from '../platform/scope.ts'
import type { ScopePolicy } from '../platform/scope.ts'

const props = defineProps<{ initial: SharedAiAdminView }>()
const emit = defineEmits<{ saved: [view: SharedAiAdminView] }>()

interface Outcome { text: string, ok: boolean }
interface Option { id: string, label: string }

const view = ref<SharedAiAdminView>(props.initial)
const form = reactive({
	enabled: props.initial.enabled,
	url: props.initial.url,
	model: props.initial.model,
	kind: props.initial.kind,
	parallel: String(props.initial.parallel),
	local: props.initial.local,
	plainHttp: props.initial.plainHttp,
	key: '',
})
const outcome = ref<Outcome>({ text: '', ok: true })
const busy = ref(false)
const models = ref<Option[]>([])
const checking = ref(false)

// The SDK's own texts for the check and the watermark, in the administrator's language.
const language = getLanguage().replaceAll('_', '-')
const sdk = builtInStrings[language] ?? builtInStrings[language.startsWith('zh') ? 'zh-Hans' : language.split('-')[0]!] ?? builtInStrings.en!

// Product names stay as they are; only the catch-all is translated.
const KIND_NAMES: Record<string, string> = {
	'openai-compatible': t('fadenstack_agent', 'OpenAI-compatible (other)'),
	openai: 'OpenAI',
	'azure-openai': 'Azure OpenAI',
	ollama: 'Ollama',
	'lm-studio': 'LM Studio',
	vllm: 'vLLM',
	sglang: 'SGLang',
	'llama.cpp': 'llama.cpp',
	litellm: 'LiteLLM',
	openrouter: 'OpenRouter',
	mistral: 'Mistral',
}
const kinds = computed<Option[]>(() => view.value.kinds.map((id) => ({ id, label: KIND_NAMES[id] ?? id })))

/** Whether the form differs from what is saved: the model list and the check use the saved settings. */
const changed = computed(() => form.key !== '' || form.url.trim() !== view.value.url || form.model.trim() !== view.value.model || form.kind !== view.value.kind
	|| form.local !== view.value.local || form.plainHttp !== view.value.plainHttp || view.value.mode !== 'shared')
const plainHttp = computed(() => /^http:/i.test(form.url.trim()))

/** The last check's result while the form shows the kind of server it ran with (the server deletes it on any change). */
const check = computed<Partial<EndpointReportData> | null>(() => view.value.kind === form.kind ? view.value.check : null)
/** The watermark status: the last check's, else the SDK's table for this kind of server. */
const watermark = computed<EndpointWatermarkStatus>(() => check.value?.watermark
	?? EndpointCheck.watermarkOf({ baseUrl: relayBase(), dialect: EndpointDialect.named(form.kind) }))
/** The relay asks these kinds for their watermark with every request (lib/SharedAi/RequestBody.php). */
const RELAY_ASKS_WATERMARK = ['sglang', 'vllm']
/**
 * The SDK's "requests go without it" after a refused request for the mark: through the relay, which asks again on every
 * request, that is not what happens for these kinds. Where the relay sends an answer without the request, it says so itself.
 */
const RELAY_HIDES = (kind: string) => RELAY_ASKS_WATERMARK.includes(kind) ? ['WatermarkRequestRefused'] : []
/** The step SGLang's operator left out for its mark, as the last check found it, while the form shows SGLang. */
const watermarkMissing = computed(() => form.kind === 'sglang' && view.value.kind === form.kind ? view.value.watermarkMissing ?? null : null)
/** SGLang's own options and field name stay as they are; the button's label is the one this page shows. */
const watermarkSteps = computed(() => ({ flag: '--enable-watermark', config: '--watermark-config', field: 'key', button: t('fadenstack_agent', 'Check the connection') }))

async function save(extra: Record<string, unknown> = {}) {
	busy.value = true
	try {
		const body: Record<string, unknown> = { mode: 'shared', enabled: form.enabled, url: form.url.trim(), model: form.model.trim(), kind: form.kind, parallel: Number(form.parallel), local: form.local, plainHttp: form.plainHttp, ...extra }
		if (form.key.trim() !== '') {
			body.key = form.key.trim()
		}
		view.value = (await axios.put<SharedAiAdminView>(generateUrl('/apps/fadenstack_agent/config/shared-ai'), body)).data
		form.key = ''
		emit('saved', view.value)
		outcome.value = { text: t('fadenstack_agent', 'Saved. People see the change after they reload open Nextcloud pages.'), ok: true }
	} catch (error) {
		outcome.value = { text: errorMessage(error), ok: false }
	} finally {
		busy.value = false
	}
}

/**
 * What the panel loads (FileService::identity): its session binding, which every relay request carries, and its scope
 * policy, with which the panel judges the address Nextcloud is opened on.
 */
async function panelConfig(): Promise<{ binding: string, scopePolicy: ScopePolicy | null }> {
	return (await axios.get<{ binding: string, scopePolicy: ScopePolicy | null }>(generateUrl('/apps/fadenstack_agent/config'))).data
}

async function loadModels() {
	busy.value = true
	try {
		const response = await relayFetch((await panelConfig()).binding)(`${relayBase()}/models`, { headers: { Accept: 'application/json' } })
		const body = await response.json() as { data?: { id?: unknown }[], error?: { message?: string } }
		if (!response.ok) {
			throw new Error(body.error?.message ?? String(response.status))
		}
		models.value = (body.data ?? []).flatMap((entry) => typeof entry.id === 'string' ? [{ id: entry.id, label: entry.id }] : [])
		outcome.value = { text: models.value.length ? '' : t('fadenstack_agent', 'The service lists no models. Enter the model\'s name.'), ok: models.value.length > 0 }
	} catch (error) {
		outcome.value = { text: errorMessage(error), ok: false }
	} finally {
		busy.value = false
	}
}

/** The SDK's endpoint check, through the relay, as the panel will talk to the service; its result is kept for the panel. */
async function runCheck() {
	checking.value = true
	outcome.value = { text: sdk.wizardOwnChecking, ok: true }
	try {
		const config = await panelConfig()
		// First the panel's own rule for this address, under the same condition (src/agent/createAgent.ts, #prepare). Where
		// the panel would refuse, the check stops and the stored result stays: the address belongs to this browser, the
		// result to the service, and people who open Nextcloud on HTTPS still get it.
		if (config.scopePolicy) {
			nextcloudOrigin(window.location.origin, config.scopePolicy.developmentLoopback)
		}
		// What the relay says of SGLang's mark on the check's answers (lib/SharedAi/StreamResponse.php).
		let watermarkMissing: WatermarkStep | null = null
		const relay = relayFetch(config.binding)
		const observed: typeof relay = async (input, init) => {
			const response = await relay(input, init)
			watermarkMissing = watermarkMissingOf(response) ?? watermarkMissing
			return response
		}
		const report = await new EndpointCheck(relayEndpoint(view.value.model, view.value.kind, config.binding, observed)).run({ probeVision: true })
		const stored = { report: JSON.parse(report.toJson()), ...(watermarkMissing ? { watermarkMissing } : {}) }
		const saved = (await axios.put<SharedAiAdminView>(generateUrl('/apps/fadenstack_agent/config/shared-ai/check'), stored)).data
		view.value = saved
		emit('saved', saved)
		outcome.value = report.usable ? { text: sdk.wizardOwnWorks, ok: true } : { text: problems(report.problems)[0] ?? sdk.wizardProblem.Failed, ok: false }
	} catch (error) {
		outcome.value = { text: isNextcloudOriginRefused(error) ? originRefused() : errorMessage(error), ok: false }
	} finally {
		checking.value = false
	}
}

/** Why the panel refuses on this address, and the two ways out; the command is the one the Help names. */
function originRefused(): string {
	return t('fadenstack_agent', 'The agent\'s panel needs Nextcloud on an HTTPS address. It refuses every question on this address, so the connection was not checked. A development mode allows http on a localhost address, for a test on this computer only. It also turns on features that are not released, so do not use it in production. To turn it on for such a test: {command}', { command: 'occ config:app:set fadenstack_agent development --value=1' })
}

function problems(list: unknown): string[] {
	const hidden = RELAY_HIDES(view.value.kind)
	return Array.isArray(list)
		? list.flatMap((name) => typeof name === 'string' && name in sdk.wizardProblem && !hidden.includes(name) ? [sdk.wizardProblem[name as keyof typeof sdk.wizardProblem]] : [])
		: []
}
</script>

<template>
	<form class="fadenstack-settings" @submit.prevent="save()">
		<NcNoteCard type="info" :text="t('fadenstack_agent', 'People\'s questions go to this service. So do the names of files and folders that the agent finds or lists for them. The same goes for the file contents, mails, chats, calendar entries, contacts and tasks it reads for them. Each question also carries the person\'s time zone and local time. Name the service in your privacy policy.')" />
		<NcFormBox>
			<NcFormBoxSwitch v-model="form.enabled" :label="t('fadenstack_agent', 'Enable integration')" />
		</NcFormBox>
		<NcTextField v-model="form.url"
			type="url"
			required
			placeholder="https://ai.example.com/v1"
			:label="t('fadenstack_agent', 'AI service address')"
			:helper-text="t('fadenstack_agent', 'The OpenAI-compatible address, usually ending in /v1.')" />
		<NcSelect :model-value="kinds.find((option) => option.id === form.kind)"
			:options="kinds"
			:clearable="false"
			:input-label="t('fadenstack_agent', 'Kind of server')"
			@update:model-value="form.kind = ($event as Option | null)?.id ?? form.kind" />
		<p class="fadenstack-settings__hint">
			{{ t('fadenstack_agent', 'It decides the details of each request, such as the request for a watermark.') }}
		</p>
		<NcPasswordField v-model="form.key"
			as-text
			autocomplete="off"
			:label="t('fadenstack_agent', 'API key')"
			:helper-text="view.keySaved
				? t('fadenstack_agent', 'A key is saved. It is never shown. Enter a new one to replace it.')
				: t('fadenstack_agent', 'Leave it empty if the service needs no key. The key is kept encrypted and never shown.')" />
		<div v-if="view.keySaved" class="fadenstack-settings__inline">
			<NcButton :disabled="busy" @click="save({ removeKey: true })">
				{{ t('fadenstack_agent', 'Remove key') }}
			</NcButton>
		</div>
		<div class="fadenstack-settings__model">
			<NcSelect :model-value="models.find((option) => option.id === form.model) ?? null"
				:options="models"
				:disabled="!models.length"
				:input-label="t('fadenstack_agent', 'Models on the service')"
				@update:model-value="form.model = ($event as Option | null)?.id ?? form.model" />
			<NcButton :disabled="busy || changed || !view.url" @click="loadModels">
				{{ t('fadenstack_agent', 'Load models') }}
			</NcButton>
		</div>
		<NcTextField v-model="form.model"
			:required="form.enabled"
			:label="t('fadenstack_agent', 'Model')"
			:helper-text="t('fadenstack_agent', 'The model\'s name as the service lists it, for example qwen3:4b.')" />
		<p class="fadenstack-settings__hint">
			{{ t('fadenstack_agent', 'A name entered here overrides the list.') }}
		</p>
		<NcTextField v-model="form.parallel"
			type="number"
			min="1"
			:max="String(view.maxParallel)"
			required
			:label="t('fadenstack_agent', 'Answers at the same time')"
			:helper-text="t('fadenstack_agent', 'For all people together. Each running answer keeps one PHP worker busy. Keep this number well below PHP-FPM\'s pm.max_children.')" />
		<NcFormBox>
			<NcFormBoxSwitch v-model="form.local"
				:label="t('fadenstack_agent', 'Allow local addresses')"
				:description="t('fadenstack_agent', 'Lets Nextcloud reach a service in your local network or on this computer.')" />
			<NcFormBoxSwitch v-model="form.plainHttp"
				:label="t('fadenstack_agent', 'Allow plain http')"
				:description="t('fadenstack_agent', 'Only to this computer or, with local addresses allowed, to your local network.')" />
		</NcFormBox>
		<NcNoteCard v-if="form.plainHttp && plainHttp"
			type="warning"
			:text="t('fadenstack_agent', 'Plain http sends the key and every question unencrypted. Use it only in a network you trust.')" />
		<NcNoteCard :type="watermark.status === 'Never' || watermark.status === 'Unknown' || watermarkMissing ? 'warning' : 'info'">
			<p>{{ sdk.wizardWatermark[watermark.status] }}</p>
			<p v-if="RELAY_ASKS_WATERMARK.includes(form.kind)">
				{{ t('fadenstack_agent', 'The agent asks the server for its watermark.') }}
			</p>
			<p v-if="watermarkMissing === 'flag'">
				{{ t('fadenstack_agent', 'SGLang adds no text watermark, because it was started without {flag}. Start SGLang with {flag} and {config}. For {config}, give a JSON file path or inline JSON. Its "{field}" field needs 1 to 16 hexadecimal digits. Then click "{button}" again.', watermarkSteps) }}
			</p>
			<p v-else-if="watermarkMissing === 'key'">
				{{ t('fadenstack_agent', 'SGLang adds no text watermark, because it runs with {flag} but without a key. Start SGLang with {flag} and {config}. For {config}, give a JSON file path or inline JSON. Its "{field}" field needs 1 to 16 hexadecimal digits. Then click "{button}" again.', watermarkSteps) }}
			</p>
			<p v-if="watermark.confirmed === true">
				{{ sdk.wizardWatermarkConfirmed }}
			</p>
		</NcNoteCard>
		<ul v-if="check" class="fadenstack-settings__check">
			<li v-if="typeof check.contextLength === 'number'">
				{{ t('fadenstack_agent', 'Context length: {length} tokens', { length: check.contextLength.toLocaleString() }) }}
			</li>
			<li v-if="check.toolCalls === true">
				{{ t('fadenstack_agent', 'The model can use tools.') }}
			</li>
			<li v-if="check.vision !== null && check.vision !== undefined">
				{{ check.vision ? t('fadenstack_agent', 'The model can see pictures.') : t('fadenstack_agent', 'The model cannot see pictures.') }}
			</li>
			<li v-for="text in problems(check.problems)" :key="text">
				{{ text }}
			</li>
		</ul>
		<div class="fadenstack-settings__actions">
			<NcButton type="submit" variant="primary" :disabled="busy || checking">
				{{ t('fadenstack_agent', 'Save') }}
			</NcButton>
			<NcButton :disabled="busy || checking || changed || !view.url || !view.model" @click="runCheck">
				{{ t('fadenstack_agent', 'Check the connection') }}
			</NcButton>
			<p role="status" class="fadenstack-settings__status" :class="{ 'fadenstack-settings__status--error': !outcome.ok }">
				{{ outcome.text }}
			</p>
		</div>
		<p v-if="changed && view.url" class="fadenstack-settings__hint">
			{{ t('fadenstack_agent', 'Save your changes first. Loading models and the check use the saved settings.') }}
		</p>
	</form>
</template>

<style>
.fadenstack-settings__inline { display: flex; gap: 12px; }

.fadenstack-settings__model { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 12px; align-items: end; }

.fadenstack-settings__check { margin: 0; padding-inline-start: 20px; list-style: disc; }
</style>
