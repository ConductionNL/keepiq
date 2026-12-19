/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Pins what the Passwork sync admin section sends: the owner list on add and
 * remove, the stop only after the confirmation, and the stopped state.
 *
 * @spec openspec/changes/passwork-sync/tasks.md#4.2
 */

import axios from '@nextcloud/axios'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import PassworkSyncSection from '../../src/components/settings/PassworkSyncSection.vue'

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

const RUNNING = {
	owners: ['alice'],
	stopped: false,
	stoppedAt: null,
	stoppedBy: null,
}

async function mountSection(state = RUNNING) {
	vi.spyOn(axios, 'get').mockResolvedValue({ data: state })
	const wrapper = mount(PassworkSyncSection, {
		global: {
			mixins: [{ methods: { t: (_app, key) => key } }],
			stubs: {
				CnSettingsSection: {
					template: '<section v-bind="$attrs"><slot /></section>',
				},
				NcButton: { template: '<button v-bind="$attrs"><slot /></button>' },
				NcNoteCard: { template: '<div v-bind="$attrs"><slot /></div>' },
				NcSelect: {
					props: ['modelValue', 'options'],
					template: '<div v-bind="$attrs" />',
				},
				PassworkStopConfirmDialog: {
					props: ['open', 'busy'],
					emits: ['confirm', 'close'],
					template:
						'<div v-if="open" data-testid="passwork-stop-dialog" />',
				},
			},
		},
	})
	await flush()
	return wrapper
}

describe('PassworkSyncSection', () => {
	beforeEach(() => {
		vi.restoreAllMocks()
		setActivePinia(createPinia())
	})

	it('loads the admin state and lists the owners', async () => {
		const wrapper = await mountSection()
		expect(axios.get).toHaveBeenCalledWith(
			expect.stringContaining('/apps/keepiq/api/admin/passwork-sync'),
		)
		expect(
			wrapper.find('[data-testid="passwork-sync-owner-alice"]').exists(),
		).toBe(true)
		expect(wrapper.find('[data-testid="passwork-sync-stop"]').exists()).toBe(
			true,
		)
	})

	it('adds the picked user to the owner list', async () => {
		const wrapper = await mountSection()
		const put = vi.spyOn(axios, 'put').mockResolvedValue({
			data: { ...RUNNING, owners: ['alice', 'bob'] },
		})
		wrapper.vm.candidate = { userId: 'bob', displayName: 'Bob' }
		await wrapper.vm.addOwner()
		expect(put).toHaveBeenCalledWith(
			expect.stringContaining('/apps/keepiq/api/admin/passwork-sync'),
			{ owners: ['alice', 'bob'] },
		)
		expect(wrapper.vm.admin.owners).toEqual(['alice', 'bob'])
		expect(wrapper.vm.candidate).toBeNull()
	})

	it('does not send an owner who is already on the list', async () => {
		const wrapper = await mountSection()
		const put = vi.spyOn(axios, 'put')
		wrapper.vm.candidate = { userId: 'alice', displayName: 'Alice' }
		await wrapper.vm.addOwner()
		expect(put).not.toHaveBeenCalled()
	})

	it('removes one owner', async () => {
		const wrapper = await mountSection({ ...RUNNING, owners: ['alice', 'bob'] })
		const put = vi.spyOn(axios, 'put').mockResolvedValue({
			data: { ...RUNNING, owners: ['bob'] },
		})
		await wrapper.vm.removeOwner('alice')
		expect(put).toHaveBeenCalledWith(expect.any(String), { owners: ['bob'] })
	})

	it('stops only after the confirmation', async () => {
		const wrapper = await mountSection()
		const post = vi.spyOn(axios, 'post').mockResolvedValue({
			data: {
				...RUNNING,
				stopped: true,
				stoppedAt: '2027-02-03 09:40',
				stoppedBy: 'admin',
			},
		})
		await wrapper.find('[data-testid="passwork-sync-stop"]').trigger('click')
		expect(post).not.toHaveBeenCalled()
		expect(wrapper.find('[data-testid="passwork-stop-dialog"]').exists()).toBe(
			true,
		)
		await wrapper.vm.stop()
		await flush()
		expect(post).toHaveBeenCalledWith(
			expect.stringContaining('/apps/keepiq/api/admin/passwork-sync/stop'),
		)
		expect(wrapper.find('[data-testid="passwork-sync-stopped"]').exists()).toBe(
			true,
		)
		expect(wrapper.find('[data-testid="passwork-sync-stop"]').exists()).toBe(
			false,
		)
	})

	it('shows the server message when a save is refused', async () => {
		const wrapper = await mountSection()
		vi.spyOn(axios, 'put').mockRejectedValue({
			response: { data: { message: 'Unknown user' } },
		})
		wrapper.vm.candidate = { userId: 'ghost', displayName: 'Ghost' }
		await wrapper.vm.addOwner()
		expect(wrapper.vm.error).toBe('Unknown user')
	})
})
