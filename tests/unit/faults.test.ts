import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, markRaw, nextTick } from 'vue'
import axios from '@nextcloud/axios'
import { ApprovalPart, ToolCallPart } from '@fadenstack/ui'
import { FakeGateway } from '../helpers/gateway071.ts'
import AgentChat from '../../src/components/AgentChat.vue'
import { NextcloudAgent } from '../../src/agent/createAgent.ts'
import { createRuntime } from '../../src/agent/runtime.ts'
import { NextcloudFiles, NextcloudRequestError } from '../../src/integrations/nextcloud/files.ts'
import type { DavCreatePlan, DavFolderCreatePlan, FileApi, FileContext, Identity, Proposal } from '../../src/integrations/nextcloud/types.ts'
import { TURN_TEST_TIMEOUT_MS, until } from '../helpers/until.ts'
// These tests run whole agent turns; a turn takes longer on a busy machine (tests/helpers/until.ts).
vi.setConfig({ testTimeout: TURN_TEST_TIMEOUT_MS })

/**
 * Release-gate fault tests for the browser side. Three fault classes, one per group below.
 *
 * Nextcloud fails (N3): a write times out after it was sent, a write answers with a body that is not JSON, a read
 * answers 500 or 502. The panel must say what it knows (uncertain, not failed-and-retryable), must not retry on its
 * own, and must not show a raw parser error.
 *
 * The Fadenstack server fails mid-turn (N4): 5xx, a reset connection, a timeout. The turn ends with an error, the
 * person's text stays recoverable, and no tool runs.
 *
 * The person leaves mid-request (R3, R6): sign-out while a model call or a tool call is in flight, and the page
 * closing (pagehide) while an approval card is open. No tool runs, nothing is proposed or committed afterwards.
 *
 * OWASP ASVS 5.0: V16.5 (error handling: no raw internals, fail closed), V13 (outbound connections: timeouts, no
 * silent retry of a write), V2.3 (business logic: a flow is not repeated or skipped by a failure).
 */

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), put: vi.fn(), post: vi.fn(), delete: vi.fn(), request: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path: string) => `${location.origin}${path}`,
	generateRemoteUrl: (name: string) => `${location.origin}/remote.php/${name}/`,
}))
vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'token-test' }))

const identity: Identity = { userId: 'alice', binding: 'binding', enabled: true, serverUrl: 'https://faden.test', agent: 'nc', development: false }
const selected: FileContext = { id: 'opaque-context', parentId: 1, expires: 9999999999, file: { id: 2, name: 'source.md', path: '/source.md', etag: 'revision-1', mime: 'text/markdown', size: 11, folder: false, permissions: 31, url: 'https://cloud.test/f/2' } }
const CREATE_CALL = { id: 'create', name: 'nc_create_text_file', arguments: { filename: 'Draft.md', content: 'Synthetic draft' } }
const READ_CALL = { id: 'read', name: 'nc_read_file', arguments: {} }
const TYPED = 'Please summarise the included file'
const READ_OK = { file: selected.file, text: 'Source text', partial: false, totalCharacters: 11, processedCharacters: 11 }

