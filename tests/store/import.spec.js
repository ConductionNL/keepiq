/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for `useImportStore` (`src/store/modules/import.js`).
 *
 * Locks down the commit pipeline:
 *  - Sensitive fields are encrypted client-side BEFORE the POST — the request
 *    body never contains plaintext (mirrors the link-share / export guard).
 *  - The export → import round-trip: a `.doriath-backup` written by the export
 *    serializer parses back into importable rows that commit + decrypt to the
 *    original plaintext.
 *  - Chunking at 50, one retry then reject on a failed chunk, per-index
 *    failures land in the rejected list, duplicate skip vs import-as-copy.
 *  - No localStorage / sessionStorage / IndexedDB writes (persistence guard).
 *
 * Runs under jsdom for Pinia + WebCrypto (the real RSA encrypt path).
 *
 * @spec openspec/specs/secret-import/spec.md#requirement-chunked-batch-commit
 */

import axios from '@nextcloud/axios'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { rsaDecrypt } from '../../src/crypto/rsa.js'
import { encryptBackup } from '../../src/export/backup.js'
import { serializeVault } from '../../src/export/serializer.js'
import { parseBitwardenJson } from '../../src/import/parsers/bitwarden.js'
import { resetPolicyCache } from '../../src/policy/policy.js'
import { useFolderStore } from '../../src/store/modules/folder.js'
import { COMMIT_CHUNK_SIZE, useImportStore } from '../../src/store/modules/import.js'
import { useSecretStore } from '../../src/store/modules/secret.js'
import { useSessionStore } from '../../src/store/modules/session.js'
import { sharedKeyPair } from '../vitest/fixtures/rsa-fixtures.js'

/**
 * Unlock the session store with the shared RSA-4096 key pair so the real
 * encrypt path runs and the test can decrypt to verify the round-trip.
 *
 * The key material comes from `tests/vitest/fixtures/rsa-fixtures.js`, which
 * imports a committed 4096-bit pair rather than generating one. A live
 * `generateKeyPair()` is a random prime search with unbounded runtime; nine of
 * them in this file (one per `unlockSession()` call) pushed the round-trip test
 * past vitest's 5000ms default in ConductionNL/keepiq run 30884131373, and
 * caching a *generated* pair still left the first call on the timed path — that
 * residual coin flip is what then timed out `emergencyEnvelope.spec.js` in run
 * 31083918823. Every assertion still runs real RSA-OAEP against a real key;
 * these tests assert the crypto round-trip, never key freshness. Pinia is
 * recreated per test by `beforeEach`, so no store state leaks between cases.
 *
 * @return {Promise<CryptoKey>} The private key for decryption assertions.
 */
async function unlockSession() {
	const { privateKey, publicKeyPem } = await sharedKeyPair()
	const session = useSessionStore()
	session.certificate = publicKeyPem
	session.cryptoKey = privateKey
	return privateKey
}

