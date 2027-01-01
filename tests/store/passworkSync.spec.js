/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The passwork-sync store: item maps over the passwork-sync endpoints, one
 * run at a time, folder paths below the team folder, and uploaded
 * attachments identified by the id Keepiq gave them.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-008
 */

import axios from '@nextcloud/axios'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
	listRows,
	markSyncWrites,
	resolveFolderPath,
	teamFolderRoot,
	uploadAndIdentify,
	usePassworkSyncStore,
} from '../../src/store/modules/passworkSync.js'

beforeEach(() => {
	setActivePinia(createPinia())
})

afterEach(() => {
	vi.restoreAllMocks()
})

describe('passworkSync store', () => {
	it('reads item maps and writes one per item over the passwork-sync routes', async () => {
		const get = vi
			.spyOn(axios, 'get')
			.mockResolvedValue({ data: [{ passworkItemId: 'p1' }] })
		const put = vi.spyOn(axios, 'put').mockResolvedValue({ data: { id: 'm1' } })
		const store = usePassworkSyncStore()

		expect(await store.fetchItemMaps('vm 1')).toEqual([{ passworkItemId: 'p1' }])
		expect(get.mock.calls[0][0]).toContain(
			'/apps/keepiq/api/v1/passwork-sync/vault-maps/vm%201/items',
		)

		const row = {
			vaultMapId: 'vm1',
			secretId: 's1',
			fingerprint: 'f',
			attachments: [],
		}
		await store.saveItemMap('p1', row)
		expect(put.mock.calls[0][0]).toContain(
			'/apps/keepiq/api/v1/passwork-sync/items/p1',
		)
		expect(put.mock.calls[0][1]).toEqual(row)
	})

	it('puts the secrets of a vault map in the folder of its team folder', () => {
		const store = {
			owned: [{ id: 't1', folderId: 'f1' }],
			memberOf: [{ id: 't2', folderId: 'f2' }],
		}
		expect(teamFolderRoot(store, 't1')).toBe('f1')
		expect(teamFolderRoot(store, 't2')).toBe('f2')
		expect(teamFolderRoot(store, 'unknown')).toBe('unknown')
	})

	it('reads the {results} answer the passwork-sync routes give', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: { results: [{ passworkItemId: 'p1' }] },
		})
		const store = usePassworkSyncStore()

		expect(await store.fetchItemMaps('vm1')).toEqual([{ passworkItemId: 'p1' }])
		expect(await store.fetchVaultMaps()).toEqual([{ passworkItemId: 'p1' }])
		expect(store.vaultMaps).toEqual([{ passworkItemId: 'p1' }])
	})

	it('reads no rows from an answer of another shape', () => {
		expect(listRows(null)).toEqual([])
		expect(listRows({ results: 'x' })).toEqual([])
	})

	it('refuses a second run while one is going and clears running afterwards', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: [] })
		const store = usePassworkSyncStore()
		let release
		const client = {
			listFolders: () =>
				new Promise((resolve) => {
					release = () => resolve([])
				}),
			searchItems: async () => [],
			getItems: async () => [],
		}
		const writer = {}
		const vaultMap = { id: 'vm1', passworkVaultId: 'v1', teamFolderId: 't1' }

		const first = store.run(vaultMap, { client, privateKey: null, writer })
		await vi.waitFor(() => expect(release).toBeTypeOf('function'))
		await expect(
			store.run(vaultMap, { client, privateKey: null, writer }),
		).rejects.toMatchObject({ code: 'running' })
		release()
		expect(await first).toMatchObject({
			created: 0,
			unchanged: 0,
			trashed: 0,
			failed: [],
		})
		expect(store.running).toBe(false)
		expect(store.report).toMatchObject({ created: 0 })
	})

	it('marks writes to Keepiq with the sync header and leaves reads and other hosts alone', () => {
		let handler
		const client = {
			interceptors: {
				request: {
					use: (fn) => {
						handler = fn
						return 7
					},
					eject: vi.fn(),
				},
			},
		}
		const unmark = markSyncWrites(client)
		const write = handler({
			method: 'post',
			url: '/index.php/apps/keepiq/api/v1/secrets',
			headers: {},
		})
		expect(write.headers['X-Keepiq-Sync']).toBe('passwork')
		const read = handler({
			method: 'get',
			url: '/index.php/apps/keepiq/api/v1/secrets',
			headers: {},
		})
		expect(read.headers['X-Keepiq-Sync']).toBeUndefined()
		const other = handler({
			method: 'post',
			url: '/index.php/apps/files/api/v1/x',
			headers: {},
		})
		expect(other.headers['X-Keepiq-Sync']).toBeUndefined()
		unmark()
		expect(client.interceptors.request.eject).toHaveBeenCalledWith(7)
	})

	it('removes the sync mark once the run ends', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: [] })
		const use = vi.fn(() => 3)
		const eject = vi.fn()
		const original = axios.interceptors
		axios.interceptors = { request: { use, eject } }
		const store = usePassworkSyncStore()
		const client = {
			listFolders: async () => [],
			searchItems: async () => [],
			getItems: async () => [],
		}
		await store.run(
			{ id: 'vm1', passworkVaultId: 'v1', teamFolderId: 't1' },
			{ client, privateKey: null, writer: {} },
		)
		axios.interceptors = original
		expect(use).toHaveBeenCalledTimes(1)
		expect(eject).toHaveBeenCalledWith(3)
	})

	it('finds or creates each folder of the path below the team folder', async () => {
		const folderStore = {
			folders: [{ id: 'mail', parentId: 'team', name: 'Mail' }],
			createFolder: vi.fn(async (name, parentId) => ({
				id: `${parentId}>${name}`,
			})),
		}
		expect(await resolveFolderPath(folderStore, 'team', '')).toBe('team')
		expect(await resolveFolderPath(folderStore, 'team', 'Mail/Relays')).toBe(
			'mail>Relays',
		)
		expect(folderStore.createFolder).toHaveBeenCalledTimes(1)
		expect(folderStore.createFolder).toHaveBeenCalledWith('Relays', 'mail')
	})

	it('returns the id of the attachment the upload added', async () => {
		const attachmentStore = {
			attachments: [],
			fetchAttachments: vi.fn(async function () {
				this.attachments = this.uploaded
					? [{ id: 'old' }, { id: 'new' }]
					: [{ id: 'old' }]
			}),
			uploadFile: vi.fn(async function () {
				this.uploaded = true
			}),
		}
		const id = await uploadAndIdentify(attachmentStore, 's1', {
			name: 'a.txt',
			bytes: new Uint8Array([1, 2]),
		})
		expect(id).toBe('new')
		expect(attachmentStore.uploadFile.mock.calls[0][1].name).toBe('a.txt')
	})
})
