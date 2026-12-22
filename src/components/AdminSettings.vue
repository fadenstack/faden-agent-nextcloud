<script setup lang="ts">
import { reactive, ref } from 'vue'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import type { AppConfig } from '../integrations/nextcloud/types.ts'
import { errorMessage } from '../integrations/nextcloud/files.ts'
import type { SharedAiAdminView } from '../integrations/nextcloud/relay.ts'
import SharedAiSettings from './SharedAiSettings.vue'

/** One released Nextcloud app as the settings page shows it (the server's provider_policy section). */
interface ProviderApp {
	enabled: boolean
	writesEnabled: boolean
	/** "Allow sending": Mail and Talk only. */
	sendEnabled?: boolean
	collections: string[]
	sourceClass: string
}
interface ProviderSettings {
	apps: Record<string, ProviderApp>
	policyValid: boolean
	organisationDomains: string[]
	/** The apps the agent only reads: their changes stay off, and their card has no switch for them. */
	readOnly?: string[]
}
/** Installed Mail or Talk versions this release does not work with, and the lowest supported version of each release line. */
type UnsupportedVersions = Record<string, { version: string, supported: string[] }>
/** What a save answered: the text, and whether it worked (a refusal shows as an error). */
interface Outcome { text: string, ok: boolean }

const config = reactive(loadState<AppConfig>('fadenstack_agent', 'admin-config'))
const outcome = ref<Outcome>({ text: '', ok: true })
const saving = ref(false)
// Which AI the agent uses: the Fadenstack server, or the administrator's own AI service through the app's relay.
const sharedAi = ref(loadState<SharedAiAdminView | null>('fadenstack_agent', 'admin-shared-ai', null))
const mode = ref<'server' | 'shared'>(sharedAi.value?.mode === 'shared' ? 'shared' : 'server')
async function save() {
	saving.value = true
	try {
		await axios.put(generateUrl('/apps/fadenstack_agent/config'), config)
		if (sharedAi.value?.mode === 'shared') {
			sharedAi.value = (await axios.put<SharedAiAdminView>(generateUrl('/apps/fadenstack_agent/config/shared-ai'), { mode: 'server' })).data
		}
		outcome.value = { text: t('fadenstack_agent', 'Saved. Reload open Nextcloud pages to use the new configuration.'), ok: true }
	} catch (error) {
		outcome.value = { text: errorMessage(error), ok: false }
	} finally {
		saving.value = false
	}
}

const initial = loadState<ProviderSettings>('fadenstack_agent', 'admin-providers', { apps: {}, policyValid: true, organisationDomains: [] })
const unsupported = loadState<UnsupportedVersions>('fadenstack_agent', 'admin-unsupported-versions', {})
const apps = reactive(Object.fromEntries(Object.entries(initial.apps).map(([name, app]) => [name, {
	enabled: app.enabled,
	writesEnabled: app.writesEnabled,
	sendEnabled: app.sendEnabled === true,
	collections: app.collections.join(', '),
	sourceClass: app.sourceClass === 'protected' ? 'protected' : 'standard',
}])))
const READ_ONLY = new Set(initial.readOnly ?? [])
const policyValid = ref(initial.policyValid)
const domains = ref(initial.organisationDomains.join(', '))
const providerOutcome = ref<Outcome>({ text: '', ok: true })
const providerSaving = ref(false)

const list = (value: string) => value.split(/[,\s]+/).map((item) => item.trim()).filter(Boolean)
// The apps in which the agent can send for a person: "Allow sending" (needs "propose changes"), and the person's own setting.
const SENDING = ['mail', 'talk']

