<script setup lang="ts">
import { computed, h, nextTick, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { ApprovalPart, NoticePart, ToolCallPart } from '@fadenstack/ui'
import { AgentAvatar, ChatPanel, Icon, MyDataSettings, NoticeView, StopEverythingButton, ToolCallView } from '@fadenstack/ui-vue'
import type { ChatTheme, PartRenderer } from '@fadenstack/ui-vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import '@fadenstack/ui-web/styles.css'
import type { NextcloudAgent } from '../agent/createAgent.ts'
import { useObservable } from '../agent/useObservable.ts'
import { HISTORY_TOOLS, WRITE_TOOLS } from '../integrations/nextcloud/tools.ts'
import { EXTENDED_FILES_MUTATIONS } from '../integrations/nextcloud/filesExtended.ts'
import { CALENDAR_MUTATIONS, CONTACTS_MUTATIONS, TASKS_MUTATIONS } from '../integrations/nextcloud/caldav.ts'
import { TABLES_MUTATIONS } from '../integrations/nextcloud/tables.ts'
import { DECK_MUTATIONS } from '../integrations/nextcloud/deck.ts'
import { MAIL_MUTATIONS, TALK_MUTATIONS } from '../integrations/nextcloud/mailTalk.ts'
import type { FileContext, SearchViewResults } from '../integrations/nextcloud/types.ts'
import { relayBusyOf } from '../integrations/nextcloud/relay.ts'
import NextcloudApproval from './NextcloudApproval.vue'
import ProvenanceNote from './ProvenanceNote.vue'
import { CONTENT_MUTATIONS } from '../providers/contentTools.ts'
import SearchResultsCard from './SearchResultsCard.vue'
import FolderResultsCard from './FolderResultsCard.vue'
import SharesResultsCard from './SharesResultsCard.vue'
import AgentfileResultsCard from './AgentfileResultsCard.vue'
import AssistantDetails from './AssistantDetails.vue'
import ActionHistory from './ActionHistory.vue'
import EngineConnections from './EngineConnections.vue'
import SendForMeSettings from './SendForMeSettings.vue'
import { currentEngineSurface } from '../workspace/engineSurface.ts'
import '../styles/nextcloud.css'

// `context` stays declared so the panel's binding does not fall through as an attribute; drop both after 8 Dec.
// eslint-disable-next-line vue/no-unused-properties
const props = defineProps<{ host: NextcloudAgent, context?: FileContext, loadingContext?: boolean, documentContext?: boolean, contextError?: string }>()
const emit = defineEmits<{ 'signed-out': [] }>()
const chat = props.host.chat
const version = useObservable(chat)
const attachmentVersion = ref(0)
// A chip toggle notifies its own public view model, not the chat. Subscribe without proxying SDK objects.
watch(() => {
	void version.value
	return props.host.contextAttachment
}, (attachment, _previous, cleanup) => {
	attachmentVersion.value = attachment?.version ?? 0
	if (attachment) {
		cleanup(attachment.subscribe(() => {
			attachmentVersion.value = attachment.version
		}))
	}
}, { immediate: true })
// Why the last answer was stopped: an earlier source of this chat may no longer be used (refusal.ts).
const refusal = computed(() => {
	void version.value
	return props.host.refusal
})
const composerContext = computed(() => {
	void version.value
	return props.host.selection.snapshot()
})
const displayContext = computed(() => {
	void version.value
	return chat.isBusy ? props.host.turnContext : composerContext.value
})
const engineSurface = computed(() => {
	void version.value
	return currentEngineSurface(document)
})
const engineTarget = computed(() => {
	void version.value
	return engineSurface.value?.state.target
})
const nativeContext = computed(() => {
	void version.value
	const app = props.host.workspace?.dependencies.guard.snapshot().app
	if (app === 'calendar') {
		return t('fadenstack_agent', 'Calendar view · Ask about an event by name.')
	}
	if (app === 'tasks') {
		return t('fadenstack_agent', 'Tasks view · Ask about a task by name.')
	}
	if (app === 'contacts') {
		return t('fadenstack_agent', 'Contacts view · Ask about a contact by name.')
	}
	if (app === 'tables') {
		return t('fadenstack_agent', 'Tables view · Ask about this table or a row by its content.')
	}
	if (app === 'deck') {
		return t('fadenstack_agent', 'Deck view · Ask about a card by name.')
	}
	if (app === 'mail') {
		return t('fadenstack_agent', 'Mail view · Read messages or prepare a draft. Sending needs your approval.')
	}
	if (app === 'spreed') {
		return t('fadenstack_agent', 'Talk view · Ask about this conversation or prepare a message.')
	}
	if (app === 'collectives') {
		return t('fadenstack_agent', 'Collectives view · Read the page hierarchy or prepare a page change. Body editing stays in the native app.')
	}
	if (app === 'forms') {
		return t('fadenstack_agent', 'Forms view · Prepare a private form or review a response before submitting it.')
	}
	if (app === 'notes') {
		return t('fadenstack_agent', 'Notes view · Read notes or create a new one. Switch native editors to Preview before an automatic refresh.')
	}
	if (app === 'bookmarks') {
		return t('fadenstack_agent', 'Bookmarks view · Read saved links or prepare a bookmark. Native URL fetching needs your approval.')
	}
	if (app === 'flow') {
		return t('fadenstack_agent', 'Personal Flow · Review blocked drafts or approve a rule change.')
	}
	if (app === 'windmill') {
		if (engineTarget.value) {
			return t('fadenstack_agent', 'Windmill target: {name} · Native editor unobservable.', { name: engineTarget.value.name })
		}
		return t('fadenstack_agent', 'Windmill workspace · Select a workflow target above to begin.')
	}
	if (app === 'n8n') {
		if (engineTarget.value) {
			return t('fadenstack_agent', 'n8n target: {name} · Native editor unobservable.', { name: engineTarget.value.name })
		}
		return t('fadenstack_agent', 'n8n workspace · Select a workflow target above to begin.')
	}
	return ''
})
const contextLabel = computed(() => {
	void version.value
	void attachmentVersion.value
	if (chat.isBusy && props.host.history.active) {
		return t('fadenstack_agent', 'Action')
	}
	if (chat.isBusy) {
		return t('fadenstack_agent', 'This response')
	}
	if (composerContext.value && !props.host.selectionIncluded) {
		return t('fadenstack_agent', 'Not included')
	}
	return t('fadenstack_agent', 'Next message')
})
const detailsOpen = ref(false)
const actionsOpen = ref(false)
const engineConnectionsOpen = ref(false)
// "Your data in this browser" (the SDK's control): its view model reads the stores once, then on each opening.
const myDataOpen = ref(false)
let myDataLoaded = false
function openMyData() {
	chat.setSettingsOpen(false)
	myDataOpen.value = true
	if (!myDataLoaded) {
		myDataLoaded = true
		void props.host.myData.load()
	}
}
// "Send for me (preview)": the person's own setting, shown when the administrator allows sending in Mail or Talk.
const sendForMeOpen = ref(false)
function openSendForMe() {
	chat.setSettingsOpen(false)
	sendForMeOpen.value = true
}
const detailsButton = ref<HTMLButtonElement>()
let detailsTrigger: HTMLElement | undefined
function openDetails(event: Event) {
	detailsTrigger = event.currentTarget instanceof HTMLElement ? event.currentTarget : undefined
	detailsOpen.value = true
}
async function closeDetails() {
	detailsOpen.value = false
	await nextTick()
	if (detailsTrigger?.isConnected) {
		detailsTrigger.focus()
	} else {
		detailsButton.value?.focus()
	}
}
// The SDK's panel in Nextcloud's own colours (styles/nextcloud.css maps its tokens onto the user's theme).
const theme = 'nextcloud' as ChatTheme

// Nextcloud's parts of an answer: a file write shows the exact proposal and is registered before it is
// allowed; a search shows its results as cards above the tool line. Everything else is the SDK's own view.
const renderers: PartRenderer[] = [
	// Shared AI is busy: the SDK's notice, with the panel's own sentence for the relay's code in place of its technical line.
	(part, strings) => {
		const busy = part instanceof NoticePart ? relayBusyOf(part.message) : null
		if (!busy) {
			return undefined
		}
		const own = busy.code === 'shared_ai_busy'
			? t('fadenstack_agent', 'Your question was not sent, because as many answers are already running as your administrator allows at one time.')
			: t('fadenstack_agent', 'One of your answers is still running in another tab or window, or on another device, so wait for it or stop it there.')
		const notice = part as NoticePart
		return h(NoticeView, { part: new NoticePart(notice.severity, notice.title, busy.rest ? `${own} ${busy.rest}` : own, notice.detail), strings })
	},
	(part, strings) => {
		if (part instanceof ApprovalPart && (((WRITE_TOOLS.has(part.toolName) || EXTENDED_FILES_MUTATIONS.has(part.toolName) || CALENDAR_MUTATIONS.has(part.toolName) || TASKS_MUTATIONS.has(part.toolName) || CONTACTS_MUTATIONS.has(part.toolName) || TABLES_MUTATIONS.has(part.toolName) || DECK_MUTATIONS.has(part.toolName) || MAIL_MUTATIONS.has(part.toolName) || TALK_MUTATIONS.has(part.toolName) || CONTENT_MUTATIONS.has(part.toolName)) && part.request.arguments.proposalId) || (HISTORY_TOOLS.has(part.toolName) && part.request.arguments.historyPreviewId))) {
			return h(NextcloudApproval, { part, strings, host: props.host })
		}
		if (part instanceof ToolCallPart && part.source === 'host' && part.state === 'succeeded') {
			const placement = props.host.placement(part)
			if (placement) {
				return [h(ToolCallView, { part, strings }), h(ProvenanceNote, { summary: placement, showExempt: props.host.chat.showUnmarkedNotice })]
			}
			const result = props.host.toolResult(part)
			if (result) {
				if (result.kind === 'nextcloud-agentfile-result') {
					return [h(AgentfileResultsCard, { result }), h(ToolCallView, { part, strings })]
				}
				if (result.kind === 'nextcloud-folder-overview') {
					return [h(FolderResultsCard, { result, host: props.host }), h(ToolCallView, { part, strings })]
				}
				if (result.kind === 'nextcloud-share-overview') {
					return [h(SharesResultsCard, { result, host: props.host }), h(ToolCallView, { part, strings })]
				}
				return [h(SearchResultsCard, { result: result as SearchViewResults, host: props.host }), h(ToolCallView, { part, strings })]
			}
		}
		return undefined
	},
]

function summarize() {
	if (chat.isBusy) {
		return
	}
	props.host.offerSelection(props.host.selection.snapshot())
	chat.setInput(t('fadenstack_agent', 'Summarize this document'))
	chat.requestComposerFocus()
}
// Esc belongs to the panel: it closes a menu, or stops the answer (the composer stops it), but never also the
// Nextcloud drawer around it, which closes on Esc.
function escape(event: KeyboardEvent) {
	if (event.key !== 'Escape') {
		return
	}
	event.stopPropagation()
	if (detailsOpen.value) {
		void closeDetails()
	} else if (engineConnectionsOpen.value) {
		engineConnectionsOpen.value = false
	} else if (myDataOpen.value) {
		myDataOpen.value = false
	} else if (sendForMeOpen.value) {
		sendForMeOpen.value = false
	} else if (actionsOpen.value) {
		actionsOpen.value = false
	} else if (chat.isSettingsOpen || chat.isModeMenuOpen || chat.isHistoryOpen) {
		chat.setSettingsOpen(false)
		chat.setModeMenuOpen(false)
		chat.setHistoryOpen(false)
	} else if (chat.isBusy) {
		props.host.stop()
	}
}
function signOut() {
	chat.setSettingsOpen(false)
	emit('signed-out')
}
// Shared AI: the administrator's AI service, which the sign after the title and the menu name (never the key).
const shared = props.host.sharedAi
const sharedSign = shared
	? t('fadenstack_agent', 'Standalone: own AI service at {host}, chosen by your administrator. Nextcloud passes what you send on to it, without a Fadenstack server.', { host: shared.host })
	: ''
// A copy that left without its AI mark (this browser could not sign it): the panel says so until the person closes the note.
const copyNoteSeen = ref(0)
const copyNoteOpen = computed(() => props.host.copyNotes.unmarked > copyNoteSeen.value)
// The app's source for everyone who uses it (AGPL-3.0 § 13): the public repository, in a new tab through the panel's
// link opener (no Referer, nothing added to the address). The SDK's About takes no links of an app's own.
const SOURCE_CODE = 'https://github.com/fadenstack/faden-agent-nextcloud'
function openSourceCode() {
	chat.setSettingsOpen(false)
	chat.openLink(SOURCE_CODE)
}
</script>

<template>
	<div class="fadenstack-chat-container">
		<ChatPanel class="fadenstack-chat"
			:chat="chat"
			:theme="theme"
			:part-renderers="renderers"
			@keydown="escape">
			<template v-if="shared" #title-extra>
				<span class="fadenstack-own-ai"
					role="note"
					:title="sharedSign"
					:aria-label="sharedSign">
					<Icon name="computer" :size="13" />
				</span>
			</template>
			<template #header-extra>
				<StopEverythingButton :stop="host.stopEverything" :theme="theme" />
				<button v-if="host.historyAvailable"
					type="button"
					class="fdn-icon-button"
					:aria-label="t('fadenstack_agent', 'Agent actions')"
					:title="t('fadenstack_agent', 'Agent actions')"
					:disabled="chat.isBusy"
					:aria-expanded="actionsOpen"
					aria-haspopup="dialog"
					@click="actionsOpen = true">
					<Icon name="page" :size="20" />
				</button>
				<button ref="detailsButton"
					type="button"
					class="fdn-icon-button"
					:aria-label="t('fadenstack_agent', 'Assistant details')"
					:aria-expanded="detailsOpen"
					aria-haspopup="dialog"
					:title="t('fadenstack_agent', 'Assistant details')"
					@click="openDetails">
					<AgentAvatar :size="24" />
				</button>
			</template>
			<template #settings-extra>
				<div v-if="shared" class="fdn-menu-note">
					{{ shared.host }}<br>{{ shared.model }} · {{ t('fadenstack_agent', 'Own AI service') }}
				</div>
				<div v-else class="fdn-menu-note">
					{{ host.config.serverUrl }}<br>{{ host.config.agent }} · {{ t('fadenstack_agent', 'Connected') }}
				</div>
				<button v-if="!shared && host.files.nativeProviders?.engineConnections"
					type="button"
					role="menuitem"
					class="fdn-menu-item"
					:disabled="chat.isBusy"
					@click="chat.setSettingsOpen(false); engineConnectionsOpen = true">
					<span class="fdn-menu-check" />
					<span class="fdn-menu-label">{{ t('fadenstack_agent', 'Workflow connections') }}</span>
				</button>
				<button type="button"
					role="menuitem"
					class="fdn-menu-item"
					aria-haspopup="dialog"
					@click="openMyData">
					<span class="fdn-menu-check" />
					<span class="fdn-menu-label">{{ chat.strings.myDataTitle }}</span>
				</button>
				<button v-if="host.config.sendForMe?.available && host.files.sendForMe"
					type="button"
					role="menuitem"
					class="fdn-menu-item"
					aria-haspopup="dialog"
					@click="openSendForMe">
					<span class="fdn-menu-check" />
					<span class="fdn-menu-label">{{ t('fadenstack_agent', 'Send for me (preview)') }}</span>
				</button>
				<button type="button"
					role="menuitem"
					class="fdn-menu-item"
					:aria-label="`${t('fadenstack_agent', 'Source code (AGPL-3.0)')} ${chat.strings.opensInNewTab}`"
					@click="openSourceCode">
					<span class="fdn-menu-check" />
					<span class="fdn-menu-label">{{ t('fadenstack_agent', 'Source code (AGPL-3.0)') }}</span>
					<Icon name="external" :size="12" />
				</button>
				<button v-if="!shared"
					type="button"
					role="menuitem"
					class="fdn-menu-item"
					@click="signOut">
					<span class="fdn-menu-check" />
					<span class="fdn-menu-label">{{ t('fadenstack_agent', 'Sign out') }}</span>
				</button>
			</template>
			<template #sign-in>
				<div class="fdn-banner" role="alert">
					{{ t('fadenstack_agent', 'Your sign-in expired. Sign in again.') }}
					<button type="button" class="fdn-link" @click="emit('signed-out')">
						{{ t('fadenstack_agent', 'Sign in') }}
					</button>
				</div>
			</template>
			<template #context-bar>
				<p v-if="contextError" class="fdn-banner fadenstack-context-error" role="alert">
					{{ contextError }}
				</p>
				<p v-if="refusal" class="fdn-banner fadenstack-refusal" role="alert">
					{{ refusal }}
				</p>
				<div v-if="copyNoteOpen" class="fdn-banner fadenstack-copy-note" role="alert">
					<span>{{ t('fadenstack_agent', 'This copy has no AI mark, because this browser could not sign it. Say that the text was made with AI where you use it.') }}</span>
					<button type="button" class="fdn-link" @click="copyNoteSeen = host.copyNotes.unmarked">
						{{ t('fadenstack_agent', 'Close') }}
					</button>
				</div>
				<div class="fdn-context-bar fadenstack-context" :data-version="version">
					<span class="fadenstack-context-label">{{ contextLabel }}</span>
					<span v-if="loadingContext && !chat.isBusy" class="fdn-status"><span class="fdn-spinner" />{{ t('fadenstack_agent', 'Checking file context…') }}</span>
					<span v-else-if="host.history.active" class="fadenstack-context-target">{{ host.history.target || t('fadenstack_agent', 'Checking saved change…') }}</span>
					<button v-else-if="displayContext"
						type="button"
						class="fadenstack-context-target"
						:title="displayContext.file.path"
						:aria-label="t('fadenstack_agent', 'Context details: {name}', { name: displayContext.file.name })"
						@click="openDetails">
						<Icon :name="displayContext.file.folder ? 'book' : 'page'" :size="16" />
						<span>{{ displayContext.file.name }}</span>
					</button>
					<button v-else-if="engineTarget"
						type="button"
						class="fadenstack-context-target"
						:title="engineTarget.reference"
						:aria-label="t('fadenstack_agent', 'Workflow target details: {name}', { name: engineTarget.name })"
						@click="openDetails">
						<Icon name="page" :size="16" />
						<span>{{ engineTarget.name }}</span>
					</button>
					<span v-else-if="nativeContext" class="fdn-muted">{{ nativeContext }}</span>
					<span v-else class="fdn-muted">{{ chat.isBusy ? t('fadenstack_agent', 'No file included in this response.') : t('fadenstack_agent', 'Search files or choose a file in Files.') }}</span>
				</div>
				<div v-if="documentContext && displayContext" class="fdn-context-bar fdn-muted fadenstack-context-note">
					{{ displayContext.file.name.toLowerCase().endsWith('.whiteboard') ? t('fadenstack_agent', 'Saved Whiteboard scene. Unsaved canvas edits are excluded.') : t('fadenstack_agent', 'Saved document context. Save edits before sending.') }}
				</div>
			</template>
			<template #composer-accessory>
				<button v-if="composerContext"
					type="button"
					class="fdn-icon-button fdn-small"
					:title="t('fadenstack_agent', 'Summarize this document')"
					:aria-label="t('fadenstack_agent', 'Summarize this document')"
					:disabled="chat.isBusy"
					@click="summarize">
					<Icon name="page" :size="16" />
				</button>
			</template>
		</ChatPanel>
		<ActionHistory v-if="actionsOpen" :host="host" @close="actionsOpen = false" />
		<NcDialog v-if="myDataOpen"
			:open="true"
			:name="chat.strings.myDataTitle"
			@update:open="myDataOpen = $event; chat.requestComposerFocus()">
			<div class="fadenstack-my-data">
				<MyDataSettings :settings="host.myData" :theme="theme" />
			</div>
		</NcDialog>
		<SendForMeSettings v-if="sendForMeOpen && host.files.sendForMe"
			:api="host.files.sendForMe"
			:initial="host.config.sendForMe"
			@close="sendForMeOpen = false; chat.requestComposerFocus()" />
		<EngineConnections v-if="!shared && engineConnectionsOpen && host.files.nativeProviders"
			:api="host.files.nativeProviders"
			@close="engineConnectionsOpen = false; chat.requestComposerFocus()" />
		<AssistantDetails v-if="detailsOpen"
			:title="chat.title"
			:server-url="host.config.serverUrl"
			:agent="host.config.agent"
			:shared-ai="shared"
			:context="displayContext"
			:document-context="documentContext"
			:engine-target="engineTarget"
			:engine-workspace="!!engineSurface"
			@close="closeDetails" />
	</div>
</template>

<style>
.fadenstack-chat-container { display: flex; flex-direction: column; min-height: 0; height: 100%; }

.fadenstack-panel .fadenstack-context { display: flex; align-items: center; flex-wrap: wrap; gap: 4px 8px; padding: 8px 14px; }

.fadenstack-context-label { color: var(--color-text-maxcontrast); font-size: var(--font-size-small, 13px); flex-shrink: 0; }

.fadenstack-panel .fadenstack-context-target { display: inline-flex; align-items: center; gap: 6px; min-width: 0; max-width: 100%; border: 0; padding: 4px; background: transparent; color: var(--color-primary-element); text-align: start; }

.fadenstack-context-target span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

.fadenstack-panel .fadenstack-context-note { padding-block-start: 0; font-size: var(--font-size-small, 13px); }

.fadenstack-own-ai { display: inline-flex; align-items: center; height: 20px; padding: 0 6px; border: 1px solid var(--color-border); border-radius: 12px; color: var(--color-text-maxcontrast); }

.fadenstack-copy-note { display: flex; align-items: flex-start; justify-content: space-between; gap: 8px; }
</style>
