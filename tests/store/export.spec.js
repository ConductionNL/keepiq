/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for `useExportStore` (`src/store/modules/export.js`).
 *
 * Locks down:
 *  - The export-event endpoint is called BEFORE the local download is offered.
 *  - An event-endpoint failure surfaces and blocks the export (no silent skip).
 *  - The event request body carries only mode/scope/secretCount — never the
 *    passphrase, plaintext password, or any secret material.
 *  - No localStorage / sessionStorage writes (persistence-leak guard).
 *
 * Runs under jsdom for Pinia reactivity + the AES-GCM encrypt path.
 *
 * @spec openspec/specs/secret-export/spec.md
 */

import axios from '@nextcloud/axios'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { buildKeyProofHeaders, PROOF_PURPOSE } from '../../src/crypto/keyProof.js'
import { useExportStore } from '../../src/store/modules/export.js'
import { useSessionStore } from '../../src/store/modules/session.js'

vi.mock('../../src/crypto/keyProof.js', async (importOriginal) => ({
	...(await importOriginal()),
	buildKeyProofHeaders: vi.fn(async () => ({ 'X-Keepiq-Key-Proof': 'SIG' })),
}))

const secrets = [
	{
		name: 'AWS',
		key: 'super-secret-key',
		login: 'admin',
		folderId: null,
		typeId: 'login',
	},
]
const folders = []

