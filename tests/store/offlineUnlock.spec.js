/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Offline unlock from a populated cache: the cached suite envelope (which
 * carries its own KDF parameters) is handed to the session unlock with the
 * master password, the cached vault is opened in the browser, and no request
 * goes to the server.
 *
 * @spec openspec/specs/offline-readonly-cache/spec.md#scenario-offline-unlock-opens-the-vault-for-reading
 */

import axios from '@nextcloud/axios'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

let snapshot = null
vi.mock('../../src/offline/cache.js', () => ({
	isCacheAvailable: () => true,
	readQueue: async () => [],
	putQueueEntry: async () => {},
	deleteQueueEntry: async () => {},
	clearQueue: async () => {},
	readSnapshot: async () => snapshot,
	writeSnapshot: async () => true,
	purge: async () => {},
}))

const { useOfflineStore } = await import('../../src/store/modules/offline.js')
const { useSessionStore } = await import('../../src/store/modules/session.js')
const { encryptSnapshot } = await import('../../src/offline/snapshot.js')

const SYNCED = '2026-10-01T10:00:00+00:00'

describe('offline unlock', () => {
	let aesKey

	beforeEach(async () => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
		aesKey = await crypto.subtle.generateKey(
			{ name: 'AES-GCM', length: 256 },
			false,
			['encrypt', 'decrypt'],
		)
		snapshot = await encryptSnapshot(aesKey, {
			suite: { id: 'suite-1', certificate: 'CERT', privateKey: 'ENVELOPE' },
			secrets: [
				{
					id: 's1',
					name: 'Pump station router',
					typeId: 'login',
					key: 'RSA-CT',
				},
			],
			folders: [{ id: 'f1', parentId: null, name: 'Waterschap' }],
			syncedAt: SYNCED,
		})
	})

	it('opens the cached vault for reading from the master password alone, with no server request', async () => {
		const get = vi.spyOn(axios, 'get')
		const post = vi.spyOn(axios, 'post')
		const session = useSessionStore()
		session.unlockFromBlob = vi.fn(async () => {
			session.aesKey = aesKey
		})
		const offline = useOfflineStore()
		offline.online = false

		await expect(offline.unlockOffline('correct horse')).resolves.toBe(true)

		expect(session.unlockFromBlob).toHaveBeenCalledWith({
			privateKeyEnvelope: 'ENVELOPE',
			certificate: 'CERT',
			suiteId: 'suite-1',
			masterPassword: 'correct horse',
		})
		expect(offline.servedFromCache).toBe(true)
		expect(offline.syncedAt).toBe(SYNCED)
		expect(offline.vault.secrets[0].name).toBe('Pump station router')
		expect(offline.vault.secrets[0].key).toBe('RSA-CT')
		expect(offline.vault.folders[0].name).toBe('Waterschap')
		expect(get).not.toHaveBeenCalled()
		expect(post).not.toHaveBeenCalled()
	})

	it('refuses without a cached envelope and opens nothing', async () => {
		snapshot = null
		const offline = useOfflineStore()

		await expect(offline.unlockOffline('correct horse')).rejects.toThrow(
			'No offline snapshot available',
		)
		expect(offline.servedFromCache).toBe(false)
	})
})
