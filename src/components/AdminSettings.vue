<script setup lang="ts">
import { reactive, ref } from 'vue'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import type { AppConfig } from '../integrations/nextcloud/types.ts'
import { errorMessage } from '../integrations/nextcloud/files.ts'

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
}

const config = reactive(loadState<AppConfig>('fadenstack_agent', 'admin-config'))
const message = ref('')
const saving = ref(false)
async function save() {
	saving.value = true
	try {
		await axios.put(generateUrl('/apps/fadenstack_agent/config'), config)
		message.value = t('fadenstack_agent', 'Saved. Reload Files to use the new configuration.')
	} catch (error) {
		message.value = errorMessage(error)
	} finally {
		saving.value = false
	}
}

const initial = loadState<ProviderSettings>('fadenstack_agent', 'admin-providers', { apps: {}, policyValid: true, organisationDomains: [] })
const apps = reactive(Object.fromEntries(Object.entries(initial.apps).map(([name, app]) => [name, {
	enabled: app.enabled,
	writesEnabled: app.writesEnabled,
	sendEnabled: app.sendEnabled === true,
	collections: app.collections.join(', '),
	sourceClass: app.sourceClass === 'protected' ? 'protected' : 'standard',
}])))
const policyValid = ref(initial.policyValid)
const domains = ref(initial.organisationDomains.join(', '))
const providerMessage = ref('')
const providerSaving = ref(false)

const list = (value: string) => value.split(/[,\s]+/).map((item) => item.trim()).filter(Boolean)
// The apps in which the agent can send for a person: "Allow sending" (needs "propose changes"), and the person's own setting.
const SENDING = ['mail', 'talk']

function appName(name: string): string {
	return ({
		calendar: t('fadenstack_agent', 'Calendar'),
		tasks: t('fadenstack_agent', 'Tasks'),
		contacts: t('fadenstack_agent', 'Contacts'),
		mail: t('fadenstack_agent', 'Mail'),
		talk: t('fadenstack_agent', 'Talk'),
	} as Record<string, string>)[name] ?? name
}

function collectionLabel(name: string): string {
	return ({
		calendar: t('fadenstack_agent', 'Calendars, by their name in each person\'s account (for example: personal)'),
		tasks: t('fadenstack_agent', 'Task lists, by their name in each person\'s account (for example: personal, tasks)'),
		contacts: t('fadenstack_agent', 'Address books, by their name in each person\'s account (for example: contacts)'),
		mail: t('fadenstack_agent', 'Mail accounts: personal for each person\'s own accounts'),
		talk: t('fadenstack_agent', 'Conversations: personal for the conversations each person takes part in'),
	} as Record<string, string>)[name] ?? ''
}