function agentFixture(options: ConstructorParameters<typeof FakeGateway>[0] = {}, wrap?: (send: typeof fetch) => typeof fetch, fileChanges: Partial<FileApi> = {}) {
	const gateway = new FakeGateway({
		agents: [{
			slug: 'nc',
			version: 1,
			contract: [
				{ name: 'nc_get_selected_file', risk: 'read' }, { name: 'nc_read_file', risk: 'read' }, { name: 'nc_list_folder', risk: 'read' },
				{ name: 'nc_create_text_file', risk: 'write' }, { name: 'nc_update_text_file', risk: 'write' },
			],
		}],
		users: [{ email: 'alice', password: 'test', agents: ['nc'] }],
		...options,
	})
	const files: FileApi = {
		identity: vi.fn(async () => identity),
		assertIdentity: vi.fn(async () => {}),
		select: vi.fn(async () => selected),
		read: vi.fn(async () => ({ file: selected.file, text: 'Source text', partial: false, totalCharacters: 11, processedCharacters: 11 })),
		pdf: vi.fn(async () => new Uint8Array()),
		list: vi.fn(async () => ({ folder: { ...selected.file, folder: true }, files: [], partial: false })),
		propose: vi.fn(async (contextId, args) => ({ id: 'proposal', contextId, ...args, target: '/summary.md', before: null }) satisfies Proposal),
		approve: vi.fn(async () => {}),
		commit: vi.fn(async () => ({ operation: 'create', file: { ...selected.file, id: 3, name: 'summary.md' } })),
		cancelProposal: vi.fn(async () => {}),
		...fileChanges,
	}
	const fetchImpl = wrap ? wrap(gateway.fetch) : gateway.fetch
	return { gateway, files, host: new NextcloudAgent(identity, files, fetchImpl) }
}
/** A promise the test settles by hand, so a call stays in flight for as long as the test needs. */
function deferred<T = void>() {
	let resolve!: (value: T) => void
	const promise = new Promise<T>((done) => { resolve = done })
	return { promise, resolve }
}
const isModelCall = (input: RequestInfo | URL) => new URL(String(input)).pathname.endsWith('/chat/completions')
const toolParts = (host: NextcloudAgent) => host.chat.turns.flatMap(t => [...t.parts]).filter((p): p is ToolCallPart => p instanceof ToolCallPart)
const approvalParts = (host: NextcloudAgent) => host.chat.turns.flatMap(t => [...t.parts]).filter((p): p is ApprovalPart => p instanceof ApprovalPart)

// ---- Nextcloud routes, called directly --------------------------------------------------------------------------------

const historyIdentity: Identity = { ...identity, historyEnabled: true, development: true }
const folderPlan: DavFolderCreatePlan = {
	kind: 'dav-create-folder', receiptId: 'folder-prop-1', dav_path: '/files/alice/Team-Docs/Fresh', parent_resource_id: 'nextcloud:files:50',
	parent_path: '/Team-Docs', parent_etag: 'parent-etag-1', name: 'Fresh', target: '/Team-Docs/Fresh',
}
const filePlan: DavCreatePlan = {
	kind: 'dav-create', receiptId: 'receipt-1', dav_path: '/files/alice/Team-Docs/fresh.md', parent_resource_id: 'nextcloud:files:50',
	parent_path: '/Team-Docs', parent_etag: 'parent-etag-1', content: 'Synthetic content',
}
const parentFolder = { id: 50, name: 'Team-Docs', path: '/Team-Docs', etag: 'parent-etag-1', folder: true, permissions: 31 }

/** Nextcloud answers the commit with a creation plan and the parent lookup with the parent folder; the PUT or MKCOL is the test's. */
function planRoutes(plan: DavFolderCreatePlan | DavCreatePlan, who: Identity = historyIdentity) {
	vi.mocked(axios.get).mockResolvedValue({ data: who } as never)
	vi.mocked(axios.post).mockImplementation((async (url: string) => {
		if (url.includes('/commit')) return { data: plan }
		if (url.includes('/search/resolve')) return { data: [parentFolder] }
		throw new Error(`Unexpected POST url: ${url}`)
	}) as never)
}
const timeoutError = () => new DOMException('The operation timed out.', 'TimeoutError')
const nextcloudHttpError = (status: number, data: unknown) => Object.assign(new Error(`Request failed with status code ${status}`), { response: { status, data } })