// Outlined 24 px Material icons (Apache-2.0), drawn in the text colour so they follow the theme.
const ICONS: Record<string, string> = {
	calendar: 'M20 3h-1V1h-2v2H7V1H5v2H4c-1.1 0-2 .9-2 2v16c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm0 18H4V8h16v13z',
	tasks: 'M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm0 16H5V5h14v14zm-8.5-3L6 11.5l1.41-1.41 3.09 3.08 6.09-6.08L18 8.5z',
	contacts: 'M12 5.9c1.16 0 2.1.94 2.1 2.1s-.94 2.1-2.1 2.1S9.9 9.16 9.9 8s.94-2.1 2.1-2.1m0 9c2.97 0 6.1 1.46 6.1 2.1v1.1H5.9V17c0-.64 3.13-2.1 6.1-2.1M12 4C9.79 4 8 5.79 8 8s1.79 4 4 4 4-1.79 4-4-1.79-4-4-4zm0 9c-2.67 0-8 1.34-8 4v3h16v-3c0-2.66-5.33-4-8-4z',
	mail: 'M22 6c0-1.1-.9-2-2-2H4c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6zm-2 0-8 5-8-5h16zm0 12H4V8l8 5 8-5v10z',
	talk: 'M20 2H4c-1.1 0-2 .9-2 2v18l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm0 14H6l-2 2V4h16v12z',
	notes: 'M19 5v9h-5v5H5V5h14m0-2H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h10l6-6V5c0-1.1-.9-2-2-2zm-7 11H7v-2h5v2zm5-4H7V8h10v2z',
	deck: 'M20 4H4c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zM8 18H4V6h4v12zm6 0h-4V6h4v12zm6 0h-4V6h4v12z',
	bookmarks: 'M17 3H7c-1.1 0-1.99.9-1.99 2L5 21l7-3 7 3V5c0-1.1-.9-2-2-2zm0 15-5-2.18L7 18V5h10v13z',
	tables: 'M20 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h15c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm0 2v3H5V5h15zm-5 14h-5v-9h5v9zM5 10h3v9H5v-9zm12 9v-9h3v9h-3z',
	collectives: 'M4 6H2v14c0 1.1.9 2 2 2h14v-2H4V6zm16-4H8c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-1 9H9V9h10v2zm-4 4H9v-2h6v2zm4-8H9V5h10v2z',
	forms: 'M19 3h-4.18C14.4 1.84 13.3 1 12 1s-2.4.84-2.82 2H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-7 0c.55 0 1 .45 1 1s-.45 1-1 1-1-.45-1-1 .45-1 1-1zm7 16H5V5h2v3h10V5h2v14zM7 10h10v2H7zm0 4h7v2H7z',
}

function appName(name: string): string {
	return ({
		calendar: t('fadenstack_agent', 'Calendar'),
		tasks: t('fadenstack_agent', 'Tasks'),
		contacts: t('fadenstack_agent', 'Contacts'),
		mail: t('fadenstack_agent', 'Mail'),
		talk: t('fadenstack_agent', 'Talk'),
		notes: t('fadenstack_agent', 'Notes'),
		deck: t('fadenstack_agent', 'Deck'),
		bookmarks: t('fadenstack_agent', 'Bookmarks'),
		forms: t('fadenstack_agent', 'Forms'),
		tables: t('fadenstack_agent', 'Tables'),
		collectives: t('fadenstack_agent', 'Collectives'),
	} as Record<string, string>)[name] ?? name
}

function collectionLabel(name: string): string {
	return ({
		calendar: t('fadenstack_agent', 'Calendars'),
		tasks: t('fadenstack_agent', 'Task lists'),
		contacts: t('fadenstack_agent', 'Address books'),
		mail: t('fadenstack_agent', 'Mail accounts'),
		talk: t('fadenstack_agent', 'Conversations'),
		notes: t('fadenstack_agent', 'Notes'),
		deck: t('fadenstack_agent', 'Boards'),
		bookmarks: t('fadenstack_agent', 'Bookmarks'),
		forms: t('fadenstack_agent', 'Forms'),
		tables: t('fadenstack_agent', 'Tables'),
		collectives: t('fadenstack_agent', 'Collectives'),
	} as Record<string, string>)[name] ?? ''
}

function collectionHelp(name: string): string {
	if (name === 'mail') {
		return t('fadenstack_agent', 'Enter personal for each person\'s own accounts.')
	}
	if (name === 'talk') {
		return t('fadenstack_agent', 'Enter personal for the conversations each person takes part in.')
	}
	if (name === 'notes') {
		return t('fadenstack_agent', 'Enter personal for the notes each person sees in Notes, including shared ones.')
	}
	if (name === 'bookmarks') {
		return t('fadenstack_agent', 'Enter personal for the bookmarks each person sees in Bookmarks, including those in shared folders.')
	}
	if (name === 'forms') {
		return t('fadenstack_agent', 'Enter personal for the forms each person owns and those shared with them.')
	}
	if (name === 'tables') {
		return t('fadenstack_agent', 'Enter personal for the tables each person can open. To narrow it, enter table IDs, separated by commas.')
	}
	if (name === 'collectives') {
		return t('fadenstack_agent', 'Enter personal for the collectives each person is a member of. To narrow it, enter collective IDs, separated by commas.')
	}
	if (name === 'deck') {
		return t('fadenstack_agent', 'Enter personal for the boards each person can open. To narrow it, enter board IDs, separated by commas.')
	}
	const example = ({ calendar: 'personal', tasks: 'personal, tasks', contacts: 'contacts' } as Record<string, string>)[name] ?? ''
	return t('fadenstack_agent', 'Their names in each person\'s account, separated by commas, for example: {example}', { example })
}

