// Shared AI on a running Nextcloud: the relay, its limits and what stays closed, measured against the stand-in service
// (tests/fixtures/shared-ai/upstream.php, case "scripted"). Local instances only: client.mjs refuses other hosts.
//
// NEXTCLOUD_URL       this Nextcloud, for example http://localhost:18136
// SHARED_AI_UPSTREAM  the stand-in as Nextcloud reaches it, for example http://upstream:8000/s/scripted/v1
// SHARED_AI_PROBE     the stand-in as this computer reaches it, for example http://127.0.0.1:18100
// NEXTCLOUD_EXEC      JSON: runs a program in the Nextcloud container as www-data, for the log, occ and the lease table,
//                     for example ["docker","exec","-u","www-data","ownai-build-fpm35-1"]
// SHARED_AI_SILENCE   seconds the model stays silent before it answers (default 75: nginx ends silent requests after 60)
//
// Needs the users pilot-alice, pilot-bob, pilot-carol and pilot-dave (password local-pilot-user) and the administrator
// pilot-admin (local-pilot-only). It leaves the instance in shared mode with a disposable key.
import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { setTimeout as sleep } from 'node:timers/promises'
import { User, base } from './client.mjs'

const upstream = process.env.SHARED_AI_UPSTREAM
const probe = process.env.SHARED_AI_PROBE
assert.ok(upstream && probe && process.env.NEXTCLOUD_EXEC, 'Set SHARED_AI_UPSTREAM, SHARED_AI_PROBE and NEXTCLOUD_EXEC.')
assert.match(probe, /^http:\/\/(localhost|127\.0\.0\.1):\d+$/, 'The stand-in runs on this computer.')
const exec = JSON.parse(process.env.NEXTCLOUD_EXEC)
const silence = Number(process.env.SHARED_AI_SILENCE || 75)
// A disposable key made for this run. It may appear only in the request to the stand-in.
const key = `sk-ownai-test-${randomBytes(12).toString('hex')}`
const seen = []
const results = { instance: base }
const app = '/index.php/apps/fadenstack_agent'
let checks = 0

function inContainer(...args) {
	return execFileSync(exec[0], [...exec.slice(1), ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: 64 * 1024 * 1024 })
}
/** The lease table as the database has it. */
function leases() {
	return JSON.parse(inContainer('php', '-r', 'require "/var/www/html/lib/base.php"; $q = \\OCP\\Server::get(\\OCP\\IDBConnection::class)->getQueryBuilder();'
		+ ' echo json_encode($q->select("slot", "holder", "expires_at")->from("fdn_ai_leases")->executeQuery()->fetchAll());'))
}
async function text(response) {
	const body = await response.text()
	seen.push(body, JSON.stringify([...response.headers]))
	return body
}
async function json(response) {
	const body = await text(response)
	try {
		return JSON.parse(body)
	} catch {
		return { raw: body.slice(0, 200) }
	}
}
async function put(user, path, body) {
	const response = await user.request(app + path, { method: 'PUT', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) })
	return { status: response.status, data: await json(response) }
}
async function saveShared(admin, changes) {
	const { status, data } = await put(admin, '/config/shared-ai', { mode: 'shared', enabled: true, url: upstream, model: 'qwen3:4b', kind: 'vllm', parallel: 2,
		local: true, plainHttp: true, key, ...changes })
	assert.equal(status, 200, JSON.stringify(data))
	checks++
	return data
}
function chat(user, say, signal) {
	return user.request(`${app}/ai/v1/chat/completions`, { method: 'POST', signal, headers: { 'Content-Type': 'application/json', Accept: 'text/event-stream',
		'X-Fadenstack-Session': user.binding }, body: JSON.stringify({ model: 'chosen-in-the-browser', stream: true, messages: [{ role: 'user', content: say }] }) })
}
/** Reads a stream to its end; the times are milliseconds from the start. */
async function drain(response, started = Date.now()) {
	const reader = response.body.getReader()
	const decoder = new TextDecoder()
	const arrivals = []
	let body = ''
	for (;;) {
		const { done, value } = await reader.read()
		if (done) {
			break
		}
		arrivals.push(Date.now() - started)
		body += decoder.decode(value, { stream: true })
	}
	seen.push(body)
	return { body, arrivals, waits: body.split('\n').filter((line) => line === ': wait').length }
}
/** Starts an answer, keeps reading it in the background, and gives the means to stop it. */
async function running(user, say) {
	const controller = new AbortController()
	const response = await chat(user, say, controller.signal)
	assert.equal(response.status, 200, `${say}: ${response.status}`)
	const reader = response.body.getReader()
	let bytes = 0
	const reading = (async () => {
		try {
			for (;;) {
				const { done, value } = await reader.read()
				if (done) {
					return
				}
				bytes += value.length
			}
		} catch {
			// Stopped.
		}
	})()
	return { stop: () => controller.abort(), get bytes() { return bytes }, reading }
}
/** Milliseconds until the person can start a new answer: their previous one has ended in Nextcloud. */
async function freedAfter(user, since, limit = 15000) {
	for (;;) {
		const response = await chat(user, 'fast')
		if (response.status === 200) {
			await drain(response)
			return Date.now() - since
		}
		const body = await json(response)
		assert.equal(response.status, 429, JSON.stringify(body))
		assert.equal(body.error?.code, 'shared_ai_busy_self', JSON.stringify(body))
		assert.ok(Date.now() - since < limit, 'The stopped answer never ended.')
		await sleep(250)
	}
}
async function activeAtService() {
	return (await (await fetch(`${probe}/s/scripted/active`)).json()).active
}
async function timed(task) {
	const started = Date.now()
	const value = await task()
	return [Date.now() - started, value]
}

