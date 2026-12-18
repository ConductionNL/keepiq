// @vitest-environment jsdom
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The admin section for the deposit folder per client: the list, setting a
 * folder, clearing one, and a refusal shown to the administrator.
 *
 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import DepositFoldersSection from '../../../src/components/settings/DepositFoldersSection.vue'

const stubs = { CnSettingsSection: { template: '<section><slot /></section>' } }

/**
 * Mount the section with a first answer.
 *
 * @param {object} folders The folders by client id.
 * @return {Promise<object>}
 */
async function mountSection(folders = { 'client-b': '12', 'client-a': '7' }) {
	vi.spyOn(axios, 'get').mockResolvedValue({ data: { folders } })
	const wrapper = mount(DepositFoldersSection, { global: { stubs } })
	await flushPromises()
	return wrapper
}

describe('DepositFoldersSection', () => {
	beforeEach(() => {
		vi.restoreAllMocks()
		vi.clearAllMocks()
	})

	it('lists the clients with a folder in id order', async () => {
		const wrapper = await mountSection()
		expect(axios.get).toHaveBeenCalledWith(
			'/apps/keepiq/api/admin/handover-deposit-folders',
		)
		const rows = wrapper.findAll('[data-testid^="deposit-folders-row-"]')
		expect(rows.map((row) => row.attributes('data-testid'))).toEqual([
			'deposit-folders-row-client-a',
			'deposit-folders-row-client-b',
		])
		expect(rows[0].text()).toContain('7')
	})

	it('shows no list when no client has a folder', async () => {
		const wrapper = await mountSection({})
		expect(wrapper.find('[data-testid="deposit-folders-list"]').exists()).toBe(
			false,
		)
	})

	it('sets a folder and empties the form', async () => {
		const wrapper = await mountSection()
		const put = vi
			.spyOn(axios, 'put')
			.mockResolvedValue({ data: { folders: { 'client-c': '9' } } })
		await wrapper
			.get('[data-testid="deposit-folders-client"]')
			.setValue(' client-c ')
		await wrapper.get('[data-testid="deposit-folders-folder"]').setValue('9')
		await wrapper.get('[data-testid="deposit-folders-save"]').trigger('click')
		await flushPromises()
		expect(put).toHaveBeenCalledWith(
			'/apps/keepiq/api/admin/handover-deposit-folders/client-c',
			{ folderId: '9' },
		)
		expect(
			wrapper.find('[data-testid="deposit-folders-row-client-c"]').exists(),
		).toBe(true)
		expect(
			wrapper.get('[data-testid="deposit-folders-client"]').element.value,
		).toBe('')
	})

	it('clears a folder with an empty folder id', async () => {
		const wrapper = await mountSection()
		const put = vi
			.spyOn(axios, 'put')
			.mockResolvedValue({ data: { folders: {} } })
		await wrapper
			.get('[data-testid="deposit-folders-clear-client-a"]')
			.trigger('click')
		await flushPromises()
		expect(put).toHaveBeenCalledWith(
			'/apps/keepiq/api/admin/handover-deposit-folders/client-a',
			{ folderId: '' },
		)
		expect(wrapper.find('[data-testid="deposit-folders-list"]').exists()).toBe(
			false,
		)
	})

	it('shows the refusal and keeps the typed values', async () => {
		const wrapper = await mountSection()
		vi.spyOn(axios, 'put').mockRejectedValue({
			response: {
				status: 422,
				data: { message: 'Invalid client or folder', check: 'input' },
			},
		})
		await wrapper.get('[data-testid="deposit-folders-client"]').setValue('x')
		await wrapper.get('[data-testid="deposit-folders-save"]').trigger('click')
		await flushPromises()
		expect(
			wrapper.get('[data-testid="deposit-folders-error"]').text(),
		).toContain('Invalid client or folder')
		expect(
			wrapper.get('[data-testid="deposit-folders-client"]').element.value,
		).toBe('x')
	})
})