/** What the agent may do in an app, as the card's header shows it. */
function appState(name: string, app: { enabled: boolean, writesEnabled: boolean, sendEnabled: boolean }): string {
	if (!app.enabled) {
		return t('fadenstack_agent', 'Off')
	}
	if (unsupported[name]) {
		return t('fadenstack_agent', 'Version not supported')
	}
	if (!app.writesEnabled || READ_ONLY.has(name)) {
		return t('fadenstack_agent', 'Read only')
	}
	return SENDING.includes(name) && app.sendEnabled
		? t('fadenstack_agent', 'Read, propose and send')
		: t('fadenstack_agent', 'Read and propose')
}

/** Why the agent cannot work in an app whose installed version this release does not support; '' when it can. */
function versionNotice(name: string): string {
	const found = unsupported[name]
	if (!found) {
		return ''
	}
	// A supported line runs from the lowest tested version to its latest patch version: "5.13.1–5.13.x".
	const supported = found.supported.map((lowest) => `${lowest}–${lowest.replace(/\d+$/, 'x')}`).join(', ')
	return t('fadenstack_agent', '{app} {version} is installed, and this release of Fadenstack Agent does not support it. The agent cannot work in {app} until you update one of the two. Supported versions: {supported}.', { app: appName(name), version: found.version, supported })
}

async function saveProviders() {
	providerSaving.value = true
	try {
		const body = {
			apps: Object.fromEntries(Object.entries(apps).map(([name, app]) => [name, {
				enabled: app.enabled,
				writesEnabled: app.enabled && app.writesEnabled && !READ_ONLY.has(name),
				...(SENDING.includes(name) ? { sendEnabled: app.enabled && app.writesEnabled && app.sendEnabled } : {}),
				collections: list(app.collections),
				sourceClass: app.sourceClass,
			}])),
			organisationDomains: list(domains.value),
		}
		const saved = (await axios.put<ProviderSettings>(generateUrl('/apps/fadenstack_agent/config/providers'), body)).data
		for (const [name, app] of Object.entries(saved.apps)) {
			if (apps[name]) {
				apps[name].collections = app.collections.join(', ')
				apps[name].sendEnabled = app.sendEnabled === true
			}
		}
		domains.value = saved.organisationDomains.join(', ')
		policyValid.value = saved.policyValid
		providerOutcome.value = { text: t('fadenstack_agent', 'Saved. People see the change after they reload open Nextcloud pages.'), ok: true }
	} catch (error) {
		providerOutcome.value = { text: errorMessage(error), ok: false }
	} finally {
		providerSaving.value = false
	}
}
</script>

