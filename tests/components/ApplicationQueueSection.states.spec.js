/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The application approval queue lists pending applications with their
 * actions, and shows an empty state when none are pending.
 *
 * @spec openspec/specs/admin-settings/spec.md
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import ApplicationQueueSection from '../../src/components/settings/ApplicationQueueSection.vue'

vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
}))

/**
 * Mount the queue with the given pending list.
 *
 * @param {Array<object>} pending The applications the server returns.
 * @return {Promise<object>} The mounted wrapper.
 */
async function mountWith(pending) {
	vi.spyOn(axios, 'get').mockResolvedValue({ data: pending })
	const wrapper = mount(ApplicationQueueSection)
	await flushPromises()
	return wrapper
}

describe('ApplicationQueueSection states', () => {
	afterEach(() => {
		vi.restoreAllMocks()
	})

	it('lists every pending application with an approve and a reject action', async () => {
		const wrapper = await mountWith([
			{
				id: 1,
				name: 'Billing',
				description: 'Invoices',
				created_at: '2026-10-01T10:00:00Z',
			},
			{
				id: 2,
				name: 'Backups',
				description: 'Nightly',
				created_at: '2026-10-02T10:00:00Z',
			},
		])

		const rows = wrapper.findAll('.application-queue__row')
		expect(rows).toHaveLength(2)
		expect(rows[0].text()).toContain('Billing')
		expect(rows[1].text()).toContain('Backups')
		for (const row of rows) {
			expect(
				row
					.findAll('.application-queue__actions button')
					.map((b) => b.text()),
			).toEqual(['Approve', 'Reject'])
		}
		expect(wrapper.find('.application-queue--empty').exists()).toBe(false)
	})

	it('shows an empty state and no rows when nothing is pending', async () => {
		const wrapper = await mountWith([])

		expect(wrapper.find('.application-queue--empty').text()).toBe(
			'No pending applications',
		)
		expect(wrapper.findAll('.application-queue__row')).toHaveLength(0)
	})
})