describe('N3: Nextcloud fails during a write or a read', () => {
	beforeEach(() => {
		vi.mocked(axios.get).mockReset()
		vi.mocked(axios.post).mockReset()
		vi.mocked(axios.put).mockReset()
		// No test of this group reaches a network: a call that is not stubbed fails at once.
		vi.stubGlobal('fetch', vi.fn(async () => { throw new TypeError('No network in unit tests.') }))
	})
	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('N3a: a folder create whose MKCOL timed out after it was sent is reported as ambiguous, claims no success and is not sent again', async () => {
		const nativeFetch = vi.fn<typeof fetch>().mockRejectedValue(timeoutError())
		const files = new NextcloudFiles(identity, nativeFetch)
		planRoutes(folderPlan, identity)
		const outcome = await files.commitFolderCreate('folder-prop-1')
		expect(outcome.outcome).toBe('ambiguous')
		expect(outcome.message).toContain('could not be confirmed')
		expect(outcome.message).toContain('Inspect the destination')
		expect(nativeFetch).toHaveBeenCalledTimes(1)
		expect(vi.mocked(axios.post).mock.calls.some(([url]) => String(url).includes('/files/folder/finish'))).toBe(false)
	})
	it('N3a: a text file create whose PUT timed out after it was sent is reported as unconfirmed, not as a plain failure, and is not sent again', async () => {
		// The plain commit route (no History): the plan comes from axios, the PUT is the call that times out.
		const files = new NextcloudFiles(identity)
		planRoutes(filePlan, identity)
		vi.mocked(axios.put).mockRejectedValue(Object.assign(new Error('timeout of 20000ms exceeded'), { code: 'ECONNABORTED' }))
		const error = await files.commit('a'.repeat(48)).then(() => undefined, (reason: unknown) => reason as Error)
		expect(error).toBeInstanceOf(Error)
		// The PUT may have reached Nextcloud: the words must tell the person to look before trying again.
		expect(error!.message).toMatch(/could not be confirmed|not confirmed|inspect|check whether/i)
		expect(axios.put).toHaveBeenCalledTimes(1)
		expect(vi.mocked(axios.post).mock.calls.some(([url]) => String(url).includes('/creations/finish'))).toBe(false)
	})
	it('N3a: a commit whose answer timed out is not sent again by the panel', async () => {
		const send = vi.fn<typeof fetch>().mockRejectedValue(timeoutError())
		vi.stubGlobal('fetch', send)
		vi.mocked(axios.get).mockResolvedValue({ data: historyIdentity } as never)
		const files = new NextcloudFiles(historyIdentity)
		files.setCloudIdentity(async () => 'cloud-token')
		await expect(files.post('/proposals/proposal/commit', {})).rejects.toBeDefined()
		expect(send).toHaveBeenCalledTimes(1)
	})

	it('N3b: a write answered 200 with an HTML body fails with a plain sentence, not a raw parser error, and is not taken for success', async () => {
		const send = vi.fn<typeof fetch>(async () => new Response('<html><body>Maintenance mode</body></html>', { status: 200, headers: { 'Content-Type': 'text/html' } }))
		vi.stubGlobal('fetch', send)
		vi.mocked(axios.get).mockResolvedValue({ data: historyIdentity } as never)
		const files = new NextcloudFiles(historyIdentity)
		files.setCloudIdentity(async () => 'cloud-token')
		const outcome = await files.post('/proposals/proposal/approve', {}).then((value) => ({ value }), (error: unknown) => ({ error: error as Error }))
		expect(outcome).not.toHaveProperty('value')
		const error = (outcome as { error: Error }).error
		expect(error).not.toBeInstanceOf(SyntaxError)
		expect(error.message).not.toMatch(/JSON|Unexpected|<html|token/i)
		expect(send).toHaveBeenCalledTimes(1)
	})
	it('N3b: a write answered 502 with an HTML body keeps the status for the person and is not read as JSON', async () => {
		const send = vi.fn<typeof fetch>(async () => new Response('<html><body>Bad Gateway</body></html>', { status: 502, headers: { 'Content-Type': 'text/html' } }))
		vi.stubGlobal('fetch', send)
		vi.mocked(axios.get).mockResolvedValue({ data: historyIdentity } as never)
		const files = new NextcloudFiles(historyIdentity)
		files.setCloudIdentity(async () => 'cloud-token')
		const error = await files.post('/proposals/proposal/commit', {}).then(() => undefined, (reason: unknown) => reason as Error)
		expect(error).toBeInstanceOf(Error)
		expect(error).not.toBeInstanceOf(SyntaxError)
		expect(error!.message).not.toMatch(/JSON|Unexpected|<html/i)
		expect(send).toHaveBeenCalledTimes(1)
	})

	it.each([[500, { message: 'Internal Server Error' }], [502, '<html>Bad Gateway</html>']])('N3c: a read answered %i fails once with a clean error and is not retried', async (status, data) => {
		vi.mocked(axios.post).mockRejectedValue(nextcloudHttpError(status, data))
		const files = new NextcloudFiles(identity)
		const error = await files.read('opaque-context').then(() => undefined, (reason: unknown) => reason as NextcloudRequestError)
		expect(error).toBeInstanceOf(NextcloudRequestError)
		expect(error!.status).toBe(status)
		expect(error!.name).toBe('NextcloudServerError')
		expect(error!.message).not.toMatch(/<html/i)
		expect(axios.post).toHaveBeenCalledTimes(1)
	})
	it.each([500, 502])('N3c: a turn whose file read answers %i shows the failed tool, reads once and proposes nothing', async (status) => {
		let round = 0
		const read = vi.fn<FileApi['read']>().mockResolvedValueOnce(READ_OK).mockRejectedValue(new NextcloudRequestError(status, 'Nextcloud could not read the file.'))
		const { host, files, gateway } = agentFixture({ model: () => ++round === 1 ? { toolCalls: [READ_CALL] } : { text: 'The file could not be read.' } }, undefined, { read })
		try {
			await host.signIn('alice', 'test'); host.offerSelection(await host.selection.select(2))
			await host.send('Summarise the file')
			expect(read).toHaveBeenCalledTimes(2)
			expect(toolParts(host).map(part => part.state)).toEqual(['failed'])
			expect(host.chat.turns.at(-1)!.state).toBe('completed')
			expect(gateway.modelCalls).toHaveLength(2)
			expect(files.propose).not.toHaveBeenCalled()
			expect(files.commit).not.toHaveBeenCalled()
		} finally { host.stop(); await host.dispose() }
	})
})