<template>
	<div class="fadenstack-admin">
		<NcSettingsSection name="Fadenstack Agent"
			:description="mode === 'shared'
				? t('fadenstack_agent', 'Connects the agent to an OpenAI-compatible AI service you run or rent. Nextcloud passes the requests on. The key stays in Nextcloud, and browsers do not get it.')
				: t('fadenstack_agent', 'Connects Nextcloud to an agent published on your Fadenstack server.')">
			<NcRadioGroup v-if="sharedAi"
				v-model="mode"
				class="fadenstack-settings__mode"
				:label="t('fadenstack_agent', 'Which AI the agent uses')">
				<NcRadioGroupButton value="server" :label="t('fadenstack_agent', 'Fadenstack server')" />
				<NcRadioGroupButton value="shared" :label="t('fadenstack_agent', 'Own AI service')" />
			</NcRadioGroup>
			<NcNoteCard v-if="sharedAi && mode !== sharedAi.mode"
				type="info"
				:text="t('fadenstack_agent', 'The agent switches when you save.')" />
			<SharedAiSettings v-if="sharedAi && mode === 'shared'" :initial="sharedAi" @saved="sharedAi = $event; config.enabled = $event.enabled" />
			<form v-else class="fadenstack-settings" @submit.prevent="save">
				<NcFormBox>
					<NcFormBoxSwitch v-model="config.enabled" :label="t('fadenstack_agent', 'Enable integration')" />
				</NcFormBox>
				<NcTextField v-model="config.serverUrl"
					type="url"
					required
					placeholder="https://ai.example.org"
					:label="t('fadenstack_agent', 'Fadenstack server origin')"
					:helper-text="t('fadenstack_agent', 'Configure the Nextcloud origin in Fadenstack CORS. Only the configured server origin is allowed by this app.')" />
				<NcTextField v-model="config.agent"
					required
					pattern="[a-zA-Z0-9_\-]{1,100}"
					:label="t('fadenstack_agent', 'Published agent identifier')"
					:helper-text="t('fadenstack_agent', 'As published on your Fadenstack server, for example nextcloud-agent.')" />
				<div class="fadenstack-settings__experimental">
					<NcFormBox>
						<NcFormBoxSwitch v-model="config.development" :label="t('fadenstack_agent', 'Experimental: development mode')">
							<template #description>
								<!-- The warning below, for screen readers on the switch itself. -->
								<span class="hidden-visually">{{ t('fadenstack_agent', 'Turns on the tools for the Nextcloud apps not listed under Other Nextcloud apps, and for workflow engines. They are untested. In those apps the agent only reads; in a workflow engine it writes only new, inactive drafts, which carry an AI mark, and starts no workflow. It also allows HTTP on localhost. Use it for testing only, never in production.') }}</span>
							</template>
						</NcFormBoxSwitch>
					</NcFormBox>
					<NcNoteCard type="warning"
						aria-hidden="true"
						:text="t('fadenstack_agent', 'Turns on the tools for the Nextcloud apps not listed under Other Nextcloud apps, and for workflow engines. They are untested. In those apps the agent only reads; in a workflow engine it writes only new, inactive drafts, which carry an AI mark, and starts no workflow. It also allows HTTP on localhost. Use it for testing only, never in production.')" />
				</div>
				<div class="fadenstack-settings__actions">
					<NcButton type="submit" variant="primary" :disabled="saving">
						{{ t('fadenstack_agent', 'Save') }}
					</NcButton>
					<p role="status" class="fadenstack-settings__status" :class="{ 'fadenstack-settings__status--error': !outcome.ok }">
						{{ outcome.text }}
					</p>
				</div>
			</form>
		</NcSettingsSection>

		<NcSettingsSection :name="t('fadenstack_agent', 'Other Nextcloud apps')"
			:description="t('fadenstack_agent', 'The agent works in Files. Here you can also let it work in these apps. Everything is off until you turn it on. Every change the agent proposes waits for the person\'s approval.')">
			<form class="fadenstack-settings fadenstack-settings--apps" @submit.prevent="saveProviders">
				<NcNoteCard v-if="!policyValid"
					type="error"
					:text="t('fadenstack_agent', 'The saved app settings cannot be read. Saving here replaces the settings of the apps listed below.')" />
				<!-- Once for every card's Kind of data, which points to it. -->
				<p v-if="Object.values(apps).some((app) => app.enabled)" id="fadenstack-kind-help" class="fadenstack-settings__hint">
					{{ t('fadenstack_agent', 'Protected is for special categories of personal data. It works only with a Fadenstack server set up for them.') }}
				</p>
				<section v-for="(app, name) in apps"
					:key="name"
					class="fadenstack-app"
					:class="{ 'fadenstack-app--on': app.enabled }"
					:aria-labelledby="`fadenstack-app-${name}`">
					<header class="fadenstack-app__header">
						<span class="fadenstack-app__icon" aria-hidden="true">
							<svg viewBox="0 0 24 24" width="20" height="20"><path :d="ICONS[name]" /></svg>
						</span>
						<h3 :id="`fadenstack-app-${name}`" class="fadenstack-app__name">
							{{ appName(name) }}
						</h3>
						<span class="fadenstack-app__state">{{ appState(name, app) }}</span>
					</header>
					<NcNoteCard v-if="versionNotice(name)"
						class="fadenstack-app__version"
						type="warning"
						:text="versionNotice(name)" />
					<NcFormBox>
						<NcFormBoxSwitch v-model="app.enabled" :label="t('fadenstack_agent', 'The agent may read in {app}', { app: appName(name) })" />
						<NcFormBoxSwitch v-if="!READ_ONLY.has(name)"
							:model-value="app.enabled && app.writesEnabled"
							:disabled="!app.enabled"
							:label="t('fadenstack_agent', 'The agent may propose changes in {app}', { app: appName(name) })"
							@update:model-value="app.writesEnabled = $event" />
						<NcFormBoxSwitch v-if="SENDING.includes(name)"
							:model-value="app.enabled && app.writesEnabled && app.sendEnabled"
							:disabled="!app.enabled || !app.writesEnabled"
							:label="t('fadenstack_agent', 'Allow sending')"
							:description="t('fadenstack_agent', 'The agent may send a mail or post a Talk message for people who turn on Send for me in their panel. Each message still waits for their Allow.')"
							@update:model-value="app.sendEnabled = $event" />
					</NcFormBox>
					<div v-if="app.enabled" class="fadenstack-app__details">
						<NcTextField v-model="app.collections"
							required
							:label="collectionLabel(name)"
							:helper-text="collectionHelp(name)" />
						<NcRadioGroup v-model="app.sourceClass"
							class="fadenstack-app__kind"
							aria-describedby="fadenstack-kind-help"
							:label="t('fadenstack_agent', 'Kind of data')">
							<NcRadioGroupButton value="standard" :label="t('fadenstack_agent', 'Normal')" />
							<NcRadioGroupButton value="protected" :label="t('fadenstack_agent', 'Protected')" />
						</NcRadioGroup>
						<NcTextField v-if="name === 'mail'"
							v-model="domains"
							class="fadenstack-app__wide"
							placeholder="example.org, example.com"
							:label="t('fadenstack_agent', 'Your organisation\'s mail domains, separated by commas')"
							:helper-text="t('fadenstack_agent', 'Mail the agent writes to anyone outside these domains starts with a line saying it was drafted with AI. The sender\'s own domain always counts as inside.')" />
					</div>
				</section>
				<div class="fadenstack-settings__actions">
					<NcButton type="submit" variant="primary" :disabled="providerSaving">
						{{ t('fadenstack_agent', 'Save') }}
					</NcButton>
					<p role="status" class="fadenstack-settings__status" :class="{ 'fadenstack-settings__status--error': !providerOutcome.ok }">
						{{ providerOutcome.text }}
					</p>
				</div>
			</form>
		</NcSettingsSection>
	</div>
