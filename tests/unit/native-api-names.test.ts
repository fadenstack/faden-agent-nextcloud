import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { NATIVE_APIS } from '../../src/providers/readRuntime.ts'

// One name per native API, the same in PHP and in the panel, without the installed version.
describe('native API names', () => {
	it('are the same in NativeAppVersions::API and in the panel', () => {
		const php = readFileSync('lib/Providers/NativeAppVersions.php', 'utf8')
		const block = /public const API = \[([^\]]+)\]/.exec(php)?.[1] ?? ''
		const names = Object.fromEntries([...block.matchAll(/'([a-z]+)' => '([^']+)'/g)].map((m) => [m[1], m[2]]))
		expect(Object.keys(names).length).toBe(8)
		expect(NATIVE_APIS).toEqual(names)
	})

	it('carry no app version', () => {
		for (const name of Object.values(NATIVE_APIS)) {
			expect(name).not.toMatch(/\d+\.\d+\.\d+/)
		}
	})
})