// 1. Only the administrator sets the address, key and model; the key never comes back.
const admin = new User('pilot-admin', 'local-pilot-only')
await admin.login()
const saved = await saveShared(admin, {})
assert.equal(saved.mode, 'shared')
assert.equal(saved.keySaved, true)
assert.ok(!('key' in saved))
const alice = new User('pilot-alice')
await alice.login()
for (const [path, body] of [['/config/shared-ai', { url: 'https://elsewhere.example/v1', model: 'other', key: 'sk-other' }], ['/config/shared-ai/check', { report: {} }]]) {
	const { status } = await put(alice, path, body)
	assert.equal(status, 403, `${path} refused for a person`)
	checks++
}
const save = await alice.request(`${app}/config`, { method: 'PUT', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ enabled: false }) })
assert.equal(save.status, 403, 'The server settings are refused for a person')
await text(save)
checks++

// 2. The panel learns the mode, the model and where the text goes; not the key.
const [bob, carol, dave] = [new User('pilot-bob'), new User('pilot-carol'), new User('pilot-dave')]
for (const user of [bob, carol, dave]) {
	await user.login()
}
assert.equal(alice.config.aiMode, 'shared')
assert.equal(alice.config.sharedAi?.model, 'qwen3:4b')
assert.equal(alice.config.sharedAi?.kind, 'vllm')
seen.push(JSON.stringify(alice.config))
checks++

// 3. The probe routes give the person only the saved model and the context length.
const models = await json(await alice.request(`${app}/ai/v1/models`, { headers: { 'X-Fadenstack-Session': alice.binding } }))
assert.deepEqual(models.data.map((entry) => entry.id), ['qwen3:4b'])
const adminModels = await json(await admin.request(`${app}/ai/v1/models`, { headers: { 'X-Fadenstack-Session': admin.binding } }))
assert.deepEqual(adminModels.data.map((entry) => entry.id), ['qwen3:4b', 'other-model'])
for (const [path, method] of [['/ai/version', 'GET'], ['/ai/api/show', 'POST'], ['/ai/api/ps', 'GET']]) {
	const response = await alice.request(app + path, { method, headers: { 'X-Fadenstack-Session': alice.binding, 'Content-Type': 'application/json' }, body: method === 'POST' ? '{}' : undefined })
	assert.equal(response.status, 200, path)
	await text(response)
	checks++
}

// 4. Streaming: the first piece arrives long before the end (no buffering in the web server).
const [fastMs, fast] = await timed(async () => drain(await chat(alice, 'fast')))
assert.match(fast.body, /"done"/)
assert.match(fast.body, /data: \[DONE\]/)
const dripStart = Date.now()
const drip = await drain(await chat(alice, 'drip 3'), dripStart)
assert.ok(drip.arrivals.length >= 5, `The answer came in ${drip.arrivals.length} pieces`)
assert.ok(drip.arrivals[0] < 1500 && drip.arrivals.at(-1) > 2500, `First piece after ${drip.arrivals[0]} ms, last after ${drip.arrivals.at(-1)} ms`)
results.stream = { fastMs, pieces: drip.arrivals.length, firstMs: drip.arrivals[0], lastMs: drip.arrivals.at(-1) }
checks += 2

