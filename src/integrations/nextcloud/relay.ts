import { getRequestToken } from '@nextcloud/auth'
import { generateUrl } from '@nextcloud/router'
import { EndpointDialect } from '@fadenstack/client'
import type { EndpointReportData, ModelEndpoint } from '@fadenstack/client'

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
	kinds: string[]
	maxParallel: number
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
export function relayFetch(binding: string): typeof fetch {
	const root = relayRoot()
	return (input, init) => {
		const url = new URL(input instanceof Request ? input.url : String(input), window.location.href)
		if (url.origin !== root.origin || !url.pathname.startsWith(root.pathname) || url.search !== '' || url.hash !== '') {
			return Promise.reject(new TypeError('Shared AI requests go only to the relay.'))
		}
		const headers = new Headers(init?.headers)
		headers.set('requesttoken', getRequestToken() ?? '')
		headers.set('X-Fadenstack-Session', binding)
		return fetch(url, { ...init, headers, credentials: 'same-origin', redirect: 'manual' })
	}
}

/** The SDK endpoint for the relay, in the dialect of the administrator's kind of server. No key: the relay adds it. */
export function relayEndpoint(model: string, kind: string, binding: string): ModelEndpoint {
	return {
		baseUrl: relayBase(),
		model,
		dialect: EndpointDialect.named(kind),
		fetch: relayFetch(binding),
		// The relay is this Nextcloud: a Nextcloud on plain http in the local network is already how the page came.
		allowPlainHttpInLan: true,
	}
}