// ---- The Fadenstack server fails during a turn -------------------------------------------------------------------------

const serverFaults: [string, () => Response | Promise<Response>][] = [
	['answers 503', () => Response.json({ detail: 'Service unavailable' }, { status: 503 })],
	['answers 502 with an HTML page', () => new Response('<html>Bad Gateway</html>', { status: 502, headers: { 'Content-Type': 'text/html' } })],
	['resets the connection', () => { throw new TypeError('Failed to fetch') }],
	['times out', () => { throw timeoutError() }],
]
/** Wraps the gateway so that its model calls from the `from`-th on fail the given way; everything else is answered normally. */
function failingModel(from: number, fault: () => Response | Promise<Response>) {
	const attempts = { model: 0, failed: 0 }
	const wrap = (send: typeof fetch): typeof fetch => async (input, init) => {
		if (isModelCall(input) && ++attempts.model >= from) {
			attempts.failed++
			return fault()
		}
		return send(input, init)
	}
	return { wrap, attempts }
}

describe('N4: the Fadenstack server fails in the middle of a turn', () => {
	it.each(serverFaults)('the server %s on the first model call: the turn ends with an error, the typed text is kept for Edit and resend, no tool runs', async (_name, fault) => {
		const { wrap, attempts } = failingModel(1, fault)
		const { host, files, gateway } = agentFixture({ model: () => ({ toolCalls: [READ_CALL, CREATE_CALL] }) }, wrap)
		try {
			await host.signIn('alice', 'test'); host.offerSelection(await host.selection.select(2))
			host.chat.setInput(TYPED)
			await host.send(TYPED)
			const turn = host.chat.turns.at(-1)!
			expect(turn.state).toBe('failed')
			expect(turn.errorMessage).toBeTruthy()
			expect(turn.errorMessage).not.toMatch(/TypeError|DOMException|Failed to fetch/i)
			expect(host.chat.isBusy).toBe(false)
			// The draft lives in the failed turn: the composer is emptied when the message goes, "Edit and resend" puts it back.
			expect(turn.userText).toBe(TYPED)
			expect(turn.canEdit).toBe(true)
			turn.edit()
			expect(host.chat.input).toBe(TYPED)
			// No tool, no proposal, no card, and no unbounded retry loop.
			// The one read there may be is the included file the panel attaches before the model is asked; no tool read follows.
			expect(vi.mocked(files.read).mock.calls.length).toBeLessThanOrEqual(1)
			expect(toolParts(host)).toEqual([])
			expect(approvalParts(host)).toEqual([])
			expect(files.propose).not.toHaveBeenCalled()
			expect(files.commit).not.toHaveBeenCalled()
			expect(gateway.dispatchChecks).toHaveLength(0)
			expect(gateway.modelCalls).toHaveLength(0)
			expect(attempts.failed).toBeLessThanOrEqual(3)
		} finally { host.stop(); await host.dispose() }
	})
	it('the server answers 502 with an HTML page: the turn fails, and the panel shows the error as text, never as markup', async () => {
		// The page's words reach the turn's error as the SDK passes them on, tags included: a limit of 0.2.0, named in the G2
		// record. What must hold is that the panel draws them as text, so nothing of the page is parsed or run.
		const { wrap } = failingModel(1, serverFaults[1]![1])
		const { host } = agentFixture({ model: () => ({ text: 'Unused' }) }, wrap)
		const root = document.createElement('div')
		document.body.append(root)
		let app: ReturnType<typeof createApp> | undefined
		try {
			await host.signIn('alice', 'test')
			await host.send(TYPED)
			const turn = host.chat.turns.at(-1)!
			expect(turn.state).toBe('failed')
			expect(turn.errorMessage).toBeTruthy()
			app = createApp(AgentChat, { host: markRaw(host) })
			app.mount(root)
			await nextTick()
			expect(root.textContent).toContain(turn.errorMessage!)
			expect(root.querySelector('script, iframe, img, object, embed')).toBeNull()
		} finally { app?.unmount(); root.remove(); host.stop(); await host.dispose() }
	})
	it('the server answers 502 on the model call after a read: the read ran once, the turn ends with an error, nothing is proposed or committed', async () => {
		let round = 0
		const { wrap, attempts } = failingModel(2, serverFaults[1]![1])
		const { host, files } = agentFixture({ model: () => ++round === 1 ? { toolCalls: [READ_CALL] } : { toolCalls: [CREATE_CALL] } }, wrap)
		try {
			await host.signIn('alice', 'test'); host.offerSelection(await host.selection.select(2))
			host.chat.setInput(TYPED)
			await host.send(TYPED)
			const turn = host.chat.turns.at(-1)!
			expect(turn.state).toBe('failed')
			expect(turn.errorMessage).toBeTruthy()
			expect(turn.userText).toBe(TYPED)
			expect(files.read).toHaveBeenCalledTimes(2)
			expect(approvalParts(host)).toEqual([])
			expect(files.propose).not.toHaveBeenCalled()
			expect(files.commit).not.toHaveBeenCalled()
			expect(attempts.failed).toBeLessThanOrEqual(3)
		} finally { host.stop(); await host.dispose() }
	})
})

