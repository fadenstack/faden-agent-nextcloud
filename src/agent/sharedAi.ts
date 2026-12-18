import { AgentDefinition, TimestampingPolicy, userStoreName } from '@fadenstack/agents'
import type { PlacementReport, ProvenancePolicy, RecordRequest, SignedRecord } from '@fadenstack/client'
import { LocalProvenanceBackend } from '@fadenstack/provenance'
import type { LocalProvenanceOptions, PlacementObserver, ProvenanceBackend } from '@fadenstack/provenance'
import contract from '../../contracts/nextcloud-agent.json'
import type { SharedAiPanelView } from '../integrations/nextcloud/relay.ts'
import type { Identity } from '../integrations/nextcloud/types.ts'

/**
 * Shared AI in the panel: the administrator's own AI service through the app's relay, with no Fadenstack server, no sign-in
 * and no token. It reads only in 0.2.0 (owner, 18 Dec 2026): the definition offers the contract's read tools, and the PHP
 * side refuses every write route and DAV write besides (SharedAiGate, the DAV guards).
 */

/** The AI service the administrator chose, when the panel runs with shared AI; undefined in server mode. */
export function sharedAiOf(config: Pick<Identity, 'aiMode' | 'sharedAi'>): SharedAiPanelView | undefined {
	return config.aiMode === 'shared' && config.sharedAi ? config.sharedAi : undefined
}

/** What the model is told on top of the contract's instructions: there is nothing to write with. */
export const SHARED_AI_INSTRUCTIONS = 'In this Nextcloud you only read. You have no tool that creates, changes, moves, deletes, '
	+ 'saves a draft, sends or posts, so do not offer one. When the person asks for such a change, say that the agent reads '
	+ 'only here, and give the text in your answer instead.'

/**
 * The empty chat's greeting and suggestions with shared AI: the contract's, without the one that writes a note, in the
 * panel's five languages (the SDK's chat picks `ui.languages.<tag>`).
 */
const SHARED_AI_UI = {
	greeting: 'I read your Nextcloud files. Ask me to find a document or check what it says.',
	suggestions: [
		'Find the latest supplier contract',
		'Show my ten most recently changed documents',
		'Summarize the selected document',
		'Search the selected document for "termination"',
		'What is in the selected folder?',
	],
	languages: {
		de: {
			greeting: 'Ich lese Ihre Nextcloud-Dateien. Bitten Sie mich, ein Dokument zu finden oder zu prüfen, was darin steht.',
			suggestions: [
				'Finde den neuesten Liefervertrag',
				'Zeige meine zehn zuletzt geänderten Dokumente',
				'Fasse das ausgewählte Dokument zusammen',
				'Durchsuche das ausgewählte Dokument nach „Kündigung“',
				'Was ist im ausgewählten Ordner?',
			],
		},
		fr: {
			greeting: 'Je lis vos fichiers Nextcloud. Demandez-moi de trouver un document ou de vérifier ce qu’il contient.',
			suggestions: [
				'Trouve le dernier contrat fournisseur',
				'Affiche mes dix documents modifiés le plus récemment',
				'Résume le document sélectionné',
				'Cherche « résiliation » dans le document sélectionné',
				'Que contient le dossier sélectionné ?',
			],
		},
		es: {
			greeting: 'Leo sus archivos de Nextcloud. Pídame que encuentre un documento o que compruebe lo que dice.',
			suggestions: [
				'Busca el contrato de proveedor más reciente',
				'Muestra mis diez documentos modificados más recientemente',
				'Resume el documento seleccionado',
				'Busca «rescisión» en el documento seleccionado',
				'¿Qué hay en la carpeta seleccionada?',
			],
		},
		'zh-Hans': {
			greeting: '我会读取您的 Nextcloud 文件。请让我查找文档，或核对文档中的内容。',
			suggestions: [
				'查找最新的供应商合同',
				'显示我最近修改的十个文档',
				'总结所选文档',
				'在所选文档中搜索“终止”',
				'所选文件夹里有什么？',
			],
		},
	},
}

/**
 * The agent's definition with shared AI: `contracts/nextcloud-agent.json`, with its read tools only. The SDK offers a host
 * tool only when the definition lists it (settleHostTools), and the panel adds only the tools of apps that are on, so a
 * switched-off app stays out as before.
 */
export function sharedAiDefinition(): AgentDefinition {
	return AgentDefinition.fromJson({
		...contract,
		version: {
			...contract.version,
			host_tool_contract: contract.version.host_tool_contract.filter((tool) => tool.risk === 'read'),
			ui: SHARED_AI_UI,
		},
	})
}