describe('useImportStore', () => {
	let lsSpy

	beforeEach(() => {
		setActivePinia(createPinia())
		lsSpy = vi.spyOn(Storage.prototype, 'setItem')
	})

	it('encrypts sensitive fields client-side; the request body has no plaintext', async () => {
		const privateKey = await unlockSession()
		vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()

		let body = null
		vi.spyOn(axios, 'post').mockImplementation(async (url, payload) => {
			body = payload
			return {
				data: {
					results: payload.items.map((_, i) => ({
						index: i,
						status: 'created',
						secretId: 's' + i,
					})),
				},
			}
		})

		const store = useImportStore()
		store.rows = [
			{
				sourceRow: 1,
				name: 'GitHub',
				url: 'https://github.com',
				login: 'octocat',
				password: 'hunter2-PLAINTEXT',
				additionalFields: { notes: 'secret-note' },
				folder: 'Work/CI',
				errors: [],
			},
		]
		await store.commit()

		const serialized = JSON.stringify(body)
		expect(serialized).not.toContain('hunter2-PLAINTEXT')
		expect(serialized).not.toContain('octocat')
		expect(serialized).not.toContain('secret-note')
		// Plaintext-permitted fields only: name, url, folderPath are present.
		expect(body.items[0].name).toBe('GitHub')
		expect(body.items[0].url).toBe('https://github.com')
		expect(body.items[0].folderPath).toEqual(['Work', 'CI'])
		// Ciphertext decrypts back to the original plaintext.
		expect(await rsaDecrypt(body.items[0].key, privateKey)).toBe(
			'hunter2-PLAINTEXT',
		)
		expect(await rsaDecrypt(body.items[0].login, privateKey)).toBe('octocat')
		expect(store.summary.imported).toBe(1)
	})

	it('round-trips an export .doriath-backup into committed, decryptable secrets', async () => {
		const privateKey = await unlockSession()
		vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()

		// Build a real export payload + encrypted backup envelope.
		const decrypted = [
			{
				name: 'AWS',
				url: 'https://aws.test',
				login: 'admin',
				key: 'aws-key-123',
				additionalFields: null,
				folderId: 'f1',
				type: 'login',
			},
		]
		const folders = [{ id: 'f1', name: 'Cloud', parentId: null }]
		const payload = serializeVault(decrypted, folders, { mode: 'vault' })
		const envelope = await encryptBackup(payload, 'restore-pass')

		const captured = []
		vi.spyOn(axios, 'post').mockImplementation(async (url, b) => {
			captured.push(b)
			return {
				data: {
					results: b.items.map((_, i) => ({
						index: i,
						status: 'created',
						secretId: 'x' + i,
					})),
				},
			}
		})

		const store = useImportStore()
		await store.parseFile(JSON.stringify(envelope), 'doriath-backup', {
			passphrase: 'restore-pass',
		})
		expect(store.rows).toHaveLength(1)
		await store.detectDuplicates()
		await store.commit()

		const item = captured[0].items[0]
		expect(item.name).toBe('AWS')
		expect(item.folderPath).toEqual(['Cloud'])
		expect(await rsaDecrypt(item.key, privateKey)).toBe('aws-key-123')
		expect(store.summary.imported).toBe(1)
	})

	it('marks the duplicate check as running and finds every row already in the vault', async () => {
		const store = useImportStore()
		const secretStore = useSecretStore()
		let during = null
		vi.spyOn(secretStore, 'fetchAllSecrets').mockImplementation(async () => {
			during = store.checkingDuplicates
			secretStore.secrets = [{ name: ' GitHub ', url: 'HTTPS://github.com/' }]
		})
		store.rows = [
			{ sourceRow: 1, name: 'github', url: 'https://github.com', errors: [] },
			{ sourceRow: 2, name: 'New', url: 'https://new.test', errors: [] },
		]
		expect(await store.detectDuplicates()).toBe(true)
		expect(during).toBe(true)
		expect(store.checkingDuplicates).toBe(false)
		expect(store.duplicates.map((d) => d.sourceRow)).toEqual([1])
	})

	it('discards a duplicate check that was cancelled while it ran', async () => {
		const store = useImportStore()
		const secretStore = useSecretStore()
		vi.spyOn(secretStore, 'fetchAllSecrets').mockImplementation(async () => {
			store.reset()
			secretStore.secrets = [{ name: 'GitHub', url: 'https://github.com' }]
		})
		store.rows = [{ sourceRow: 1, name: 'GitHub', url: 'https://github.com', errors: [] }]
		store.step = 'folders'
		expect(await store.detectDuplicates()).toBe(false)
		expect(store.step).toBe('pick')
		expect(store.duplicates).toEqual([])
		expect(store.checkingDuplicates).toBe(false)
	})

	it('lists the rejected seventh secret of a restored backup as row 7 with the reason the server gave', async () => {
		await unlockSession()
		vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()
		vi.spyOn(axios, 'post').mockImplementation(async (_url, body) => ({
			data: {
				results: body.items.map((item, index) =>
					item.name === ''
						? { index, status: 'failed', error: 'Missing name' }
						: { index, status: 'created', secretId: `ok-${index}` },
				),
			},
		}))
		const secrets = Array.from({ length: 7 }, (_, i) => ({
			name: i === 6 ? '' : `Secret ${i + 1}`,
			url: 'https://example.test',
			login: 'l',
			password: 'k',
			additionalFields: null,
			folder: '',
			type: 'login',
		}))
		const envelope = await encryptBackup(
			{ format: 'keepiq-vault', version: 1, secrets, folders: [] },
			'restore-pass',
		)

		const store = useImportStore()
		await store.parseFile(JSON.stringify(envelope), 'doriath-backup', {
			passphrase: 'restore-pass',
		})
		await store.commit()

		expect(store.summary.imported).toBe(6)
		expect(store.summary.rejectedRows).toEqual([
			{ sourceRow: 7, reason: 'Missing name', name: '' },
		])
	})

	it('refuses to commit while the vault is locked', async () => {
		const store = useImportStore()
		store.rows = [
			{ sourceRow: 1, name: 'A', password: 'x', folder: '', errors: [] },
		]

		await expect(store.commit()).rejects.toThrow('Vault is locked')
		expect(store.step).not.toBe('commit')
		expect(store.loading).toBe(false)
	})

	it('builds the summary across chunks: distinct folders, unknown indexes and a flattened root folder name', async () => {
		await unlockSession()
		vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()
		const bodies = []
		vi.spyOn(axios, 'post').mockImplementation(async (url, payload) => {
			bodies.push(payload)
			const results = payload.items.map((_, i) => ({
				index: i,
				status: 'created',
				secretId: 's' + i,
			}))
			if (bodies.length === 2) {
				results.push({ index: 999, status: 'failed' })
			}
			return { data: { results, foldersCreated: ['root-a', 'root-a/Work'] } }
		})

		const store = useImportStore()
		store.rows = Array.from({ length: COMMIT_CHUNK_SIZE + 1 }, (_, i) => ({
			sourceRow: i + 1,
			name: 'S' + i,
			password: 'p',
			folder: 'Work',
			errors: [],
		}))
		await store.commit({ rootFolder: ' root/a ' })

		expect(bodies).toHaveLength(2)
		expect(bodies[0].items[0].folderPath).toEqual(['root-a', 'Work'])
		expect(bodies[0].folders).toEqual([['root-a', 'Work']])
		expect(store.step).toBe('summary')
		expect(store.loading).toBe(false)
		expect(store.summary).toEqual({
			imported: COMMIT_CHUNK_SIZE + 1,
			skippedDuplicates: 0,
			rejected: 1,
			foldersCreated: 2,
			tagged: 0,
			rejectedRows: [
				{ sourceRow: 999, reason: 'rejected by server', name: '' },
			],
			createdTypes: [],
			typeFallbacks: [],
			teamFolders: 0,
			teamFolderFailures: [],
			vaultPlacements: [],
			omittedFields: [],
		})
	})

	it("keeps a parser's verbatim folder segments and stores row tags on the created items", async () => {
		await unlockSession()
		const secretStore = useSecretStore()
		vi.spyOn(secretStore, 'fetchSecrets').mockResolvedValue()
		const setTags = vi.spyOn(secretStore, 'setTags').mockResolvedValue([])
		let body = null
		vi.spyOn(axios, 'post').mockImplementation(async (url, payload) => {
			body = payload
			return {
				data: {
					results: payload.items.map((_, i) => ({
						index: i,
						status: i === 2 ? 'failed' : 'created',
						secretId: 'id-' + i,
					})),
				},
			}
		})

		const store = useImportStore()
		store.rows = [
			{
				sourceRow: 1,
				name: 'A',
				password: 'p',
				folder: 'Clients A/B/Web',
				folderPath: ['Clients A/B', 'Web'],
				tags: ['prod', ' ssh '],
				errors: [],
			},
			{ sourceRow: 2, name: 'B', password: 'p', folder: 'X/Y', errors: [] },
			{ sourceRow: 3, name: 'C', password: 'p', tags: ['lost'], errors: [] },
		]
		await store.commit()

		expect(body.items[0].folderPath).toEqual(['Clients A-B', 'Web'])
		expect(body.items[1].folderPath).toEqual(['X', 'Y'])
		expect(body.folders).toEqual([
			['Clients A-B', 'Web'],
			['X', 'Y'],
		])
		expect(JSON.stringify(body)).not.toContain('prod')
		expect(setTags).toHaveBeenCalledTimes(1)
		expect(setTags).toHaveBeenCalledWith('id-0', ['prod', 'ssh'])
		expect(store.summary.tagged).toBe(1)
	})

	it('creates the source folders no item lands in, reusing existing ones', async () => {
		await unlockSession()
		vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()
		const folderStore = useFolderStore()
		vi.spyOn(folderStore, 'fetchFolders').mockImplementation(async () => {
			folderStore.folders = [
				{ id: 'r', name: 'root', parentId: null },
				{ id: 't', name: 'Team', parentId: 'r' },
			]
		})
		let next = 0
		const createFolder = vi
			.spyOn(folderStore, 'createFolder')
			.mockImplementation(async (name, parentId) => {
				const folder = { id: 'n' + next++, name, parentId }
				folderStore.folders.push(folder)
				return folder
			})
		vi.spyOn(axios, 'post').mockResolvedValue({
			data: {
				results: [{ index: 0, status: 'created', secretId: 'a' }],
				foldersCreated: ['root/Team', 'root/Team/Infra'],
			},
		})

		const store = useImportStore()
		const rows = [
			{
				sourceRow: 1,
				name: 'A',
				password: 'p',
				folderPath: ['Team', 'Infra'],
				errors: [],
			},
		]
		Object.defineProperty(rows, 'folderPaths', {
			configurable: true,
			writable: true,
			value: [
				['Team'],
				['Team', 'Infra'],
				['Team', 'Old / empty'],
				['Empty vault'],
			],
		})
		store.rows = rows
		await store.commit({ rootFolder: 'root' })

		expect(createFolder.mock.calls).toEqual([
			['Old - empty', 't'],
			['Empty vault', 'r'],
		])
		expect(store.summary.foldersCreated).toBe(4)
	})

	it("carries a Passwork export's empty vault from parse to commit", async () => {
		await unlockSession()
		vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()
		const folderStore = useFolderStore()
		vi.spyOn(folderStore, 'fetchFolders').mockResolvedValue()
		const createFolder = vi
			.spyOn(folderStore, 'createFolder')
			.mockResolvedValue({ id: 'e' })
		vi.spyOn(axios, 'post').mockResolvedValue({
			data: { results: [{ index: 0, status: 'created', secretId: 'a' }] },
		})

		const store = useImportStore()
		await store.parseFile(
			JSON.stringify({
				vaults: [
					{ id: 'v1', name: 'Team' },
					{ id: 'v2', name: 'Empty vault' },
				],
				passwords: [{ vaultId: 'v1', fields: { name: 'A', password: 'p' } }],
			}),
			'passwork-json',
		)
		await store.commit()

		expect(createFolder.mock.calls).toEqual([['Empty vault', null]])
	})

	it('chunks at 50 and reports progress', async () => {
		await unlockSession()
		vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()
		const calls = []
		vi.spyOn(axios, 'post').mockImplementation(async (url, b) => {
			calls.push(b.items.length)
			return {
				data: {
					results: b.items.map((_, i) => ({
						index: i,
						status: 'created',
						secretId: 'y',
					})),
				},
			}
		})

		const store = useImportStore()
		store.rows = Array.from({ length: 120 }, (_, i) => ({
			sourceRow: i + 1,
			name: 'S' + i,
			url: null,
			login: null,
			password: 'p',
			additionalFields: null,
			folder: '',
			errors: [],
		}))
		await store.commit()

		expect(calls).toEqual([COMMIT_CHUNK_SIZE, COMMIT_CHUNK_SIZE, 20])
		expect(store.totalChunks).toBe(3)
		expect(store.committedChunks).toBe(3)
		expect(store.summary.imported).toBe(120)
	})

	it('retries a failed chunk once, then rejects its rows', async () => {
		await unlockSession()
		vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()
		vi.spyOn(axios, 'post').mockRejectedValue(new Error('5xx'))

		const store = useImportStore()
		store.rows = [
			{
				sourceRow: 1,
				name: 'X',
				url: null,
				login: null,
				password: 'p',
				additionalFields: null,
				folder: '',
				errors: [],
			},
		]
		await store.commit()

		expect(store.summary.imported).toBe(0)
		expect(store.summary.rejected).toBe(1)
		expect(store.rejected[0].reason).toBe('server error')
	})

	it('folds per-index server failures into the rejected list', async () => {
		await unlockSession()
		vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()
		vi.spyOn(axios, 'post').mockImplementation(async (_url, _b) => ({
			data: {
				results: [
					{ index: 0, status: 'created', secretId: 'ok' },
					{ index: 1, status: 'failed', error: 'bad item' },
				],
			},
		}))

		const store = useImportStore()
		store.rows = [
			{
				sourceRow: 1,
				name: 'Good',
				url: null,
				login: null,
				password: 'p',
				additionalFields: null,
				folder: '',
				errors: [],
			},
			{
				sourceRow: 2,
				name: 'Bad',
				url: null,
				login: null,
				password: 'p',
				additionalFields: null,
				folder: '',
				errors: [],
			},
		]
		await store.commit()

		expect(store.summary.imported).toBe(1)
		expect(store.summary.rejected).toBe(1)
		expect(store.rejected[0].reason).toBe('bad item')
	})

	it('detects duplicates and honours skip vs import-as-copy', async () => {
		const privateKey = await unlockSession()
		// Existing vault has one matching secret (same name+url).
		const secretStore = useSecretStore()
		vi.spyOn(secretStore, 'fetchSecrets').mockImplementation(async () => {
			secretStore.secrets = [{ name: 'GitHub', url: 'https://github.com' }]
		})
		const captured = []
		vi.spyOn(axios, 'post').mockImplementation(async (url, b) => {
			captured.push(b)
			return {
				data: {
					results: b.items.map((_, i) => ({
						index: i,
						status: 'created',
						secretId: 'z',
					})),
				},
			}
		})

		const store = useImportStore()
		store.rows = [
			{
				sourceRow: 1,
				name: 'GitHub',
				url: 'https://github.com/',
				login: null,
				password: 'p',
				additionalFields: null,
				folder: '',
				errors: [],
			},
			{
				sourceRow: 2,
				name: 'New',
				url: 'https://new.test',
				login: null,
				password: 'p',
				additionalFields: null,
				folder: '',
				errors: [],
			},
		]
		await store.detectDuplicates()
		expect(store.duplicates).toHaveLength(1)
		expect(store.duplicateResolutions[1]).toBe('skip')

		// Default skip: only the non-duplicate commits.
		await store.commit()
		expect(captured[0].items).toHaveLength(1)
		expect(captured[0].items[0].name).toBe('New')
		expect(store.summary.skippedDuplicates).toBe(1)

		// Now import-as-copy: the duplicate commits with a suffix.
		store.reset()
		store.rows = [
			{
				sourceRow: 1,
				name: 'GitHub',
				url: 'https://github.com/',
				login: null,
				password: 'p',
				additionalFields: null,
				folder: '',
				errors: [],
			},
		]
		await store.detectDuplicates()
		store.resolveDuplicate(1, 'copy')
		captured.length = 0
		await store.commit()
		expect(captured[0].items[0].name).toBe('GitHub (imported)')
		// Sanity: encryption still applied.
		expect(await rsaDecrypt(captured[0].items[0].key, privateKey)).toBe('p')
	})

	it('reset() releases all plaintext rows', async () => {
		const store = useImportStore()
		store.rows = [{ sourceRow: 1, name: 'X', password: 'p', errors: [] }]
		store.reset()
		expect(store.rows).toEqual([])
		expect(store.step).toBe('pick')
		expect(store.summary).toBeNull()
	})

	it('never writes secrets to local or session storage', async () => {
		await unlockSession()
		vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()
		vi.spyOn(axios, 'post').mockImplementation(async (url, b) => ({
			data: {
				results: b.items.map((_, i) => ({
					index: i,
					status: 'created',
					secretId: 's',
				})),
			},
		}))

		const store = useImportStore()
		store.rows = [
			{
				sourceRow: 1,
				name: 'X',
				url: null,
				login: 'u',
				password: 'plain-secret',
				additionalFields: null,
				folder: '',
				errors: [],
			},
		]
		await store.commit()

		for (const call of lsSpy.mock.calls) {
			expect(JSON.stringify(call)).not.toContain('plain-secret')
		}
	})

	it('imports a Bitwarden login with its code and passkeys as one encrypted item (keepiq#1327)', async () => {
		const privateKey = await unlockSession()
		let posted = null
		vi.spyOn(axios, 'post').mockImplementation(async (url, body) => {
			posted = body
			return {
				data: {
					results: body.items.map((_, i) => ({
						index: i,
						status: 'created',
						secretId: `s${i}`,
					})),
					foldersCreated: [],
				},
			}
		})

		const store = useImportStore()
		await store.parseFile(
			JSON.stringify({
				items: [
					{
						type: 1,
						name: 'GitHub',
						notes: 'n',
						login: {
							username: 'alice',
							password: 'pw',
							uri: 'https://github.com',
							totp: 'JBSWY3DPEHPK3PXP',
							fido2Credentials: [
								{
									credentialId: 'CRED',
									rpId: 'github.com',
									keyValue: 'PASSKEY_PRIVATE',
								},
							],
						},
					},
					{
						type: 1,
						name: 'Plain',
						login: { username: 'bob', password: 'x' },
					},
				],
			}),
			'bitwarden',
		)

		// One row per entry: no `(TOTP)` or `(passkey)` rows.
		expect(store.rows.map((row) => row.name)).toEqual(['GitHub', 'Plain'])
		expect(store.rows.every((row) => row.type === 'login')).toBe(true)

		await store.commit()
		expect(posted.items).toHaveLength(2)
		const [github, plain] = posted.items
		// Neither the seed nor the private key is ever plaintext on the wire.
		expect(JSON.stringify(posted)).not.toContain('JBSWY3DPEHPK3PXP')
		expect(JSON.stringify(posted)).not.toContain('PASSKEY_PRIVATE')
		expect(await rsaDecrypt(github.totp, privateKey)).toBe('JBSWY3DPEHPK3PXP')
		const passkeys = JSON.parse(await rsaDecrypt(github.passkeys, privateKey))
		expect(passkeys).toHaveLength(1)
		expect(passkeys[0].privateKey).toBe('PASSKEY_PRIVATE')
		expect(
			JSON.parse(await rsaDecrypt(github.additionalFields, privateKey)),
		).toEqual({
			notes: 'n',
		})
		// A login without them sends neither field, not an encrypted ''.
		expect('totp' in plain).toBe(false)
		expect('passkeys' in plain).toBe(false)
	})

	it("restores a login's code and passkeys from a backup", async () => {
		const privateKey = await unlockSession()
		vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()
		const posted = []
		vi.spyOn(axios, 'post').mockImplementation(async (url, body) => {
			posted.push(...body.items)
			return {
				data: {
					results: body.items.map((_, i) => ({
						index: i,
						status: 'created',
						secretId: `r${i}`,
					})),
					foldersCreated: [],
				},
			}
		})
		const passkeys = JSON.stringify([
			{ credentialId: 'CRED', rpId: 'bank.example', privateKey: 'PK' },
		])
		const payload = serializeVault(
			[
				{
					name: 'Bank',
					key: 'pw',
					login: 'alice',
					totp: 'JBSWY3DPEHPK3PXP',
					passkeys,
					folderId: null,
					type: 'login',
				},
				{
					name: 'Plain',
					key: 'x',
					login: null,
					totp: '',
					passkeys: '',
					folderId: null,
					type: 'login',
				},
			],
			[],
		)
		const envelope = await encryptBackup(payload, 'restore-pass')

		const store = useImportStore()
		await store.parseFile(JSON.stringify(envelope), 'doriath-backup', {
			passphrase: 'restore-pass',
		})
		await store.commit()

		const byName = Object.fromEntries(posted.map((item) => [item.name, item]))
		expect(await rsaDecrypt(byName.Bank.totp, privateKey)).toBe(
			'JBSWY3DPEHPK3PXP',
		)
		expect(await rsaDecrypt(byName.Bank.passkeys, privateKey)).toBe(passkeys)
		expect('totp' in byName.Plain).toBe(false)
		expect('passkeys' in byName.Plain).toBe(false)
	})

	it('stamps the resolved totp type id on committed totp items, seed stays ciphertext', async () => {
		const privateKey = await unlockSession()

		// Seed the type store so commit resolves the totp type id without a fetch.
		const { useSecretTypeStore } =
			await import('../../src/store/modules/secretType.js')
		useSecretTypeStore().types = [{ id: 'type-totp-uuid', name: 'totp' }]

		let posted = null
		vi.spyOn(axios, 'post').mockImplementation(async (url, body) => {
			posted = body
			return {
				data: {
					results: body.items.map((_, i) => ({
						index: i,
						status: 'created',
						secretId: `s${i}`,
					})),
					foldersCreated: [],
				},
			}
		})

		const store = useImportStore()
		store.rows = [
			{
				sourceRow: 1,
				name: 'GH authenticator',
				url: null,
				login: null,
				password: 'JBSWY3DPEHPK3PXP',
				additionalFields: null,
				folder: '',
				type: 'totp',
				errors: [],
			},
		]
		await store.commit()

		const item = posted.items[0]
		expect(item.typeId).toBe('type-totp-uuid')
		// The seed is ciphertext in `key`, never plaintext on the wire.
		expect(JSON.stringify(posted)).not.toContain('JBSWY3DPEHPK3PXP')
		expect(await rsaDecrypt(item.key, privateKey)).toBe('JBSWY3DPEHPK3PXP')
	})

	describe('restoring secret types from a backup (keepiq#749)', () => {
		// System type ids are UUID v5 of the type name, the same on every
		// instance (lib/Repair/SeedSecretTypes.php deterministicId()); a custom
		// type id is random.
		const TYPE_IDS = {
			login: '307f9df3-b31f-519e-bb55-748490bb9b11',
			api_key: '398f4274-0cda-5c40-8cf2-34124657b1d5',
			ssh_key: 'fd2e8ebb-4603-52d0-b83b-504e01a9d81a',
			note: 'cc565d72-e4eb-5103-a636-b954ecb94bdd',
			totp: 'ad4d6696-3cca-56c5-9112-fc594139c284',
			vpnProfile: '5b0e1c2a-7d4f-4e8a-9c61-2f3a8b7d9e10',
			customNote: 'e7a1c9d2-3b4f-4a5e-8c6d-9f0b1a2c3d4e',
		}

		/**
		 * Seed the vault's types: the system types, a custom "vpn_profile" and
		 * a custom type that shares the system name "note" (listed first).
		 *
		 * @return {Promise<void>}
		 */
		async function seedVaultTypes() {
			const { useSecretTypeStore } =
				await import('../../src/store/modules/secretType.js')
			useSecretTypeStore().types = [
				{ id: TYPE_IDS.customNote, name: 'note', scope: 'user' },
				{ id: TYPE_IDS.login, name: 'login', scope: 'system' },
				{ id: TYPE_IDS.api_key, name: 'api_key', scope: 'system' },
				{ id: TYPE_IDS.ssh_key, name: 'ssh_key', scope: 'system' },
				{ id: TYPE_IDS.note, name: 'note', scope: 'system' },
				{ id: TYPE_IDS.totp, name: 'totp', scope: 'system' },
				{ id: TYPE_IDS.vpnProfile, name: 'vpn_profile', scope: 'user' },
			]
		}

		/**
		 * Restore a backup payload through the real backup encryption, the
		 * registered backup parser and the store's commit, and return the
		 * committed items by name.
		 *
		 * @param {object} payload The vault payload to back up.
		 * @return {Promise<Object<string, object>>} Committed items by name.
		 */
		async function restore(payload) {
			vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()
			const envelope = await encryptBackup(payload, 'restore-pass')
			const posted = []
			vi.spyOn(axios, 'post').mockImplementation(async (url, body) => {
				posted.push(...body.items)
				return {
					data: {
						results: body.items.map((_, i) => ({
							index: i,
							status: 'created',
							secretId: `r${i}`,
						})),
						foldersCreated: [],
					},
				}
			})
			const store = useImportStore()
			await store.parseFile(JSON.stringify(envelope), 'doriath-backup', {
				passphrase: 'restore-pass',
			})
			await store.commit()
			return Object.fromEntries(posted.map((item) => [item.name, item]))
		}

		it('keeps the type id the export wrote from the server secret', async () => {
			await unlockSession()
			await seedVaultTypes()

			// Decrypted server secrets carry `typeId` (a UUID) and no `type`.
			const decrypted = [
				{
					name: 'Deploy key',
					key: 'ssh-ed25519 AAAA',
					login: null,
					folderId: null,
					typeId: TYPE_IDS.ssh_key,
				},
				{
					name: 'Recovery codes',
					key: 'codes',
					login: null,
					folderId: null,
					typeId: TYPE_IDS.note,
				},
				{
					name: 'Office VPN',
					key: 'vpn-secret',
					login: 'me',
					folderId: null,
					typeId: TYPE_IDS.vpnProfile,
				},
				{
					name: 'GitHub',
					key: 'hunter2',
					login: 'octocat',
					folderId: null,
					typeId: TYPE_IDS.login,
				},
			]
			const items = await restore(
				serializeVault(decrypted, [], { mode: 'vault' }),
			)

			expect(items['Deploy key'].typeId).toBe(TYPE_IDS.ssh_key)
			expect(items['Recovery codes'].typeId).toBe(TYPE_IDS.note)
			expect(items['Office VPN'].typeId).toBe(TYPE_IDS.vpnProfile)
			expect(items.GitHub.typeId).toBe(TYPE_IDS.login)
		})

		it('maps a type name from an older backup to the vault type id, system type first', async () => {
			await unlockSession()
			await seedVaultTypes()

			const secret = (name, type) => ({
				name,
				url: null,
				login: null,
				password: 'value-' + name,
				additionalFields: null,
				folder: '',
				type,
			})
			const payload = {
				format: 'keepiq-vault',
				version: 1,
				secrets: [
					secret('Deploy key', 'ssh_key'),
					secret('Recovery codes', 'note'),
					secret('Stripe', 'api_key'),
					secret('Office VPN', 'vpn_profile'),
					secret('Mystery', 'type-this-vault-does-not-have'),
				],
				folders: [],
			}
			const items = await restore(payload)

			expect(items['Deploy key'].typeId).toBe(TYPE_IDS.ssh_key)
			// A custom type named "note" exists too; the system type wins.
			expect(items['Recovery codes'].typeId).toBe(TYPE_IDS.note)
			expect(items.Stripe.typeId).toBe(TYPE_IDS.api_key)
			expect(items['Office VPN'].typeId).toBe(TYPE_IDS.vpnProfile)
			// An unknown type falls back to the server's default type.
			expect(items.Mystery.typeId).toBeUndefined()
		})

		it('restores every type by name on a new instance, creating a missing custom type once (D3)', async () => {
			await unlockSession()
			const { useSecretTypeStore } =
				await import('../../src/store/modules/secretType.js')
			const typeStore = useSecretTypeStore()
			// A new instance: the system types only, with their deterministic ids.
			typeStore.types = [
				{ id: TYPE_IDS.login, name: 'login', scope: 'system' },
				{ id: TYPE_IDS.api_key, name: 'api_key', scope: 'system' },
				{ id: TYPE_IDS.totp, name: 'totp', scope: 'system' },
				{ id: 'passkey-uuid', name: 'passkey', scope: 'system' },
			]
			const createType = vi
				.spyOn(typeStore, 'createType')
				.mockImplementation(async (data) => {
					const type = {
						id: 'new-vpn-uuid',
						name: data.name,
						label: data.label,
						scope: data.scope,
					}
					typeStore.types.push(type)
					return type
				})
			const entry = (name, type, typeName, typeLabel) => ({
				name,
				url: null,
				login: null,
				password: 'value-' + name,
				additionalFields: null,
				folder: '',
				type,
				typeName,
				...(typeLabel ? { typeLabel } : {}),
			})
			const items = await restore({
				format: 'keepiq-vault',
				version: 1,
				partial: true,
				omittedFields: ['login'],
				secrets: [
					entry('Authenticator', 'old-instance-totp-id', 'totp'),
					entry('Passkey', 'old-instance-passkey-id', 'passkey'),
					entry('Stripe', 'old-instance-api-id', 'api_key'),
					entry(
						'Office VPN',
						'old-instance-vpn-id',
						'vpn_profile',
						'VPN profile',
					),
					entry(
						'Home VPN',
						'old-instance-vpn-id',
						'vpn_profile',
						'VPN profile',
					),
					entry('Lost', 'old-instance-x-id', 'gone_type'),
				],
				folders: [],
			})

			expect(items.Authenticator.typeId).toBe(TYPE_IDS.totp)
			expect(items.Passkey.typeId).toBe('passkey-uuid')
			expect(items.Stripe.typeId).toBe(TYPE_IDS.api_key)
			expect(items['Office VPN'].typeId).toBe('new-vpn-uuid')
			expect(items['Home VPN'].typeId).toBe('new-vpn-uuid')
			expect(createType).toHaveBeenCalledTimes(1)
			expect(createType).toHaveBeenCalledWith({
				name: 'vpn_profile',
				label: 'VPN profile',
				scope: 'user',
			})
			expect(items.Lost.typeId).toBeUndefined()
			const summary = useImportStore().summary
			expect(summary.createdTypes).toEqual([
				{ name: 'vpn_profile', label: 'VPN profile' },
			])
			expect(summary.typeFallbacks).toEqual([
				{ sourceRow: 6, type: 'gone_type' },
			])
			expect(summary.omittedFields).toEqual(['login'])
		})

		it('falls back to the default type when a custom type cannot be created', async () => {
			await unlockSession()
			await seedVaultTypes()
			const { useSecretTypeStore } =
				await import('../../src/store/modules/secretType.js')
			const createType = vi
				.spyOn(useSecretTypeStore(), 'createType')
				.mockRejectedValue(new Error('403'))
			const entry = (name) => ({
				name,
				password: 'v',
				folder: '',
				type: 'old-id',
				typeName: 'router_admin',
				typeLabel: 'Router admin',
			})
			const items = await restore({
				format: 'keepiq-vault',
				version: 1,
				secrets: [entry('A'), entry('B')],
				folders: [],
			})

			expect(items.A.typeId).toBeUndefined()
			expect(items.B.typeId).toBeUndefined()
			expect(createType).toHaveBeenCalledTimes(1)
			expect(useImportStore().summary.typeFallbacks).toEqual([
				{ sourceRow: 1, type: 'Router admin' },
				{ sourceRow: 2, type: 'Router admin' },
			])
		})
	})

	// @spec openspec/specs/secret-import/spec.md#requirement-folder-and-collection-mapping
	it('places Bitwarden items of collections Work and Work/CI in folders Work and Work/CI', async () => {
		await unlockSession()
		vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()
		let body = null
		vi.spyOn(axios, 'post').mockImplementation(async (url, payload) => {
			body = payload
			return {
				data: {
					results: payload.items.map((_, i) => ({
						index: i,
						status: 'created',
						secretId: 's' + i,
					})),
				},
			}
		})

		const store = useImportStore()
		store.rows = parseBitwardenJson({
			collections: [
				{ id: 'c-work', name: 'Work' },
				{ id: 'c-ci', name: 'Work/CI' },
			],
			items: [
				{
					type: 1,
					name: 'Intranet',
					collectionIds: ['c-work'],
					login: { username: 'u', password: 'p1' },
				},
				{
					type: 1,
					name: 'Runner',
					collectionIds: ['c-ci'],
					login: { username: 'ci', password: 'p2' },
				},
			],
		})
		await store.commit()

		expect(body.items.map((it) => it.folderPath)).toEqual([
			['Work'],
			['Work', 'CI'],
		])
		expect(body.folders).toContainEqual(['Work'])
		expect(body.folders).toContainEqual(['Work', 'CI'])
	})

	it('imports everything beneath one new folder when asked (keepiq#749)', async () => {
		await unlockSession()
		vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()
		let body = null
		vi.spyOn(axios, 'post').mockImplementation(async (url, payload) => {
			body = payload
			return {
				data: {
					results: payload.items.map((_, i) => ({
						index: i,
						status: 'created',
						secretId: 's' + i,
					})),
				},
			}
		})

		const store = useImportStore()
		store.rows = [
			{
				sourceRow: 1,
				name: 'A',
				password: 'x',
				folder: 'Work/CI',
				errors: [],
			},
			{ sourceRow: 2, name: 'B', password: 'y', folder: '', errors: [] },
		]
		await store.commit({ rootFolder: 'bitwarden 2026-10-02' })

		expect(body.items[0].folderPath).toEqual([
			'bitwarden 2026-10-02',
			'Work',
			'CI',
		])
		expect(body.items[1].folderPath).toEqual(['bitwarden 2026-10-02'])
		expect(body.folders).toContainEqual(['bitwarden 2026-10-02', 'Work', 'CI'])
	})

	it('rejects a row below the organisation password policy with its reason (keepiq#746)', async () => {
		await unlockSession()
		resetPolicyCache()
		vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()
		vi.spyOn(axios, 'get').mockImplementation(async (url) => {
			if (url.endsWith('/settings/policy')) {
				return { data: { policy_enabled: true, min_zxcvbn_score: 3 } }
			}
			return { data: [] }
		})
		let body = null
		vi.spyOn(axios, 'post').mockImplementation(async (url, payload) => {
			body = payload
			return {
				data: {
					results: payload.items.map((_, i) => ({
						index: i,
						status: 'created',
						secretId: 's' + i,
					})),
				},
			}
		})

		const store = useImportStore()
		store.rows = [
			{ sourceRow: 1, name: 'Weak', password: 'password', errors: [] },
			{
				sourceRow: 2,
				name: 'Strong',
				password: 'correct-horse-battery-staple-91!',
				errors: [],
			},
		]
		await store.commit()
		resetPolicyCache()

		expect(body.items.map((item) => item.name)).toEqual(['Strong'])
		expect(store.rejected).toHaveLength(1)
		expect(store.rejected[0].sourceRow).toBe(1)
		expect(store.rejected[0].reason).toMatch(/below the org minimum/)
	})
})
