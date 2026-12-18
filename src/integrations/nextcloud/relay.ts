import { getRequestToken } from '@nextcloud/auth'
import { generateUrl } from '@nextcloud/router'
import { EndpointDialect, EndpointReport } from '@fadenstack/client'
import type { EndpointReportData, FetchLike, ModelEndpoint } from '@fadenstack/client'

/**
 * Shared AI: the app's PHP relays every AI request to the service the administrator chose. The browser talks only to the
 * relay on Nextcloud's own origin; the relay holds the address, the key and the model (lib/SharedAi).
 */

/** What the settings page shows of shared AI. Never the key: only whether one is saved. */
export interface SharedAiAdminView {
	mode: 'server' | 'shared'
	enabled: boolean
	url: string
	model: string
	kind: string
	parallel: number
	local: boolean
	plainHttp: boolean
	keySaved: boolean
	check: Partial<EndpointReportData> | null
	/** What the relay said of SGLang's mark during the last check: the step its operator left out (Settings::watermarkMissing). */
	watermarkMissing?: WatermarkStep | null
	kinds: string[]
	maxParallel: number
}

/**
 * The step SGLang's operator left out for its mark: the flag `--enable-watermark`, or a key in `--watermark-config`. The relay
 * names it on an answer it sent without the request for the mark, after SGLang refused that request (lib/SharedAi).
 */
export type WatermarkStep = 'flag' | 'key'
const MISSING_HEADER = 'X-Fadenstack-Watermark-Missing'

/** The step the relay names on this answer; null on every other answer. */
export function watermarkMissingOf(response: Response): WatermarkStep | null {
	const value = response.headers.get(MISSING_HEADER)
	return value === 'flag' || value === 'key' ? value : null
}

/** The relay's two refusals when every place for a running answer is taken (lib/SharedAi/RelayProblem.php, Leases.php). */
export type RelayBusy = 'shared_ai_busy' | 'shared_ai_busy_self'
/**
 * The SDK's line for an endpoint's 429 (@fadenstack/client 0.3.3 endpointTransport.js), with the relay's code: it never
 * passes the relay's own words on. The panel shows its own sentence in its place; the SDK's translated "Try again in N s."
 * that may follow stays. Should a later SDK word the line differently, nothing matches and its own line shows again (the
 * panel test fails then); the match can go once the SDK hands the code over itself.
 */
const SDK_BUSY_LINE = /^The endpoint's rate limit applied \(429\): (shared_ai_busy(?:_self)?)(?=\s|$)/

/** The relay's busy code in a notice's text, and what follows it; null for every other notice. */
export function relayBusyOf(message: string): { code: RelayBusy, rest: string } | null {
	const found = SDK_BUSY_LINE.exec(message)
	return found ? { code: found[1] as RelayBusy, rest: message.slice(found[0].length).trim() } : null
}

/** What the panel gets of shared AI (Settings::panelView): the service's origin and host, the model, the kind. Never the key. */
export interface SharedAiPanelView {
	origin: string
	host: string
	model: string
	kind: string
	check: Partial<EndpointReportData> | null
}

/** The relay's root on this Nextcloud: the three probes are under it, the OpenAI routes under its v1. */
export function relayRoot(): URL {
	return new URL(generateUrl('/apps/fadenstack_agent/ai/'), window.location.origin)
}

/** The OpenAI base the SDK talks to, for example https://cloud.example.com/apps/fadenstack_agent/ai/v1. */
export function relayBase(): string {
	return new URL('v1', relayRoot()).href
}

/**
 * The fetch for the relay: the Nextcloud session (its cookie, request token and the panel's binding), and only for the
 * relay's own routes. The SDK asks for no cookies (`credentials: "omit"`), which is right for any other address; the relay
 * is Nextcloud itself and needs them. Nothing here goes anywhere else.
 */
export function relayFetch(binding: string, fetchImpl: FetchLike = (input, init) => fetch(input, init)): FetchLike {
	const root = relayRoot()
	return (input, init) => {
		const url = new URL(input instanceof Request ? input.url : String(input), window.location.href)
		if (url.origin !== root.origin || !url.pathname.startsWith(root.pathname) || url.search !== '' || url.hash !== '') {
			return Promise.reject(new TypeError('Shared AI requests go only to the relay.'))
		}
		const headers = new Headers(init?.headers)
		headers.set('requesttoken', getRequestToken() ?? '')
		headers.set('X-Fadenstack-Session', binding)
		return fetchImpl(url, { ...init, headers, credentials: 'same-origin', redirect: 'manual' })
	}
}

/**
 * The SDK endpoint for the relay, in the dialect of the administrator's kind of server. No key: the relay adds it. The panel
 * passes its own fetch, which checks the turn's scope first and then goes through `relayFetch`.
 */
export function relayEndpoint(model: string, kind: string, binding: string, fetchImpl?: FetchLike): ModelEndpoint {
	return {
		baseUrl: relayBase(),
		model,
		dialect: EndpointDialect.named(kind),
		fetch: (fetchImpl ?? relayFetch(binding)) as typeof fetch,
		// The relay is this Nextcloud: a Nextcloud on plain http in the local network is already how the page came.
		allowPlainHttpInLan: true,
	}
}

/** The administrator's last check, for the panel (pictures, tools, context length); undefined when there is none. */
export function relayReport(check: Partial<EndpointReportData> | null | undefined): EndpointReport | undefined {
	if (!check) {
		return undefined
	}
	try {
		return EndpointReport.fromJson(JSON.stringify(check))
	} catch {
		return undefined
	}
}