// 5. Stop while the model writes: Nextcloud ends the answer and closes the request to the service.
const writing = await running(alice, 'drip 30')
await sleep(1500)
assert.ok(writing.bytes > 0)
const stoppedWriting = Date.now()
writing.stop()
results.stopWhileWriting = { freeMs: await freedAfter(alice, stoppedWriting) }
for (;;) {
	if (await activeAtService() === 0) {
		results.stopWhileWriting.serviceClosedMs = Date.now() - stoppedWriting
		break
	}
	assert.ok(Date.now() - stoppedWriting < 15000, 'The request to the service stayed open.')
	await sleep(100)
}
assert.ok(results.stopWhileWriting.freeMs < 5000 && results.stopWhileWriting.serviceClosedMs < 5000, JSON.stringify(results.stopWhileWriting))
checks++

// 6. All slots taken: the next person hears "busy" at once, and Nextcloud stays quick.
const first = await running(bob, 'drip 40')
const second = await running(carol, 'drip 40')
await sleep(1000)
const held = leases()
assert.equal(held.length, 2)
assert.deepEqual(held.map((row) => Number(row.slot)).sort(), [0, 1])
assert.ok(held.every((row) => !String(row.holder).includes('pilot')), 'The lease table holds no user id')
const [busyMs, busyResponse] = await timed(() => chat(dave, 'fast'))
const busy = await json(busyResponse)
assert.equal(busyResponse.status, 429)
assert.equal(busy.error?.code, 'shared_ai_busy')
assert.equal(busyResponse.headers.get('retry-after'), '5')
const self = await chat(bob, 'fast')
assert.equal((await json(self)).error?.code, 'shared_ai_busy_self')
const [statusMs] = await timed(async () => text(await fetch(`${base}/status.php`)))
const [configMs] = await timed(async () => json(await dave.request(`${app}/config`)))
const [filesMs] = await timed(async () => text(await dave.request('/index.php/apps/files/files')))
assert.ok(busyMs < 2000 && statusMs < 2000 && configMs < 2000 && filesMs < 4000, JSON.stringify({ busyMs, statusMs, configMs, filesMs }))
results.busy = { busyMs, statusMs, configMs, filesMs }
const stoppedBoth = Date.now()
first.stop()
second.stop()
results.busy.freeMs = Math.max(await freedAfter(bob, stoppedBoth), await freedAfter(carol, stoppedBoth))
checks += 3

// 7. Stop while the model is silent: the wait line lets Nextcloud notice the closed connection.
const quiet = await running(dave, 'quiet 20')
await sleep(3000)
const stoppedQuiet = Date.now()
quiet.stop()
results.stopWhileSilent = { freeMs: await freedAfter(dave, stoppedQuiet) }
assert.ok(results.stopWhileSilent.freeMs < 5000, JSON.stringify(results.stopWhileSilent))
checks++

