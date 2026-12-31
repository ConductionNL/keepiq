/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Sync Passwork dialog: the states a refusal leads to, the unlock, the
 * vault mapping and a run over every mapped vault.
 *
 * @spec openspec/changes/passwork-sync/tasks.md#4.2
 */

import axios from '@nextcloud/axios'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import PassworkSyncDialog from '../../src/dialogs/PassworkSyncDialog.vue'
import { usePassworkSyncStore } from '../../src/store/modules/passworkSync.js'
import { useSecretStore } from '../../src/store/modules/secret.js'
import { useTeamFolderStore } from '../../src/store/modules/teamFolder.js'

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

function stubClient({ unlockError = null } = {}) {
	return {
		unlock: vi.fn(async () => {
			if (unlockError) {
				throw unlockError
			}
			return { masterKey: 'k', privateKey: { pem: 'p' } }
		}),
		listVaults: vi.fn(async () => [
			{ id: 'v1', name: 'Infra' },
			{ id: 'v2', name: 'Finance' },
		]),
	}
}

async function mountDialog({ vaultAnswer, client = stubClient() } = {}) {
	const get = vi.spyOn(axios, 'get')
	if (vaultAnswer instanceof Error || vaultAnswer?.response) {
		get.mockRejectedValue(vaultAnswer)
	} else {
		get.mockResolvedValue({ data: vaultAnswer ?? { results: [] } })
	}
	const wrapper = mount(PassworkSyncDialog, {
		props: {
			open: true,
			secrets: [{ id: 's1', name: 'Passwork master' }],
			clientFactory: () => client,
		},
		global: {
			mixins: [{ methods: { t: (_app, key) => key } }],
			stubs: {
				CnDialog: {
					template: '<div><slot /><slot name="actions" /></div>',
				},
				NcButton: { template: '<button v-bind="$attrs"><slot /></button>' },
				NcNoteCard: { template: '<div v-bind="$attrs"><slot /></div>' },
				NcSelect: {
					props: ['modelValue', 'options'],
					template: '<div v-bind="$attrs" />',
				},
			},
		},
	})
	await flush()
	return wrapper
}