</template>

<style>
.fadenstack-settings { display: flex; flex-direction: column; gap: 12px; max-width: 680px; }

.fadenstack-settings__hint { margin: 0; color: var(--color-text-maxcontrast); }

.fadenstack-settings__mode { margin-bottom: 12px; }

.fadenstack-settings__experimental { display: flex; flex-direction: column; gap: 8px; }

.fadenstack-settings__experimental .notecard { margin: 0; }

.fadenstack-settings__actions { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; margin-top: 4px; }

.fadenstack-settings__status { margin: 0; color: var(--color-text-maxcontrast); }

.fadenstack-settings__status--error { color: var(--color-text-error, var(--color-error-text)); }

.fadenstack-app { display: flex; flex-direction: column; gap: 10px; padding: 12px 16px; border: 1px solid var(--color-border); border-radius: 12px; background: var(--color-main-background); container-type: inline-size; }

.fadenstack-app--on { border-color: var(--color-border-dark); }

.fadenstack-app__header { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }

.fadenstack-app__icon { display: inline-flex; flex: none; align-items: center; justify-content: center; width: 36px; height: 36px; border-radius: 12px; background: var(--color-background-dark); color: var(--color-text-maxcontrast); }

.fadenstack-app--on .fadenstack-app__icon { background: var(--color-primary-element-light); color: var(--color-primary-element-light-text); }

.fadenstack-app__icon svg { fill: currentcolor; }

.fadenstack-app__version.notecard { margin: 0; }

.fadenstack-app__name { flex: 1; margin: 0; font-size: 1.1em; font-weight: 600; }

.fadenstack-app__state { padding: 2px 10px; border-radius: var(--border-radius-pill, 100px); background: var(--color-background-dark); color: var(--color-text-maxcontrast); font-size: 0.9em; }

.fadenstack-app--on .fadenstack-app__state { background: var(--color-primary-element-light); color: var(--color-primary-element-light-text); }

/* The collections and the kind of data side by side; the mail domains below them; one column in a narrow card. */
.fadenstack-app__details { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 10px 16px; align-items: start; }

.fadenstack-app__details > .fadenstack-app__wide { grid-column: 1 / -1; }

@container (max-width: 520px) {
	.fadenstack-app__details { grid-template-columns: minmax(0, 1fr); }
}
</style>
