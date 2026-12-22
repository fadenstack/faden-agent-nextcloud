import { builtInStrings, withStrings } from '@fadenstack/ui'
import type { UiStrings } from '@fadenstack/ui'

/**
 * The SDK's texts in every language it brings, with what is different in Nextcloud: a file write (the
 * "destructive" class) always needs the user's own approval of the exact proposal, also in Auto, and Nextcloud
 * keeps the file's earlier versions, so it is not "cannot be undone". A copy or a saved chat without its AI mark is
 * refused with the organisation's server also when the organisation does not require the mark (createAgent's
 * #markCopy), so "Not copied" and "Not saved" do not name the organisation. Everything else is the SDK's wording.
 */
const fileActions: Record<'en' | 'de' | 'es' | 'fr' | 'zh-Hans', { why: string, label: string, ask: string, auto: string, copyRefused: string, exportRefused: string }> = {
	en: {
		why: 'This action needs your individual approval.',
		label: 'Individual approval',
		ask: 'Approve file actions one at a time.',
		auto: 'Runs reading tools; file actions still need your individual approval.',
		copyRefused: 'Not copied: it could not be marked as AI-generated. Try again later.',
		exportRefused: 'Not saved: it could not be marked as AI-generated. Try again later.',
	},
	de: {
		why: 'Diese Dateiaktion benötigt Ihre einzelne Freigabe.',
		label: 'Einzelne Freigabe',
		ask: 'Dateiaktionen einzeln freigeben.',
		auto: 'Führt Lese-Tools aus; Dateiaktionen benötigen weiterhin Ihre einzelne Freigabe.',
		copyRefused: 'Nicht kopiert: Der Inhalt konnte nicht als KI-generiert gekennzeichnet werden. Versuchen Sie es später noch einmal.',
		exportRefused: 'Nicht gespeichert: Der Chat konnte nicht als KI-generiert gekennzeichnet werden. Versuchen Sie es später noch einmal.',
	},
	es: {
		why: 'Esta acción necesita su aprobación individual.',
		label: 'Aprobación individual',
		ask: 'Apruebe las acciones de archivos una por una.',
		auto: 'Ejecuta las herramientas de lectura; las acciones de archivos siguen necesitando su aprobación individual.',
		copyRefused: 'No se copió: no se pudo marcar como generado por IA. Inténtelo de nuevo más tarde.',
		exportRefused: 'No se guardó: no se pudo marcar como generado por IA. Inténtelo de nuevo más tarde.',
	},
	fr: {
		why: 'Cette action nécessite votre approbation individuelle.',
		label: 'Approbation individuelle',
		ask: 'Approuvez les actions sur les fichiers une par une.',
		auto: 'Exécute les outils de lecture ; les actions sur les fichiers nécessitent toujours votre approbation individuelle.',
		copyRefused: 'Non copié : le contenu n’a pas pu être marqué comme généré par IA. Réessayez plus tard.',
		exportRefused: 'Non enregistré : le contenu n’a pas pu être marqué comme généré par IA. Réessayez plus tard.',
	},
	'zh-Hans': {
		why: '此操作需要您单独审批。',
		label: '单独审批',
		ask: '逐一审批文件操作。',
		auto: '运行读取工具；文件操作仍需您单独审批。',
		copyRefused: '未复制：无法将其标记为人工智能生成的内容。请稍后重试。',
		exportRefused: '未保存：无法将其标记为人工智能生成的内容。请稍后重试。',
	},
}

function inNextcloud(base: UiStrings, words: typeof fileActions.en): UiStrings {
	return withStrings({
		approvalWhy: { ...base.approvalWhy, destructive: words.why },
		approvalClass: { ...base.approvalClass, destructive: words.label },
		toolClass: { ...base.toolClass, destructive: words.label },
		modes: {
			...base.modes,
			ask: { ...base.modes.ask, description: words.ask },
			auto: { ...base.modes.auto, description: words.auto },
		},
		copyRefused: words.copyRefused,
		exportRefused: words.exportRefused,
	}, base)
}

/** The languages the user can pick in the panel's settings. */
export const nextcloudLanguages: Readonly<Record<string, UiStrings>> = {
	...builtInStrings,
	en: inNextcloud(builtInStrings.en!, fileActions.en),
	de: inNextcloud(builtInStrings.de!, fileActions.de),
	es: inNextcloud(builtInStrings.es!, fileActions.es),
	fr: inNextcloud(builtInStrings.fr!, fileActions.fr),
	'zh-Hans': inNextcloud(builtInStrings['zh-Hans']!, fileActions['zh-Hans']),
}