describe('PassworkSyncDialog', () => {
	beforeEach(() => {
		vi.restoreAllMocks()
		setActivePinia(createPinia())
	})

	it('shows the stopped state when the sync was stopped', async () => {
		const wrapper = await mountDialog({
			vaultAnswer: { response: { status: 409, data: { code: 'stopped' } } },
		})
		expect(wrapper.vm.phase).toBe('blocked')
		expect(wrapper.vm.problem).toBe('stopped')
		expect(wrapper.find('[data-testid="passwork-sync-run"]').exists()).toBe(
			false,
		)
	})

	it('tells a non-owner to ask an administrator', async () => {
		const wrapper = await mountDialog({
			vaultAnswer: { response: { status: 403, data: { code: 'forbidden' } } },
		})
		expect(wrapper.vm.problem).toBe('not-owner')
	})

	it('stops on a wrong master password before reading any vault', async () => {
		const client = stubClient({
			unlockError: Object.assign(new Error('x'), {
				code: 'wrong-master-password',
			}),
		})
		const wrapper = await mountDialog({ client })
		vi.spyOn(useSecretStore(), 'fetchSecret').mockResolvedValue({ key: 'bad' })
		wrapper.vm.masterSecret = { id: 's1', name: 'Passwork master' }
		await wrapper.vm.unlock()
		expect(wrapper.vm.problem).toBe('wrong-master-password')
		expect(wrapper.vm.unlocked).toBe(false)
		expect(client.listVaults).not.toHaveBeenCalled()
	})

	it('shows the Integriq link when Passwork is not linked', async () => {
		const client = stubClient({
			unlockError: Object.assign(new Error('x'), { code: 'not-configured' }),
		})
		const wrapper = await mountDialog({ client })
		vi.spyOn(useSecretStore(), 'fetchSecret').mockResolvedValue({ key: 'pw' })
		wrapper.vm.masterSecret = { id: 's1', name: 'Passwork master' }
		await wrapper.vm.unlock()
		await flush()
		expect(wrapper.vm.problem).toBe('not-linked')
		expect(
			wrapper.find('[data-testid="passwork-sync-link-integriq"]').exists(),
		).toBe(true)
	})

	it('unlocks with the secret, prefills the saved maps and syncs each mapped vault', async () => {
		const client = stubClient()
		const wrapper = await mountDialog({
			client,
			vaultAnswer: {
				results: [
					{
						id: 'm1',
						passworkVaultId: 'v1',
						teamFolderId: 't1',
						enabled: true,
					},
				],
			},
		})
		useTeamFolderStore().owned = [{ id: 't1', folderId: 'f1' }]
		vi.spyOn(useSecretStore(), 'fetchSecret').mockResolvedValue({ key: 'pw' })
		wrapper.vm.masterSecret = { id: 's1', name: 'Passwork master' }
		await wrapper.vm.unlock()

		expect(client.unlock).toHaveBeenCalledWith('pw')
		expect(wrapper.vm.targets).toEqual({ v1: 't1' })
		expect(wrapper.vm.targetOf('v1').teamFolderId).toBe('t1')
		expect(wrapper.vm.mappedCount).toBe(1)

		const store = usePassworkSyncStore()
		const put = vi
			.spyOn(axios, 'put')
			.mockImplementation(async (_url, body) => ({
				data: { id: body.enabled ? 'm1' : 'm2', ...body },
			}))
		const run = vi.spyOn(store, 'run').mockResolvedValue({
			created: 3,
			updated: 0,
			unchanged: 1,
			trashed: 0,
			attachments: 2,
			failed: [{ passworkItemId: 'p7', reason: 'item: boom' }],
		})
		await wrapper.vm.runSync()
		await flush()

		expect(put).toHaveBeenCalledTimes(1)
		expect(put.mock.calls[0][1]).toEqual({ teamFolderId: 't1', enabled: true })
		expect(run).toHaveBeenCalledTimes(1)
		expect(run.mock.calls[0][0].id).toBe('m1')
		expect(wrapper.vm.report.created).toBe(3)
		expect(wrapper.vm.report.failed).toEqual([
			{ passworkItemId: 'p7', reason: 'item: boom', vault: 'Infra' },
		])
		expect(wrapper.find('[data-testid="passwork-sync-failed"]').exists()).toBe(
			true,
		)
		expect(wrapper.vm.phase).toBe('setup')
	})

	it('switches a saved vault off under its folder instead of sending no folder', async () => {
		const wrapper = await mountDialog({
			vaultAnswer: {
				results: [
					{
						id: 'm1',
						passworkVaultId: 'v1',
						teamFolderId: 'f1',
						enabled: true,
					},
				],
			},
		})
		vi.spyOn(useSecretStore(), 'fetchSecret').mockResolvedValue({ key: 'pw' })
		wrapper.vm.masterSecret = { id: 's1', name: 'Passwork master' }
		await wrapper.vm.unlock()
		wrapper.vm.setTarget('v1', { teamFolderId: '' })
		wrapper.vm.setTarget('v2', { teamFolderId: 'f2' })
		const put = vi
			.spyOn(axios, 'put')
			.mockImplementation(async (_url, body) => ({
				data: { id: 'm', ...body },
			}))
		vi.spyOn(usePassworkSyncStore(), 'run').mockResolvedValue({
			created: 0,
			updated: 0,
			unchanged: 0,
			trashed: 0,
			attachments: 0,
			failed: [],
		})
		await wrapper.vm.runSync()

		expect(put.mock.calls.map((call) => call[1])).toEqual([
			{ teamFolderId: 'f1', enabled: false },
			{ teamFolderId: 'f2', enabled: true },
		])
	})

	it('keeps the partial report when a run breaks off', async () => {
		const wrapper = await mountDialog()
		vi.spyOn(useSecretStore(), 'fetchSecret').mockResolvedValue({ key: 'pw' })
		wrapper.vm.masterSecret = { id: 's1', name: 'Passwork master' }
		await wrapper.vm.unlock()
		wrapper.vm.setTarget('v1', { teamFolderId: 'f1' })
		wrapper.vm.setTarget('v2', { teamFolderId: 'f2' })
		vi.spyOn(axios, 'put').mockImplementation(async (_url, body) => ({
			data: { id: 'm-' + body.teamFolderId, ...body },
		}))
		const store = usePassworkSyncStore()
		vi.spyOn(store, 'run')
			.mockResolvedValueOnce({
				created: 1,
				updated: 0,
				unchanged: 0,
				trashed: 0,
				attachments: 0,
				failed: [],
			})
			.mockRejectedValueOnce(
				Object.assign(new Error('x'), { code: 'session-expired' }),
			)
		await wrapper.vm.runSync()
		expect(wrapper.vm.problem).toBe('session-expired')
		expect(wrapper.vm.report.created).toBe(1)
	})

	it('offers a secret from beyond the vault list page once the owner searches', async () => {
		const wrapper = await mountDialog()
		let answer
		axios.get.mockReturnValueOnce(
			new Promise((resolve) => {
				answer = resolve
			}),
		)

		const searching = wrapper.vm.searchSecrets('far away')
		expect(wrapper.vm.secretOptions).toEqual([])

		answer({ data: { items: [{ id: 's9', name: 'Far away master' }] } })
		await searching
		expect(axios.get).toHaveBeenLastCalledWith(
			expect.stringContaining('/apps/keepiq/api/v1/secrets'),
			{ params: { search: 'far away', limit: 20 } },
		)
		expect(wrapper.vm.secretOptions).toEqual([
			{ id: 's9', name: 'Far away master' },
		])

		await wrapper.vm.searchSecrets('  ')
		expect(wrapper.vm.secretOptions).toEqual([
			{ id: 's1', name: 'Passwork master' },
		])
	})

	it('keeps the matching secrets of the page and drops a stale search answer', async () => {
		const wrapper = await mountDialog()
		let stale
		axios.get
			.mockReturnValueOnce(
				new Promise((resolve) => {
					stale = resolve
				}),
			)
			.mockRejectedValueOnce(new Error('offline'))

		const first = wrapper.vm.searchSecrets('far')
		await wrapper.vm.searchSecrets('passwork')
		stale({ data: { items: [{ id: 's9', name: 'Far away master' }] } })
		await first

		expect(wrapper.vm.secretOptions).toEqual([
			{ id: 's1', name: 'Passwork master' },
		])
	})

	it('drops the opened session on close', async () => {
		const wrapper = await mountDialog()
		vi.spyOn(useSecretStore(), 'fetchSecret').mockResolvedValue({ key: 'pw' })
		wrapper.vm.masterSecret = { id: 's1', name: 'Passwork master' }
		await wrapper.vm.unlock()
		wrapper.vm.onUpdateOpen(false)
		expect(wrapper.vm.client).toBeNull()
		expect(wrapper.vm.unlocked).toBe(false)
		expect(wrapper.emitted('update:open')).toEqual([[false]])
	})
})
