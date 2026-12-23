/**
 * SPDX-FileCopyrightText: 2026 Conduction / Keepiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for the `useHealthStore` Pinia store (src/store/modules/health.js).
 * Runs in the jsdom env. Locks: the persistence-leak guard (no localStorage /
 * sessionStorage writes during analysis), `reset()` clears all derived state +
 * terminates the worker, and analysis aborts cleanly when the vault is locked.
 *
 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-client-side-health-analysis
 */

import axios from '@nextcloud/axios'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useHealthStore } from '../../src/store/modules/health.js'
import { useSecretTypeStore } from '../../src/store/modules/secretType.js'
import { useSessionStore } from '../../src/store/modules/session.js'

// The engine decrypts via rsaDecrypt(session.cryptoKey); stub the crypto module
// so the store test exercises orchestration, not RSA.
vi.mock('../../src/crypto/index.js', () => ({
	rsaDecrypt: vi.fn(async (cipher) => cipher.replace('enc:', '')),
	importPublicKey: vi.fn(),
	rsaEncrypt: vi.fn(),
}))

describe('useHealthStore', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
	})

	it('analyses an unlocked vault into findings + summary + score', async () => {
		const session = useSessionStore()
		session.cryptoKey = { fake: true }

		vi.spyOn(axios, 'get').mockResolvedValue({
			data: {
				items: [
					{
						id: 'a',
						name: 'Weak',
						key: 'enc:password',
						blocked: false,
						keyUpdatedAt: new Date().toISOString(),
					},
					{ id: 'b', name: 'Dup1', key: 'enc:shared-val', blocked: false },
					{ id: 'c', name: 'Dup2', key: 'enc:shared-val', blocked: false },
				],
			},
		})

		const store = useHealthStore()
		await store.analyseVault({
			stalenessThreshold: 'never',
			breachEnabled: false,
		})

		expect(store.status).toBe('ready')
		expect(store.summary.reusedCount).toBe(2)
		expect(store.summary.weakCount).toBeGreaterThanOrEqual(1)
		expect(typeof store.score).toBe('number')
	})

	it('tells a scored secret whose value changed since the pass, and forgets on reset', async () => {
		const session = useSessionStore()
		session.cryptoKey = { fake: true }
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: {
				items: [
					{
						id: 'a',
						name: 'Weak',
						key: 'enc:password',
						blocked: false,
						keyUpdatedAt: '2026-01-01T00:00:00Z',
					},
					{
						id: 'b',
						name: 'Other',
						key: 'enc:x7#Qp!vL2@mZ9$rT4',
						blocked: false,
						updatedAt: '2026-01-02T00:00:00Z',
					},
				],
			},
		})
		const store = useHealthStore()
		await store.analyseVault({
			stalenessThreshold: 'never',
			breachEnabled: false,
		})

		expect(
			store.valueChangedIn([
				{ id: 'a', keyUpdatedAt: '2026-01-01T00:00:00Z' },
				{ id: 'b', updatedAt: '2026-01-02T00:00:00Z' },
			]),
		).toBe(false)
		expect(
			store.valueChangedIn([
				{ id: 'a', keyUpdatedAt: '2026-03-01T00:00:00Z' },
			]),
		).toBe(true)
		expect(
			store.valueChangedIn([{ id: 'b', updatedAt: '2026-03-01T00:00:00Z' }]),
		).toBe(true)
		// A row the pass never saw is not a change, so it cannot re-run the pass on every list.
		expect(
			store.valueChangedIn([
				{ id: 'z', keyUpdatedAt: '2026-03-01T00:00:00Z' },
			]),
		).toBe(false)

		store.reset()
		expect(
			store.valueChangedIn([
				{ id: 'a', keyUpdatedAt: '2026-03-01T00:00:00Z' },
			]),
		).toBe(false)
	})

	it('groups duplicate logins in the same pass, and locking the vault drops the groups (vault-duplicate-finder)', async () => {
		const session = useSessionStore()
		session.cryptoKey = { fake: true }
		const login = {
			url: 'https://github.com',
			login: 'enc:anna',
			blocked: false,
		}
		vi.spyOn(axios, 'get').mockImplementation(async (url) =>
			url.endsWith('/offline/manifest')
				? {
						data: {
							secrets: [
								{
									id: 'copy',
									sourceUpdatedAt: '2026-01-01T00:00:00+00:00',
								},
							],
						},
					}
				: {
						data: {
							items: [
								{
									id: 'a',
									name: 'GitHub',
									key: 'enc:same',
									...login,
								},
								{
									id: 'b',
									name: 'github.com',
									key: 'enc:same',
									...login,
								},
								{
									id: 'copy',
									name: 'GitHub',
									key: 'enc:same',
									...login,
								},
							],
						},
					},
		)

		const post = vi.spyOn(axios, 'post')
		const put = vi.spyOn(axios, 'put')
		const store = useHealthStore()
		store.registerLockReset()
		await store.analyseVault({
			stalenessThreshold: 'never',
			breachEnabled: false,
		})

		expect(store.duplicatesAvailable).toBe(true)
		expect(store.duplicates.exact.map((g) => g.items.map((i) => i.id))).toEqual([
			['a', 'b'],
		])
		expect(store.duplicates.likely).toEqual([])
		// Only whole-vault reads went out: nothing about the groups was sent.
		expect(axios.get.mock.calls.map(([u]) => u.split('/api/v1/')[1])).toEqual([
			'secret-types',
			'secrets',
			'offline/manifest',
			'site-directory',
		])
		expect(post).not.toHaveBeenCalled()
		expect(put).not.toHaveBeenCalled()

		session.lock()
		expect(store.duplicates).toEqual({ exact: [], likely: [] })
		expect(store.duplicatesAvailable).toBe(false)
	})

	it('does NOT write any health data to localStorage or sessionStorage', async () => {
		const session = useSessionStore()
		session.cryptoKey = { fake: true }
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: {
				items: [{ id: 'a', name: 'A', key: 'enc:password', blocked: false }],
			},
		})

		const localSpy = vi.spyOn(Storage.prototype, 'setItem')

		const store = useHealthStore()
		await store.analyseVault({
			stalenessThreshold: 'never',
			breachEnabled: false,
		})

		expect(localSpy).not.toHaveBeenCalled()
	})

	it('aborts and resets when the vault is locked', async () => {
		const session = useSessionStore()
		session.cryptoKey = null // locked
		const getSpy = vi.spyOn(axios, 'get')

		const store = useHealthStore()
		store.findings = [{ id: 'x', flags: ['weak'], score: 0 }]
		await store.analyseVault({ stalenessThreshold: 'never' })

		expect(getSpy).not.toHaveBeenCalled()
		expect(store.findings).toEqual([])
		expect(store.status).toBe('idle')
	})

	it('reset() clears all derived state and terminates the worker', () => {
		const store = useHealthStore()
		const terminate = vi.fn()
		store.findings = [{ id: 'a', flags: ['weak'], score: 1 }]
		store.summary = { weakCount: 1 }
		store.score = 40
		store.status = 'ready'
		store.worker = { terminate }

		store.reset()

		expect(store.findings).toEqual([])
		expect(store.summary).toBeNull()
		expect(store.score).toBeNull()
		expect(store.status).toBe('idle')
		expect(store.worker).toBeNull()
		expect(terminate).toHaveBeenCalledOnce()
	})

	it('locking the session resets the health store via the lock hook', () => {
		const store = useHealthStore()
		store.registerLockReset()
		store.findings = [{ id: 'a', flags: ['weak'], score: 0 }]
		store.status = 'ready'

		const session = useSessionStore()
		session.cryptoKey = { fake: true }
		session.lock()

		expect(store.findings).toEqual([])
		expect(store.status).toBe('idle')
	})

	it('excludes totp-typed secrets from analysis (add-totp-secrets D7)', async () => {
		const session = useSessionStore()
		session.cryptoKey = { fake: true }

		// Pre-populate the type store so loadDecryptedRows resolves the totp id
		// without hitting the mocked axios (which returns secret-shaped data).
		const typeStore = useSecretTypeStore()
		typeStore.types = [
			{ id: 'type-login', name: 'login' },
			{ id: 'type-totp', name: 'totp' },
		]

		vi.spyOn(axios, 'get').mockResolvedValue({
			data: {
				items: [
					{
						id: 'a',
						name: 'Weak',
						typeId: 'type-login',
						key: 'enc:password',
						blocked: false,
					},
					{
						id: 't',
						name: 'Authenticator',
						typeId: 'type-totp',
						key: 'enc:otpauth://totp/x?secret=JBSWY3DP',
						blocked: false,
					},
				],
			},
		})

		const store = useHealthStore()
		await store.analyseVault({
			stalenessThreshold: 'never',
			breachEnabled: false,
		})

		// Only the login secret is analysed; the totp seed is never scored.
		expect(store.summary.analysedCount).toBe(1)
		expect(store.findings.some((f) => f.id === 't')).toBe(false)
	})

	it("never decrypts a login's totp seed or passkeys, only its key (keepiq#1326)", async () => {
		const session = useSessionStore()
		session.cryptoKey = { fake: true }
		const { rsaDecrypt } = await import('../../src/crypto/index.js')
		rsaDecrypt.mockClear()
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: {
				items: [
					{
						id: 'a',
						name: 'Bank',
						key: 'enc:password',
						totp: 'enc:JBSWY3DPEHPK3PXP',
						passkeys: 'enc:[{"credentialId":"c1"}]',
						blocked: false,
					},
				],
			},
		})

		const rows = await useHealthStore().loadDecryptedRows(session)

		expect(rsaDecrypt.mock.calls.map(([cipher]) => cipher)).toEqual([
			'enc:password',
		])
		expect(rows).toHaveLength(1)
		expect(rows[0].value).toBe('password')
		expect(JSON.stringify(rows)).not.toContain('JBSWY3DPEHPK3PXP')
		expect(JSON.stringify(rows)).not.toContain('credentialId')
	})

	it('analyses every secret, not only the first page of 100 (keepiq#745)', async () => {
		const session = useSessionStore()
		session.cryptoKey = { fake: true }
		const secret = (n) => ({
			id: 's' + n,
			name: 'S' + n,
			key: 'enc:value-' + n,
			blocked: false,
		})
		const pageOne = Array.from({ length: 100 }, (_, i) => secret(i))
		const pageTwo = [secret(100), { ...secret(101), key: 'enc:value-0' }]
		const get = vi.spyOn(axios, 'get').mockImplementation(async (url, cfg) => {
			const page = cfg?.params?.page ?? 1
			return {
				data: { items: page === 1 ? pageOne : pageTwo, total: 102 },
			}
		})

		const store = useHealthStore()
		await store.analyseVault({
			stalenessThreshold: 'never',
			breachEnabled: false,
		})

		const secretPages = get.mock.calls.filter(([url]) =>
			/\/api\/v1\/secrets$/.test(url),
		)
		expect(secretPages.map(([, cfg]) => cfg.params.page)).toEqual([1, 2])
		// The reuse between row 0 (page one) and row 101 (page two) is found.
		expect(store.summary.reusedCount).toBe(2)
	})
})