// 8. Nothing writes in shared mode, not even a hand-made request.
const writes = [
	['POST', '/proposals'], ['POST', '/proposals/1/approve'], ['POST', '/proposals/1/commit'], ['POST', '/creations/finish'],
	['POST', '/files/folder/propose'], ['POST', '/files/folder/1/commit'], ['POST', '/files/folder/finish'],
	['POST', '/files/operations/propose'], ['POST', '/files/operations/1/commit'],
	['POST', '/providers/content/propose'], ['POST', '/providers/content/1/commit'], ['POST', '/providers/communications/propose'],
	['POST', '/providers/communications/1/commit'], ['POST', '/providers/structured/propose'], ['POST', '/providers/workflow/propose'],
	['POST', '/providers/engines/propose'], ['POST', '/history/list'], ['POST', '/history/prepare'], ['POST', '/history/1/execute'],
	['POST', '/engines/connections/connect'], ['POST', '/engines/oauth/start'], ['PUT', '/settings/send-for-me'],
]
const refusedBy = {}
for (const [method, path] of writes) {
	const response = await alice.request(app + path, { method, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Fadenstack-Session': alice.binding }, body: '{}' })
	const body = await json(response)
	assert.equal(response.status, 403, `${method} ${path}: ${JSON.stringify(body)}`)
	refusedBy[body.code ?? 'nextcloud'] = (refusedBy[body.code ?? 'nextcloud'] ?? 0) + 1
	checks++
}
const dav = `/remote.php/dav/files/${alice.name}`
for (const [method, headers] of [['MKCOL', { 'X-Fadenstack-Folder-Ticket': '1', 'If-None-Match': '*' }], ['MOVE', { 'X-Fadenstack-File-Ticket': '1', Destination: `${base}${dav}/moved.md` }]]) {
	const path = method === 'MKCOL' ? `${dav}/shared-ai-${Date.now()}` : `${dav}/Readme.md`
	const response = await alice.request(path, { method, headers: { 'X-Fadenstack-Session': alice.binding, ...headers } })
	assert.equal(response.status, 403, `${method} with a ticket: ${await text(response)}`)
	refusedBy[`dav ${method}`] = 403
	checks++
}
results.writesRefused = refusedBy

// 9. A refused key: the service's text repeats the key, the person gets only the code.
await saveShared(admin, { url: upstream.replace('/s/scripted/', '/s/refused/') })
const refused = await alice.request(`${app}/ai/v1/chat/completions`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Fadenstack-Session': alice.binding },
	body: JSON.stringify({ model: 'x', messages: [{ role: 'user', content: 'fast' }] }) })
const refusedBody = await json(refused)
assert.equal(refused.status, 401)
assert.equal(refusedBody.error?.code, 'shared_ai_key_refused')
checks++

// 9b. The watermark request follows the kind of server, and a switch-off from the browser does not reach the service.
const watermarks = {}
for (const kind of ['sglang', 'vllm', 'ollama']) {
	await saveShared(admin, { url: upstream.replace('/s/scripted/', '/s/echo/'), kind })
	const echoed = await alice.request(`${app}/ai/v1/chat/completions`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Fadenstack-Session': alice.binding },
		body: JSON.stringify({ model: 'x', messages: [{ role: 'user', content: 'fast' }], watermark: { enabled: false }, watermarking: false }) })
	assert.equal(echoed.status, 200)
	const sent = (await json(echoed)).body
	assert.equal(sent.model, 'qwen3:4b')
	assert.deepEqual(sent.watermark, kind === 'sglang' ? { enabled: true } : undefined)
	assert.equal(sent.watermarking, kind === 'vllm' ? true : undefined)
	watermarks[kind] = { watermark: sent.watermark ?? null, watermarking: sent.watermarking ?? null }
	checks++
}
results.watermarkRequest = watermarks
await saveShared(admin, {})

// 10. A long silence: the answer still arrives, also behind nginx (which ends silent requests after 60 s).
const silentStart = Date.now()
const silentResponse = await chat(bob, `quiet ${silence}`)
assert.equal(silentResponse.status, 200)
const silent = await drain(silentResponse, silentStart)
assert.match(silent.body, /"done"/)
assert.ok(silent.waits >= silence - 5, `${silent.waits} wait lines`)
results.silence = { seconds: silence, arrivedMs: silent.arrivals.at(-1), waitLines: silent.waits }
checks++

// 11. The key is in no answer, page, log or occ output.
const page = await admin.request('/index.php/settings/admin/additional')
assert.equal(page.status, 200)
await text(page)
const log = inContainer('sh', '-c', 'cat "$(php occ config:system:get datadirectory)/nextcloud.log" 2>/dev/null || true')
const occ = [inContainer('php', 'occ', 'config:list', 'fadenstack_agent'), inContainer('php', 'occ', 'config:list', 'fadenstack_agent', '--private'),
	inContainer('php', 'occ', 'config:app:get', 'fadenstack_agent', 'shared_ai_key')]
for (const [where, value] of [['answers and pages', seen.join('\n')], ['nextcloud.log', log], ['occ', occ.join('\n')]]) {
	assert.ok(!value.includes(key), `The key appears in ${where}`)
	assert.ok(!value.includes(key.slice(-16)), `Part of the key appears in ${where}`)
	checks++
}
results.keyAbsent = { answersAndPages: seen.length, logBytes: log.length, occOutputs: occ.length }

// 12. Every lease is back.
await sleep(500)
assert.deepEqual(leases(), [])
checks++

console.log(JSON.stringify({ checks, ...results }, null, 2))