async function saveProviders() {
	providerSaving.value = true
	try {
		const body = {
			apps: Object.fromEntries(Object.entries(apps).map(([name, app]) => [name, {
				enabled: app.enabled,
				writesEnabled: app.enabled && app.writesEnabled,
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
		providerMessage.value = t('fadenstack_agent', 'Saved. People see the change after they reload Files.')
	} catch (error) {
		providerMessage.value = errorMessage(error)
	} finally {
		providerSaving.value = false
	}
}
</script>

<template>
	<div>
		<form class="fadenstack-settings" @submit.prevent="save">
			<h2>Fadenstack Agent</h2>
			<label>{{ t('fadenstack_agent', 'Enable integration') }}<input v-model="config.enabled" type="checkbox"></label>
			<label>{{ t('fadenstack_agent', 'Fadenstack server origin') }}<input v-model="config.serverUrl"
				type="url"
				required
				placeholder="https://ai.example.org"></label>
			<label>{{ t('fadenstack_agent', 'Published agent identifier') }}<input v-model="config.agent" required pattern="[a-zA-Z0-9_-]{1,100}"></label>
			<label><input v-model="config.development" type="checkbox" aria-describedby="fadenstack-development-warning">{{ t('fadenstack_agent', 'Experimental: development mode') }}</label>
			<NcNoteCard id="fadenstack-development-warning"
				type="warning"
				:text="t('fadenstack_agent', 'Turns on the tools for the Nextcloud apps not listed under Other Nextcloud apps, and for workflow engines. They are untested, and some send content to other people. It also allows HTTP on localhost. Use it for testing only, never in production.')" />
			<p>{{ t('fadenstack_agent', 'Configure the Nextcloud origin in Fadenstack CORS. Only the configured server origin is allowed by this app.') }}</p>
			<NcButton type="submit" variant="primary" :disabled="saving">
				{{ t('fadenstack_agent', 'Save') }}
			</NcButton>
			<p role="status">
				{{ message }}
			</p>
		</form>

		<form class="fadenstack-settings" @submit.prevent="saveProviders">
			<h3>{{ t('fadenstack_agent', 'Other Nextcloud apps') }}</h3>
			<p>{{ t('fadenstack_agent', 'The agent works in Files. Here you can also let it work in these apps. Everything is off until you turn it on. Every change the agent proposes waits for the person\'s approval.') }}</p>
			<NcNoteCard v-if="!policyValid"
				type="error"
				:text="t('fadenstack_agent', 'The saved app settings cannot be read. Saving here replaces the settings of the apps listed below.')" />
			<fieldset v-for="(app, name) in apps" :key="name" class="fadenstack-settings-app">
				<legend>{{ appName(name) }}</legend>
				<label><input v-model="app.enabled" type="checkbox">{{ t('fadenstack_agent', 'The agent may read in {app}', { app: appName(name) }) }}</label>
				<label><input v-model="app.writesEnabled" type="checkbox" :disabled="!app.enabled">{{ t('fadenstack_agent', 'The agent may propose changes in {app}', { app: appName(name) }) }}</label>
				<template v-if="SENDING.includes(name)">
					<label><input v-model="app.sendEnabled"
						type="checkbox"
						:disabled="!app.enabled || !app.writesEnabled"
						:aria-describedby="`fadenstack-sending-help-${name}`">{{ t('fadenstack_agent', 'Allow sending') }}</label>
					<p :id="`fadenstack-sending-help-${name}`">
						{{ t('fadenstack_agent', 'The agent may send a mail or post a Talk message for people who turn on Send for me in their panel. Each message still waits for their Allow.') }}
					</p>
				</template>
				<label>{{ collectionLabel(name) }}<input v-model="app.collections" :required="app.enabled" :disabled="!app.enabled"></label>
				<label>{{ t('fadenstack_agent', 'Kind of data') }}
					<select v-model="app.sourceClass" :disabled="!app.enabled">
						<option value="standard">{{ t('fadenstack_agent', 'Normal') }}</option>
						<option value="protected">{{ t('fadenstack_agent', 'Protected (special categories; only with a Fadenstack server set up for them)') }}</option>
					</select>
				</label>
			</fieldset>
			<label>{{ t('fadenstack_agent', 'Your organisation\'s mail domains, separated by commas') }}<input v-model="domains" placeholder="example.org, example.com" aria-describedby="fadenstack-domains-help"></label>
			<p id="fadenstack-domains-help">
				{{ t('fadenstack_agent', 'Mail the agent writes to anyone outside these domains starts with a line saying it was drafted with AI. The sender\'s own domain always counts as inside.') }}
			</p>
			<NcButton type="submit" variant="primary" :disabled="providerSaving">
				{{ t('fadenstack_agent', 'Save') }}
			</NcButton>
			<p role="status">
				{{ providerMessage }}
			</p>
		</form>
	</div>
</template>

<style>
.fadenstack-settings { margin: 30px; max-width: 650px; }

.fadenstack-settings label { display: block; margin: 14px 0; }

/* A switch and its words on one line (Nextcloud's own styles put the checkbox on a line of its own). */
.fadenstack-settings label:has(> input[type=checkbox]) { display: flex; align-items: center; gap: 8px; }

.fadenstack-settings label > input[type=checkbox] { flex: none; margin: 0; }

.fadenstack-settings input:not([type=checkbox]),
.fadenstack-settings select { display: block; width: 100%; }

.fadenstack-settings-app { margin: 18px 0; padding: 4px 16px; border: 1px solid var(--color-border); border-radius: 12px; }

.fadenstack-settings-app legend { padding: 0 6px; font-weight: bold; }
</style>
