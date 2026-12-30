import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'

// public/ is copied into every package as is, so this is the notices file each build carries.
const notices = readFileSync(new URL('../public/NOTICES.txt', import.meta.url), 'utf8')
const hashWasmLicence = readFileSync(new URL('../node_modules/hash-wasm/LICENSE', import.meta.url), 'utf8')

describe('third-party notices', () => {
	// @spec openspec/specs/extension-release/spec.md#scenario-the-notices
	it('carries the notices for the bundled word list and Argon2', () => {
		expect(notices).toContain('EFF Large Wordlist')
		expect(notices).toContain('CC BY 3.0 US')
		expect(notices).toContain('hash-wasm')
		expect(notices).toContain(hashWasmLicence.trim())
	})
})
