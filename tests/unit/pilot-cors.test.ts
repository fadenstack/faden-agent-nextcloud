import { afterEach, describe, expect, it } from 'vitest'
import { execFileSync, spawnSync } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'

const owned: string[] = []
afterEach(() => { for (const root of owned.splice(0)) rmSync(root, { recursive: true }) })
function fixture() {
	const root = mkdtempSync(join(tmpdir(), 'nc-sdk071-cors-')); owned.push(root)
	writeFileSync(join(root, 'nginx.conf'), '# HTTP\n')
	writeFileSync(join(root, 'nginx-tls.conf'), '# HTTPS\n')
	const locations = ['/api/', '/v1/', '@faden_maintenance_api', '@faden_maintenance_openai', '@faden_too_many'].map(p => `location ${p} {\n}\n`).join('')
	writeFileSync(join(root, 'locations.conf'), locations)
	return { root, locations }
}
const python = process.platform === 'win32' ? 'python' : 'python3'
// Python starts slowly on a busy machine: the script gets 20 s and each test 30 s, instead of 5 s for both.
const SCRIPT_MS = 20_000
const TEST_MS = 30_000
describe('scoped Nextcloud browser CORS deployment helper', () => {
	it('previews the new SDK wire without granting console/admin cookie access or writing files', () => {
		const { root, locations } = fixture()
		const output = execFileSync(python, ['scripts/configure-pilot-cors.py', '--nginx-dir', root,
			'--agent', 'nextcloud-test', '--origin', 'http://127.0.0.1:18093'], { encoding: 'utf8', timeout: SCRIPT_MS })
		for (const route of ['/api/agent-tokens/pairings 1;', '/api/agent-tokens/pairings/token 1;', '/api/agent-tokens/revoke 1;', '/v1/provenance/anchors 1;']) expect(output).toContain(route)
		for (const name of ['X-Faden-Client-Supports', 'X-Faden-Step-Up', 'X-Faden-Provenance', 'Retry-After']) expect(output).toContain(name)
		expect(output).toContain('Access-Control-Expose-Headers')
		expect(output).toContain('~^/v1/agents/nextcloud\\-test(?:/|$) 1;')
		expect(output).not.toContain('/api/agent-tokens/pairings/approve 1;')
		expect(output).not.toContain('add_header Access-Control-Allow-Credentials')
		expect(output).toContain('default 0;')
		expect(readFileSync(join(root, 'locations.conf'), 'utf8')).toBe(locations)
	}, TEST_MS)
	it('refuses a non-local insecure origin before producing a deployable configuration', () => {
		const { root } = fixture()
		const run = spawnSync(python, ['scripts/configure-pilot-cors.py', '--nginx-dir', root,
			'--agent', 'nextcloud-test', '--origin', 'http://untrusted.example'], { encoding: 'utf8', timeout: SCRIPT_MS })
		// The script's own refusal, not a timeout or a missing Python: those threw too and passed the earlier check.
		expect(run.error).toBeUndefined()
		expect(run.status).toBe(1)
		expect(run.stderr).toContain('HTTP is permitted only for a localhost development origin')
	}, TEST_MS)
})