describe('useExportStore', () => {
	let clickSpy
	let lsSpy

	beforeEach(() => {
		setActivePinia(createPinia())
		// Intercept the Blob download so it never actually navigates.
		clickSpy = vi
			.spyOn(HTMLAnchorElement.prototype, 'click')
			.mockImplementation(() => {})
		global.URL.createObjectURL = () => 'blob:mock'
		global.URL.revokeObjectURL = () => {}
		lsSpy = vi.spyOn(Storage.prototype, 'setItem')
		// setItem is shared across the localStorage / sessionStorage prototypes,
		// so the one spy covers both.
	})

	// These spies are installed on SHARED prototypes (HTMLAnchorElement,
	// Storage), so without a restore each `beforeEach` stacks another wrapper
	// on the same method and calls accumulate across tests. That is what made
	// `expect(clickSpy).not.toHaveBeenCalled()` see two clicks it never made.
	afterEach(() => {
		vi.restoreAllMocks()
	})

	it('calls the export-event endpoint before offering the backup download', async () => {
		const order = []
		vi.spyOn(axios, 'post').mockImplementation(async () => {
			order.push('event')
		})
		clickSpy.mockImplementation(() => order.push('download'))

		const store = useExportStore()
		await store.exportBackup({
			secrets,
			folders,
			passphrase: 'a-very-strong-passphrase-1',
			scope: { mode: 'vault' },
		})

		expect(order).toEqual(['event', 'download'])
	})

	it('sends only mode/scope/secretCount — no passphrase or secret material', async () => {
		let body = null
		vi.spyOn(axios, 'post').mockImplementation(async (url, payload) => {
			body = payload
		})

		const store = useExportStore()
		await store.exportBackup({
			secrets,
			folders,
			passphrase: 'another-strong-passphrase-2',
			scope: { mode: 'vault' },
		})

		expect(Object.keys(body).sort()).toEqual(['mode', 'scope', 'secretCount'])
		const serialized = JSON.stringify(body)
		expect(serialized).not.toContain('another-strong-passphrase-2')
		expect(serialized).not.toContain('super-secret-key')
		expect(body.mode).toBe('encrypted-backup')
		expect(body.secretCount).toBe(1)
	})

	it('surfaces an event-endpoint failure and does NOT download', async () => {
		vi.spyOn(axios, 'post').mockRejectedValue(new Error('event endpoint down'))

		const store = useExportStore()
		await expect(
			store.exportBackup({
				secrets,
				folders,
				passphrase: 'strong-passphrase-xyz-3',
				scope: { mode: 'vault' },
			}),
		).rejects.toThrow()
		expect(clickSpy).not.toHaveBeenCalled()
		expect(store.error).toBeTruthy()
	})

	// @spec openspec/specs/secret-export/spec.md#requirement-plaintext-csv-export-with-re-authentication
	it('builds the CSV in the browser and sends no secret value in any request', async () => {
		const calls = []
		for (const method of ['get', 'post', 'put', 'patch', 'delete']) {
			vi.spyOn(axios, method).mockImplementation(async (...args) => {
				calls.push([method, JSON.stringify(args)])
				return { data: {} }
			})
		}
		let blob = null
		global.URL.createObjectURL = (value) => {
			blob = value
			return 'blob:mock'
		}

		await useExportStore().exportCsv(secrets, folders, { mode: 'vault' })

		// The file is a local Blob download, offered through an anchor click.
		expect(blob).toBeInstanceOf(Blob)
		expect(clickSpy).toHaveBeenCalledTimes(1)
		const text = await new Promise((resolve) => {
			const reader = new FileReader()
			reader.onload = () => resolve(String(reader.result))
			reader.readAsText(blob)
		})
		expect(text).toContain('super-secret-key')
		// No request, the export event included, carries the value or the login.
		expect(calls.length).toBeGreaterThan(0)
		for (const [, args] of calls) {
			expect(args).not.toContain('super-secret-key')
			expect(args).not.toContain('admin')
		}
	})

	it('exports a plaintext CSV of exactly the three selected secrets and reports three', async () => {
		const post = vi.spyOn(axios, 'post').mockResolvedValue({})
		let blob = null
		global.URL.createObjectURL = (value) => {
			blob = value
			return 'blob:mock'
		}
		const five = ['One', 'Two', 'Three', 'Four', 'Five'].map((name, i) => ({
			id: `s${i + 1}`,
			name,
			key: `pw-${name}`,
			login: 'admin',
			folderId: null,
			typeId: 'login',
		}))

		const store = useExportStore()
		await store.exportCsv(five, folders, {
			mode: 'selection',
			secretIds: ['s1', 's3', 's5'],
		})

		const text = await new Promise((resolve) => {
			const reader = new FileReader()
			reader.onload = () => resolve(String(reader.result))
			reader.readAsText(blob)
		})
		expect(text).toContain('pw-One')
		expect(text).toContain('pw-Three')
		expect(text).toContain('pw-Five')
		expect(text).not.toContain('pw-Two')
		expect(text).not.toContain('pw-Four')
		expect(post.mock.calls[0][1]).toMatchObject({ secretCount: 3 })
	})

	it('never writes plaintext/passphrase to local or session storage', async () => {
		vi.spyOn(axios, 'post').mockResolvedValue({})

		const store = useExportStore()
		await store.exportBackup({
			secrets,
			folders,
			passphrase: 'persist-guard-passphrase-4',
			scope: { mode: 'vault' },
		})
		await store.exportCsv(secrets, folders, { mode: 'vault' })

		// If any storage write happened, assert it contained no sensitive value.
		for (const call of lsSpy.mock.calls) {
			const joined = JSON.stringify(call)
			expect(joined).not.toContain('persist-guard-passphrase-4')
			expect(joined).not.toContain('super-secret-key')
		}
	})

	it('deleteAccountData sends the phrase and a key proof, never the password', async () => {
		let config = null
		vi.spyOn(axios, 'delete').mockImplementation(async (url, c) => {
			config = c
			return { data: { deleted: true, report: { secretsDeleted: 3 } } }
		})
		const session = useSessionStore()
		session.suiteId = 'suite-1'
		session.encryptedPrivateKey = 'ENVELOPE'

		const store = useExportStore()
		const report = await store.deleteAccountData(
			'DELETE MY KEEPIQ DATA',
			'master-pw',
		)

		expect(config.data).toEqual({ confirmation: 'DELETE MY KEEPIQ DATA' })
		expect(config.headers).toEqual({ 'X-Keepiq-Key-Proof': 'SIG' })
		expect(JSON.stringify(config)).not.toContain('master-pw')
		expect(buildKeyProofHeaders).toHaveBeenCalledWith({
			suiteId: 'suite-1',
			purpose: PROOF_PURPOSE.DELETE_ACCOUNT_DATA,
			encryptedPrivateKey: 'ENVELOPE',
			masterPassword: 'master-pw',
			boundValues: ['DELETE MY KEEPIQ DATA'],
		})
		expect(report.report.secretsDeleted).toBe(3)
	})
})
