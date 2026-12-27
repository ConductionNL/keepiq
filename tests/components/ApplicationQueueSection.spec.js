/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Approving or rejecting an application tells the admin when it fails (#755).
 *
 * The calls used to have no try/catch: a failed POST showed nothing and left
 * an unhandled promise rejection.
 *
 * @spec openspec/changes/implement-dashboard-settings/tasks.md#task-4.3
 * @spec openspec/specs/admin-settings/spec.md#scenario-pending-applications-exist
 * @spec openspec/specs/admin-settings/spec.md#scenario-no-pending-applications
 */

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import ApplicationQueueSection from '../../src/components/settings/ApplicationQueueSection.vue'

vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
}))

const PENDING = [
	{
		id: 7,
		name: 'Billing',
		description: 'Invoices',
		created_at: '2026-10-01T10:00:00Z',
	},
]

/**
 * Mount with one pending application loaded.
 *
 * @return {Promise<object>} The mounted wrapper.
 */
async function mountQueue() {
	vi.spyOn(axios, 'get').mockResolvedValue({ data: PENDING })
	const wrapper = mount(ApplicationQueueSection)
	await flushPromises()
	return wrapper
}

describe('ApplicationQueueSection', () => {
	afterEach(() => {
		vi.restoreAllMocks()
		showError.mockClear()
	})

	it('lists a pending application with approve and reject actions', async () => {
		const wrapper = await mountQueue()

		const rows = wrapper.findAll('.application-queue__row')
		expect(rows).toHaveLength(1)
		expect(rows[0].text()).toContain('Billing')
		expect(rows[0].text()).toContain('Invoices')
		const buttons = rows[0].findAll('.application-queue__actions button')
		expect(buttons.map((button) => button.text())).toEqual(['Approve', 'Reject'])
	})

	it('shows an empty state when no application is pending', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: [] })
		const wrapper = mount(ApplicationQueueSection)
		await flushPromises()

		expect(wrapper.find('.application-queue--empty').text()).toBe(
			'No pending applications',
		)
		expect(wrapper.findAll('.application-queue__row')).toHaveLength(0)
	})

	for (const [verb, index] of [
		['approve', 0],
		['reject', 1],
	]) {
		it(`shows an error and keeps the row when ${verb} fails`, async () => {
			const wrapper = await mountQueue()
			vi.spyOn(axios, 'post').mockRejectedValue(new Error('500'))

			await wrapper
				.findAll('.application-queue__actions button')
				[index].trigger('click')
			await flushPromises()

			expect(showError).toHaveBeenCalledTimes(1)
			expect(wrapper.findAll('.application-queue__row')).toHaveLength(1)
		})

		it(`reloads the queue and shows no error when ${verb} works`, async () => {
			const wrapper = await mountQueue()
			vi.spyOn(axios, 'post').mockResolvedValue({ data: {} })
			axios.get.mockResolvedValue({ data: [] })

			await wrapper
				.findAll('.application-queue__actions button')
				[index].trigger('click')
			await flushPromises()

			expect(axios.post).toHaveBeenCalledWith(
				expect.stringContaining(`/applications/7/${verb}`),
			)
			expect(showError).not.toHaveBeenCalled()
			expect(wrapper.findAll('.application-queue__row')).toHaveLength(0)
		})
	}
})