// ---- The person signs out or leaves ------------------------------------------------------------------------------------

describe('R3: sign-out while a model call or a tool call is in flight', () => {
	it('sign-out during a model call: when the call answers later with a write, no tool runs and nothing is proposed', async () => {
		const gate = deferred()
		let entered = false
		const { host, files, gateway } = agentFixture({ model: async () => { entered = true; await gate.promise; return { toolCalls: [CREATE_CALL] } } })
		await host.signIn('alice', 'test'); host.offerSelection(await host.selection.select(2))
		const work = host.send('Create a draft').catch(() => {})
		await until(() => expect(entered).toBe(true))
		await host.dispose()
		gate.resolve()
		await work
		expect(files.propose).not.toHaveBeenCalled()
		expect(files.approve).not.toHaveBeenCalled()
		expect(files.commit).not.toHaveBeenCalled()
		expect(toolParts(host)).toEqual([])
		expect(approvalParts(host)).toEqual([])
		expect(gateway.dispatchChecks.filter(check => check.name === 'nc_create_text_file')).toEqual([])
		expect(host.chat.isBusy).toBe(false)
	})
	it('sign-out during a file read: when the read returns, the model is not asked again and no write is proposed or committed', async () => {
		const reading = deferred<Awaited<ReturnType<FileApi['read']>>>()
		let round = 0
		const read = vi.fn<FileApi['read']>().mockResolvedValueOnce(READ_OK).mockImplementationOnce(() => reading.promise)
		const { host, files, gateway } = agentFixture({ model: () => ++round === 1 ? { toolCalls: [READ_CALL] } : { toolCalls: [CREATE_CALL] } }, undefined, { read })
		await host.signIn('alice', 'test'); host.offerSelection(await host.selection.select(2))
		const work = host.send('Read it and write a summary').catch(() => {})
		await until(() => expect(read).toHaveBeenCalledTimes(2))
		await host.dispose()
		reading.resolve(READ_OK)
		await work
		expect(read).toHaveBeenCalledTimes(2)
		expect(gateway.modelCalls).toHaveLength(1)
		expect(files.propose).not.toHaveBeenCalled()
		expect(files.approve).not.toHaveBeenCalled()
		expect(files.commit).not.toHaveBeenCalled()
		expect(approvalParts(host)).toEqual([])
		expect(host.chat.isBusy).toBe(false)
	})
	it('sign-out while an approval card is open cancels the proposal and commits nothing, even if the card is answered afterwards', async () => {
		const { host, files } = agentFixture({ model: () => ({ toolCalls: [CREATE_CALL] }) })
		await host.signIn('alice', 'test'); host.offerSelection(await host.selection.select(2))
		const work = host.send('Create a draft').catch(() => {})
		const part = await until(() => {
			const open = approvalParts(host).find(p => p.isPending)
			expect(open).toBeDefined()
			return open!
		}, { chat: host.chat })
		await host.dispose()
		await host.approve(part).catch(() => {})
		await work
		expect(files.cancelProposal).toHaveBeenCalledWith('proposal')
		expect(part.isPending).toBe(false)
		expect(files.commit).not.toHaveBeenCalled()
	})
})

