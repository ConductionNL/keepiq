/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Passwork vaults as team folders (passwork-json-import 2b.6b/c): the vault
 * list of a parsed export, sharing each vault folder with its picked members
 * after the commit, a failed share listed in the summary while the items
 * stay, and the option off sharing nothing.
 *
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
 */

import axios from '@nextcloud/axios'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import {
	folderAt,
	passworkVaults,
	shareVaultTeamFolders,
	useVaultSharingStore,
} from '../../src/import/vaultTeamFolders.js'
import { useFolderStore } from '../../src/store/modules/folder.js'
import { useImportStore } from '../../src/store/modules/import.js'
import { useSecretStore } from '../../src/store/modules/secret.js'
import { useSessionStore } from '../../src/store/modules/session.js'
import { useTeamFolderStore } from '../../src/store/modules/teamFolder.js'
import { sharedKeyPair } from '../vitest/fixtures/rsa-fixtures.js'

const FOLDERS = [
	{ id: 'f-ops', name: 'Ops', parentId: null },
	{ id: 'f-fin', name: 'Finance', parentId: null },
	{ id: 'f-sub', name: 'Ops', parentId: 'f-fin' },
	{ id: 'f-root', name: 'root', parentId: null },
	{ id: 'f-rops', name: 'Ops', parentId: 'f-root' },
]

/**
 * Mock the folder and team folder stores; returns the team folder spies.
 *
 * @param {object} [fail] Vault folder ids whose share fails.
 * @return {object} The spies.
 */
function mockStores(fail = new Set()) {
	const folderStore = useFolderStore()
	vi.spyOn(folderStore, 'fetchFolders').mockImplementation(async () => {
		folderStore.folders = FOLDERS.map((f) => ({ ...f }))
	})
	const teamFolders = useTeamFolderStore()
	return {
		shareFolder: vi
			.spyOn(teamFolders, 'shareFolder')
			.mockImplementation(async (folderId) => {
				if (fail.has(folderId)) {
					throw new Error('refused')
				}
				return { id: 'tf-' + folderId }
			}),
		addMember: vi.spyOn(teamFolders, 'addMember').mockResolvedValue({}),
		runFanOut: vi
			.spyOn(teamFolders, 'runFanOut')
			.mockResolvedValue({ created: 1 }),
	}
}