/** The tenant of the database the panel's marks are kept in; its user is the Nextcloud user id's hash. */
const MARKS_TENANT = 'nextcloud'

/**
 * The marks on what the person copies out of the chat with shared AI (review R1, Compliance's conditions of 17 Dec): the SDK's
 * own device backend (`LocalProvenanceBackend` and its `DeviceSigner`), in a database of this Nextcloud user's own. Its name
 * carries the SHA-256 of the user id, never the id, and the mark carries neither (condition 2). One key per browser profile,
 * Nextcloud address and Nextcloud user, made on first use and not extractable (ASVS 5.0 V11.4, V14.2).
 *
 * The backend is made once the hash is known: the builder is synchronous and WebCrypto is not. The policy does not wait for
 * it, so a browser without WebCrypto (plain http outside localhost) still gets the device's default policy: answers are
 * shown and copied, and a copy that could not be signed gets the panel's note (`unmarkedCopies`).
 *
 * Records are not time-stamped (`timestamping: false`): the page cannot reach the time-stamp authority (DigiCert answers over
 * plain http, Nextcloud's content policy), so records would wait in the queue for ever. Each carries the device's clock,
 * labelled `device-clock`.
 */
export class SharedAiMarks implements ProvenanceBackend {
	readonly #userId: string
	readonly #system: () => { name: string, version: string }
	readonly #options: LocalProvenanceOptions
	readonly #defaults = new LocalProvenanceBackend()
	#backend: Promise<LocalProvenanceBackend> | undefined

	constructor(userId: string, system: () => { name: string, version: string }, options: LocalProvenanceOptions = {}) {
		this.#userId = userId
		this.#system = system
		this.#options = options
	}

	/** Whose database: the tenant `nextcloud` and the user id's SHA-256 (hex). */
	async principal(): Promise<{ tenantId: string, userId: string }> {
		const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(this.#userId))
		return { tenantId: MARKS_TENANT, userId: [...new Uint8Array(digest)].map((b) => b.toString(16).padStart(2, '0')).join('') }
	}

	/** The SDK's device backend for this Nextcloud user (made on first use). */
	backend(): Promise<LocalProvenanceBackend> {
		if (!this.#backend) {
			const made = this.principal().then((principal) => new LocalProvenanceBackend(
				{ ...this.#options, timestamping: false, principal },
				{ system: this.#system, timestamping: () => TimestampingPolicy.off, principal: () => principal },
			))
			made.catch(() => {
				if (this.#backend === made) {
					this.#backend = undefined // try again next time
				}
			})
			this.#backend = made
		}
		return this.#backend
	}

	policy(): Promise<Required<ProvenancePolicy>> {
		return this.#defaults.policy()
	}

	async signRecord(request: RecordRequest, signal: AbortSignal): Promise<SignedRecord> {
		return (await this.backend()).signRecord(request, signal)
	}

	async reportPlacement(report: PlacementReport): Promise<void> {
		await (await this.backend()).reportPlacement(report)
	}

	/**
	 * "Remove my data": deletes this Nextcloud user's key, records and placement log in this browser; the next mark makes a new
	 * key. The SDK's own removal covers the standalone principal's databases, not this one. 1 when the database existed.
	 */
	async forget(factory: IDBFactory | undefined = globalThis.indexedDB): Promise<number> {
		this.#backend = undefined
		if (!factory) {
			return 0
		}
		const name = userStoreName('fadenstack-provenance', await this.principal())
		return new Promise((resolve, reject) => {
			const request = factory.deleteDatabase(name)
			request.onsuccess = (event) => resolve(((event as IDBVersionChangeEvent).oldVersion ?? 0) > 0 ? 1 : 0)
			request.onerror = () => reject(request.error ?? new Error('The browser could not delete the marks database.'))
			request.onblocked = () => reject(new Error('The marks database is open in another tab. Close it and try again.'))
		})
	}
}

/**
 * Sees each copy out of the chat that leaves without its mark (signing failed, or the HTML could not carry it), so the panel
 * can say so: no answer is copied out unmarked without a note. Code and what the policy exempts are not counted. It sees ids
 * and outcomes only, never what was copied.
 */
export function unmarkedCopies(onUnmarked: () => void): PlacementObserver {
	return {
		observe(placement) {
			if (placement.report.tool !== 'copy' || placement.exempt) {
				return
			}
			if (!placement.signed || placement.missing.some((layer) => layer.layer === 'metadata')) {
				onUnmarked()
			}
		},
	}
}
