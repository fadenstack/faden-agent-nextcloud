import { execFileSync } from 'node:child_process'
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { APP_VERSION } from '../../src/version.ts'

// One version everywhere (scripts/version.mjs sets them; the release workflow checks them against the tag).
describe('the app\'s version', () => {
	it('is the same in package.json, its lock, appinfo/info.xml and what the app reports', () => {
		const root = process.cwd()
		const pkg = JSON.parse(readFileSync(join(root, 'package.json'), 'utf8')) as { version: string }
		const lock = JSON.parse(readFileSync(join(root, 'package-lock.json'), 'utf8')) as { version: string; packages: Record<string, { version?: string }> }
		const info = /<version>([^<]+)<\/version>/.exec(readFileSync(join(root, 'appinfo/info.xml'), 'utf8'))?.[1]
		expect(APP_VERSION).toMatch(/^\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?$/)
		expect([pkg.version, lock.version, lock.packages['']?.version, info]).toEqual([APP_VERSION, APP_VERSION, APP_VERSION, APP_VERSION])
	})
})

describe('scripts/version.mjs', () => {
	const script = join(process.cwd(), 'scripts/version.mjs')
	// The four places, in a copy; the lock has a package whose version is the app's own.
	const copy = (info = '<info>\n\t<version>0.2.0</version>\n</info>\n') => {
		const dir = mkdtempSync(join(tmpdir(), 'version-'))
		mkdirSync(join(dir, 'appinfo'))
		mkdirSync(join(dir, 'src'))
		writeFileSync(join(dir, 'package.json'), '{\n  "name": "fadenstack_agent",\n  "version": "0.2.0"\n}\n')
		writeFileSync(join(dir, 'package-lock.json'), JSON.stringify({ name: 'fadenstack_agent', version: '0.2.0', lockfileVersion: 3,
			packages: { '': { name: 'fadenstack_agent', version: '0.2.0' }, 'node_modules/browserify-zlib': { version: '0.2.0' } } }, null, 2) + '\n')
		writeFileSync(join(dir, 'appinfo/info.xml'), info)
		writeFileSync(join(dir, 'src/version.ts'), "export const APP_VERSION = '0.2.0'\n")
		return dir
	}
	const run = (dir: string, ...args: string[]) => execFileSync(process.execPath, [script, ...args], { cwd: dir, encoding: 'utf8', stdio: 'pipe' })

	it('sets the version in the four places and leaves a package of the same version alone', () => {
		const dir = copy()
		try {
			expect(run(dir, '0.3.0').trim()).toBe('0.2.0 -> 0.3.0')
			expect(run(dir, '--check', '0.3.0').trim()).toBe('0.3.0')
			const lock = JSON.parse(readFileSync(join(dir, 'package-lock.json'), 'utf8')) as { packages: Record<string, { version: string }> }
			expect(lock.packages['node_modules/browserify-zlib'].version).toBe('0.2.0')
		} finally {
			rmSync(dir, { recursive: true, force: true })
		}
	})

	it('writes nothing when a place is missing', () => {
		const dir = copy('<info></info>\n')
		try {
			expect(() => run(dir, '0.3.0')).toThrow()
			expect(JSON.parse(readFileSync(join(dir, 'package.json'), 'utf8')).version).toBe('0.2.0')
			expect(readFileSync(join(dir, 'src/version.ts'), 'utf8')).toContain("'0.2.0'")
		} finally {
			rmSync(dir, { recursive: true, force: true })
		}
	})
})