describe('Passwork vaults as team folders', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
	})

	it('lists the vaults of a Passwork export only, empty vaults included', () => {
		const rows = [
			{ folderPath: ['Ops', 'Infra'] },
			{ folderPath: ['Finance'] },
			{ folderPath: [] },
			{},
		]
		rows.folderPaths = [['Ops'], ['Empty / one'], ['Finance', 'Q1']]
		expect(passworkVaults('passwork-json', rows)).toEqual([
			'Ops',
			'Empty - one',
			'Finance',
		])
		expect(passworkVaults('csv', rows)).toEqual([])
		expect(passworkVaults('passwork-json', null)).toEqual([])
	})

	it('finds a folder by its path of names, not by its name alone', () => {
		expect(folderAt(FOLDERS, ['Ops']).id).toBe('f-ops')
		expect(folderAt(FOLDERS, ['Finance', 'Ops']).id).toBe('f-sub')
		expect(folderAt(FOLDERS, ['root', 'Ops']).id).toBe('f-rops')
		expect(folderAt(FOLDERS, ['Missing'])).toBeUndefined()
	})

	it('shares each vault folder with its picked members and fans out', async () => {
		const spies = mockStores()
		useVaultSharingStore().setMembers('Ops', [
			{ type: 'group', id: 'ops', label: 'ops' },
		])
		const result = await shareVaultTeamFolders(['Ops', 'Finance'], '')

		expect(result).toEqual({
			shared: 2,
			failed: [],
			kept: [],
			placed: [
				{ vault: 'Ops', kind: 'new', name: 'Ops' },
				{ vault: 'Finance', kind: 'new', name: 'Finance' },
			],
		})
		expect(spies.shareFolder.mock.calls).toEqual([['f-ops'], ['f-fin']])
		expect(spies.addMember.mock.calls).toEqual([['tf-f-ops', 'group', 'ops']])
		// A vault with nobody picked is a team folder with only its owner.
		expect(spies.runFanOut.mock.calls).toEqual([['tf-f-ops']])
	})

	it('looks for the vault folders beneath the one-folder root', async () => {
		const spies = mockStores()
		await shareVaultTeamFolders(['Ops'], 'root')
		expect(spies.shareFolder.mock.calls).toEqual([['f-rops']])
	})

	it('lists a vault whose sharing fails and goes on with the others', async () => {
		const spies = mockStores(new Set(['f-ops']))
		const result = await shareVaultTeamFolders(['Ops', 'Missing', 'Finance'], '')
		expect(result).toEqual({
			shared: 1,
			failed: ['Ops', 'Missing'],
			kept: [],
			placed: [{ vault: 'Finance', kind: 'new', name: 'Finance' }],
		})
		expect(spies.shareFolder).toHaveBeenCalledWith('f-fin')
	})

	it('keeps a vault the importer chose not to share', async () => {
		const spies = mockStores()
		useVaultSharingStore().setDestination('Ops', { kind: 'none', name: 'Ops' })
		const result = await shareVaultTeamFolders(['Ops', 'Finance'], '')
		expect(result).toEqual({
			shared: 1,
			failed: [],
			kept: ['Ops'],
			placed: [
				{ vault: 'Ops', kind: 'none', name: 'Ops' },
				{ vault: 'Finance', kind: 'new', name: 'Finance' },
			],
		})
		expect(spies.shareFolder.mock.calls).toEqual([['f-fin']])
	})

	it('renames a vault folder to the name chosen for its new team folder before sharing', async () => {
		const spies = mockStores()
		const rename = vi
			.spyOn(useFolderStore(), 'updateFolder')
			.mockResolvedValue({})
		useVaultSharingStore().setDestination('Ops', {
			kind: 'new',
			name: 'Operations',
		})
		const result = await shareVaultTeamFolders(['Ops'], '')
		expect(rename.mock.calls).toEqual([['f-ops', { name: 'Operations' }]])
		expect(result.placed).toEqual([
			{ vault: 'Ops', kind: 'new', name: 'Operations' },
		])
		expect(spies.shareFolder.mock.calls).toEqual([['f-ops']])
		expect(result.shared).toBe(1)
	})

	it('merges two vaults sent to new team folders with the same name into the first one', async () => {
		const spies = mockStores()
		const rename = vi
			.spyOn(useFolderStore(), 'updateFolder')
			.mockResolvedValue({})
		useTeamFolderStore().owned = [{ id: 'tf-f-ops', folderId: 'f-ops' }]
		const secrets = useSecretStore()
		vi.spyOn(secrets, 'fetchAllSecrets').mockResolvedValue([
			{ id: 's1', folderId: 'f-fin' },
			{ id: 's2', folderId: 'f-fin' },
		])
		const update = vi.spyOn(secrets, 'updateSecret').mockResolvedValue({})
		const sharing = useVaultSharingStore()
		sharing.setDestination('Ops', { kind: 'new', name: 'Shared' })
		sharing.setDestination('Finance', { kind: 'new', name: ' shared ' })

		const result = await shareVaultTeamFolders(['Ops', 'Finance'], '')

		expect(result).toEqual({
			shared: 1,
			failed: [],
			kept: [],
			placed: [
				{ vault: 'Ops', kind: 'new', name: 'Shared' },
				{ vault: 'Finance', kind: 'existing', name: 'shared' },
			],
		})
		expect(spies.shareFolder.mock.calls).toEqual([['f-ops']])
		expect(rename.mock.calls).toEqual([
			['f-ops', { name: 'Shared' }],
			['f-sub', { parentId: 'f-ops', move: true }],
		])
		expect(update.mock.calls).toEqual([
			['s1', { folderId: 'f-ops' }],
			['s2', { folderId: 'f-ops' }],
		])
		expect(spies.runFanOut).toHaveBeenCalledWith('tf-f-ops')
	})

	it('lists the second of two same-named new vaults when its items cannot move', async () => {
		const spies = mockStores()
		vi.spyOn(useFolderStore(), 'updateFolder').mockResolvedValue({})
		useTeamFolderStore().owned = [{ id: 'tf-f-ops', folderId: 'f-ops' }]
		const secrets = useSecretStore()
		vi.spyOn(secrets, 'fetchAllSecrets').mockResolvedValue([
			{ id: 's1', folderId: 'f-fin' },
		])
		vi.spyOn(secrets, 'updateSecret').mockRejectedValue(new Error('refused'))
		const sharing = useVaultSharingStore()
		sharing.setDestination('Ops', { kind: 'new', name: 'Shared' })
		sharing.setDestination('Finance', { kind: 'new', name: 'Shared' })

		const result = await shareVaultTeamFolders(['Ops', 'Finance'], '')

		expect(result.failed).toEqual(['Finance'])
		expect(result.shared).toBe(1)
		expect(spies.shareFolder.mock.calls).toEqual([['f-ops']])
	})

	it('lists a vault whose rename fails and does not share it', async () => {
		const spies = mockStores()
		vi.spyOn(useFolderStore(), 'updateFolder').mockRejectedValue(
			new Error('refused'),
		)
		useVaultSharingStore().setDestination('Ops', {
			kind: 'new',
			name: 'Operations',
		})
		const result = await shareVaultTeamFolders(['Ops'], '')
		expect(result.failed).toEqual(['Ops'])
		expect(spies.shareFolder).not.toHaveBeenCalled()
	})

	it('contributes the items of a vault matched to a team folder the importer is a member of, and shares no new folder', async () => {
		const spies = mockStores()
		useTeamFolderStore().memberOf = [{ id: 'tf-alg', folderId: 'f-alg' }]
		const secrets = useSecretStore()
		vi.spyOn(secrets, 'fetchAllSecrets').mockResolvedValue([
			{ id: 's1', folderId: 'f-ops' },
			{ id: 's2', folderId: 'f-ops' },
			{ id: 's3', folderId: 'f-elsewhere' },
		])
		vi.spyOn(secrets, 'decryptSecret').mockImplementation(async (item) => ({
			...item,
			name: 'open ' + item.id,
		}))
		const contribute = vi
			.spyOn(secrets, 'contributeSecret')
			.mockResolvedValue({})
		const update = vi.spyOn(secrets, 'updateSecret').mockResolvedValue({})
		const remove = vi.spyOn(secrets, 'deleteSecret').mockResolvedValue(undefined)
		useVaultSharingStore().setDestination('Ops', {
			kind: 'existing',
			teamFolderId: 'tf-alg',
			name: 'Algemeen',
		})

		const result = await shareVaultTeamFolders(['Ops'], '')

		expect(result).toEqual({
			shared: 1,
			failed: [],
			kept: [],
			placed: [{ vault: 'Ops', kind: 'existing', name: 'Algemeen' }],
		})
		expect(contribute.mock.calls).toEqual([
			['tf-alg', { id: 's1', folderId: 'f-alg', name: 'open s1' }],
			['tf-alg', { id: 's2', folderId: 'f-alg', name: 'open s2' }],
		])
		expect(remove.mock.calls).toEqual([['s1'], ['s2']])
		expect(update).not.toHaveBeenCalled()
		expect(spies.shareFolder).not.toHaveBeenCalled()
	})

	it('moves the items of a vault matched to a team folder the importer owns and fans them out to its members', async () => {
		const spies = mockStores()
		useTeamFolderStore().owned = [{ id: 'tf-alg', folderId: 'f-alg' }]
		const secrets = useSecretStore()
		vi.spyOn(secrets, 'fetchAllSecrets').mockResolvedValue([
			{ id: 's1', folderId: 'f-ops' },
			{ id: 's2', folderId: 'f-ops' },
			{ id: 's3', folderId: 'f-elsewhere' },
		])
		const update = vi.spyOn(secrets, 'updateSecret').mockResolvedValue({})
		const contribute = vi
			.spyOn(secrets, 'contributeSecret')
			.mockResolvedValue({})
		const remove = vi.spyOn(secrets, 'deleteSecret').mockResolvedValue(undefined)
		useVaultSharingStore().setDestination('Ops', {
			kind: 'existing',
			teamFolderId: 'tf-alg',
			name: 'Algemeen',
		})

		const result = await shareVaultTeamFolders(['Ops'], '')

		expect(result).toEqual({
			shared: 1,
			failed: [],
			kept: [],
			placed: [{ vault: 'Ops', kind: 'existing', name: 'Algemeen' }],
		})
		expect(update.mock.calls).toEqual([
			['s1', { folderId: 'f-alg' }],
			['s2', { folderId: 'f-alg' }],
		])
		expect(spies.runFanOut).toHaveBeenCalledWith('tf-alg')
		expect(contribute).not.toHaveBeenCalled()
		expect(remove).not.toHaveBeenCalled()
		expect(spies.shareFolder).not.toHaveBeenCalled()
	})

	it('moves the sub-folders of a vault matched to an owned team folder beneath it', async () => {
		const spies = mockStores()
		useTeamFolderStore().owned = [{ id: 7, folderId: 'f-alg' }]
		const folderStore = useFolderStore()
		const reparent = vi.spyOn(folderStore, 'updateFolder').mockResolvedValue({})
		const secrets = useSecretStore()
		vi.spyOn(secrets, 'fetchAllSecrets').mockResolvedValue([
			{ id: 's1', folderId: 'f-fin' },
		])
		const update = vi.spyOn(secrets, 'updateSecret').mockResolvedValue({})
		const contribute = vi
			.spyOn(secrets, 'contributeSecret')
			.mockResolvedValue({})
		useVaultSharingStore().setDestination('Finance', {
			kind: 'existing',
			teamFolderId: '7',
			name: 'Algemeen',
		})

		const result = await shareVaultTeamFolders(['Finance'], '')

		expect(result.failed).toEqual([])
		expect(reparent.mock.calls).toEqual([
			['f-sub', { parentId: 'f-alg', move: true }],
		])
		expect(update.mock.calls).toEqual([['s1', { folderId: 'f-alg' }]])
		expect(spies.runFanOut).toHaveBeenCalledWith('7')
		expect(contribute).not.toHaveBeenCalled()
	})

	it('refuses a vault with sub-folders for a team folder the importer is only a member of, before anything moves', async () => {
		mockStores()
		useTeamFolderStore().memberOf = [{ id: 'tf-alg', folderId: 'f-alg' }]
		const secrets = useSecretStore()
		const fetch = vi
			.spyOn(secrets, 'fetchAllSecrets')
			.mockResolvedValue([{ id: 's1', folderId: 'f-fin' }])
		const contribute = vi
			.spyOn(secrets, 'contributeSecret')
			.mockResolvedValue({})
		const remove = vi.spyOn(secrets, 'deleteSecret').mockResolvedValue(undefined)
		useVaultSharingStore().setDestination('Finance', {
			kind: 'existing',
			teamFolderId: 'tf-alg',
			name: 'Algemeen',
		})

		const result = await shareVaultTeamFolders(['Finance'], '')

		expect(result.failed).toEqual(['Finance'])
		expect(result.placed).toEqual([])
		expect(fetch).not.toHaveBeenCalled()
		expect(contribute).not.toHaveBeenCalled()
		expect(remove).not.toHaveBeenCalled()
	})

	it('lists a vault matched to an owned team folder that has no folder id, and moves nothing', async () => {
		mockStores()
		useTeamFolderStore().owned = [{ id: 'tf-alg' }]
		const secrets = useSecretStore()
		vi.spyOn(secrets, 'fetchAllSecrets').mockResolvedValue([
			{ id: 's1', folderId: 'f-ops' },
		])
		const update = vi.spyOn(secrets, 'updateSecret').mockResolvedValue({})
		useVaultSharingStore().setDestination('Ops', {
			kind: 'existing',
			teamFolderId: 'tf-alg',
			name: 'Algemeen',
		})

		const result = await shareVaultTeamFolders(['Ops'], '')

		expect(result.failed).toEqual(['Ops'])
		expect(result.placed).toEqual([])
		expect(update).not.toHaveBeenCalled()
	})

	it('lists a vault whose move into an owned team folder fails', async () => {
		mockStores()
		useTeamFolderStore().owned = [{ id: 'tf-alg', folderId: 'f-alg' }]
		const secrets = useSecretStore()
		vi.spyOn(secrets, 'fetchAllSecrets').mockResolvedValue([
			{ id: 's1', folderId: 'f-ops' },
		])
		vi.spyOn(secrets, 'updateSecret').mockRejectedValue(new Error('refused'))
		useVaultSharingStore().setDestination('Ops', {
			kind: 'existing',
			teamFolderId: 'tf-alg',
			name: 'Algemeen',
		})

		const result = await shareVaultTeamFolders(['Ops'], '')

		expect(result.failed).toEqual(['Ops'])
	})

	it('keeps an item whose move into the existing team folder fails and lists the vault', async () => {
		mockStores()
		const secrets = useSecretStore()
		vi.spyOn(secrets, 'fetchAllSecrets').mockResolvedValue([
			{ id: 's1', folderId: 'f-ops' },
		])
		vi.spyOn(secrets, 'decryptSecret').mockImplementation(async (item) => ({
			...item,
		}))
		vi.spyOn(secrets, 'contributeSecret').mockRejectedValue(new Error('refused'))
		const remove = vi.spyOn(secrets, 'deleteSecret').mockResolvedValue(undefined)
		useVaultSharingStore().setDestination('Ops', {
			kind: 'existing',
			teamFolderId: 'tf-alg',
			name: 'Algemeen',
		})

		const result = await shareVaultTeamFolders(['Ops'], '')

		expect(result.failed).toEqual(['Ops'])
		expect(remove).not.toHaveBeenCalled()
	})

	it('goes on only once two vaults landing in one place are confirmed as a merge', () => {
		const sharing = useVaultSharingStore()
		sharing.setDestination('Ops', {
			kind: 'existing',
			teamFolderId: 'tf-alg',
			name: 'Algemeen',
		})
		sharing.setDestination('Finance', { kind: 'new', name: 'Finance' })
		expect(sharing.mayGoOn).toBe(true)

		sharing.setDestination('Finance', {
			kind: 'existing',
			teamFolderId: 'tf-alg',
			name: 'Algemeen',
		})
		expect(sharing.mayGoOn).toBe(false)

		sharing.mergeConfirmed = true
		expect(sharing.mayGoOn).toBe(true)

		sharing.setDestination('Finance', {
			kind: 'existing',
			teamFolderId: 'tf-alg',
			name: 'Algemeen',
		})
		expect(sharing.mayGoOn).toBe(false)

		sharing.enabled = false
		expect(sharing.mayGoOn).toBe(true)
	})

	it('shares nothing for an export without vaults', async () => {
		const spies = mockStores()
		expect(await shareVaultTeamFolders([], '')).toEqual({
			shared: 0,
			failed: [],
			kept: [],
			placed: [],
		})
		expect(spies.shareFolder).not.toHaveBeenCalled()
	})

	it('lists every vault when the folders cannot be read', async () => {
		vi.spyOn(useFolderStore(), 'fetchFolders').mockRejectedValue(
			new Error('down'),
		)
		const result = await shareVaultTeamFolders(['Ops'], '')
		expect(result).toEqual({ shared: 0, failed: ['Ops'], kept: [], placed: [] })
	})

	describe('the import commit', () => {
		/**
		 * Parse a two-vault export and commit it with the given option.
		 *
		 * @param {boolean} option Whether vaults become team folders.
		 * @return {Promise<object>} The import store.
		 */
		async function importTwoVaults(option) {
			const { privateKey, publicKeyPem } = await sharedKeyPair()
			const session = useSessionStore()
			session.certificate = publicKeyPem
			session.cryptoKey = privateKey
			vi.spyOn(useSecretStore(), 'fetchSecrets').mockResolvedValue()
			vi.spyOn(useFolderStore(), 'createFolder').mockResolvedValue({
				id: 'x',
			})
			vi.spyOn(axios, 'post').mockImplementation(async (url, payload) => ({
				data: {
					results: payload.items.map((_, index) => ({
						index,
						status: 'created',
						secretId: 's' + index,
					})),
				},
			}))
			const store = useImportStore()
			await store.parseFile(
				JSON.stringify({
					vaults: [
						{ id: 'v1', name: 'Ops' },
						{ id: 'v2', name: 'Finance' },
					],
					passwords: [
						{ vaultId: 'v1', fields: { name: 'A', password: 'p' } },
						{ vaultId: 'v2', fields: { name: 'B', password: 'q' } },
					],
				}),
				'passwork-json',
			)
			expect(store.teamFolderVaults).toEqual(['Ops', 'Finance'])
			const sharing = useVaultSharingStore()
			expect(sharing.enabled).toBe(true)
			sharing.enabled = option
			sharing.setMembers('Ops', [{ type: 'group', id: 'ops', label: 'ops' }])
			await store.commit()
			return store
		}

		it('shares both vaults after the items and reports it', async () => {
			const spies = mockStores()
			const store = await importTwoVaults(true)
			expect(store.summary.imported).toBe(2)
			expect(store.summary.teamFolders).toBe(2)
			expect(store.summary.teamFolderFailures).toEqual([])
			expect(spies.addMember).toHaveBeenCalledWith('tf-f-ops', 'group', 'ops')
		})

		it('keeps the items and names the vault when its share fails', async () => {
			mockStores(new Set(['f-fin']))
			const store = await importTwoVaults(true)
			expect(store.summary.imported).toBe(2)
			expect(store.summary.teamFolderFailures).toEqual(['Finance'])
		})

		it('shares nothing with the option off', async () => {
			const spies = mockStores()
			const store = await importTwoVaults(false)
			expect(spies.shareFolder).not.toHaveBeenCalled()
			expect(store.summary.teamFolders).toBe(0)
			expect(store.summary.teamFolderFailures).toEqual([])
		})
	})
})