describe('R6: the page closes while an approval card is open', () => {
	beforeEach(() => {
		vi.spyOn(NextcloudFiles.prototype, 'assertIdentity').mockResolvedValue()
		vi.spyOn(NextcloudFiles.prototype, 'select').mockResolvedValue(selected)
		vi.spyOn(NextcloudFiles.prototype, 'read').mockResolvedValue(READ_OK)
		// The file's own metadata, which the panel looks up through the search route before it reads.
		vi.mocked(axios.post).mockReset()
		vi.mocked(axios.post).mockImplementation((async (url: string) => {
			if (url.includes('/search/resolve')) return { data: [selected.file] }
			throw new Error(`Unexpected POST url: ${url}`)
		}) as never)
		vi.spyOn(NextcloudFiles.prototype, 'propose').mockImplementation(async (contextId, args) => ({ id: 'proposal', contextId, ...args, target: '/summary.md', before: null }) satisfies Proposal)
		vi.spyOn(NextcloudFiles.prototype, 'approve').mockResolvedValue()
		vi.spyOn(NextcloudFiles.prototype, 'cancelProposal').mockResolvedValue()
		vi.spyOn(NextcloudFiles.prototype, 'commit').mockResolvedValue({ operation: 'create', file: { ...selected.file, id: 3, name: 'summary.md' } })
	})
	afterEach(() => {
		vi.restoreAllMocks()
		vi.unstubAllGlobals()
	})

	it('pagehide cancels the open proposal, closes the card, clears the panel and commits nothing', async () => {
		const gateway = new FakeGateway({
			agents: [{ slug: 'nc', version: 1, contract: [{ name: 'nc_get_selected_file', risk: 'read' }, { name: 'nc_create_text_file', risk: 'write' }] }],
			users: [{ email: 'alice', password: 'test', agents: ['nc'] }],
			model: () => ({ toolCalls: [CREATE_CALL] }),
		})
		vi.stubGlobal('fetch', gateway.fetch)
		const runtime = createRuntime(identity)
		const host = runtime.ensure()
		let work: Promise<void> | undefined
		try {
			await host.signIn('alice', 'test'); host.offerSelection(await host.selection.select(2))
			runtime.connected()
			work = host.send('Create a draft').catch(() => {})
			const part = await until(() => {
				const open = approvalParts(host).find(p => p.isPending)
				expect(open).toBeDefined()
				return open!
			}, { chat: host.chat })
			expect(NextcloudFiles.prototype.propose).toHaveBeenCalledTimes(1)
			window.dispatchEvent(new Event('pagehide'))
			await until(() => expect(NextcloudFiles.prototype.cancelProposal).toHaveBeenCalledWith('proposal'))
			expect(runtime.state.host).toBeUndefined()
			expect(runtime.state.signedIn).toBe(false)
			await work
			expect(part.isPending).toBe(false)
			// A late click on the card (a tab restored from the page cache) does not write.
			await host.approve(part).catch(() => {})
			expect(NextcloudFiles.prototype.commit).not.toHaveBeenCalled()
			expect(NextcloudFiles.prototype.approve).not.toHaveBeenCalled()
		} finally {
			// The runtime's own listener is once-only; a second event is harmless when it already ran.
			window.dispatchEvent(new Event('pagehide'))
			await work
			await host.dispose()
		}
	})
})
