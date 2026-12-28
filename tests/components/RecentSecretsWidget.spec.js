/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The dashboard's recently accessed secrets: the load state, the empty state,
 * at most five rows, the failed load, and how a row opens its secret.
 *
 * @spec openspec/changes/implement-dashboard-settings/tasks.md#task-3.5
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import RecentSecretsWidget from '../../src/components/dashboard/RecentSecretsWidget.vue'

function secrets (count) {
  return Array.from({ length: count }, (_, i) => ({
		id: `s${i}`,
		name: `Secret ${i}`,
		type: 'login',
	}))
}

async function mountIt(options = {}) {
	const wrapper = mount(RecentSecretsWidget, options)
	await flushPromises()
	return wrapper
}

describe('RecentSecretsWidget', () => {
	afterEach(() => {
		vi.restoreAllMocks()
	})

	it('shows the loading row until the secrets arrive', async () => {
		vi.spyOn(axios, 'get').mockReturnValue(new Promise(() => {}))
		const wrapper = mount(RecentSecretsWidget)

		expect(wrapper.text()).toContain('Loading…')
		expect(wrapper.find('ul').exists()).toBe(false)
	})

	it('asks for the five most recently accessed secrets', async () => {
		const get = vi
			.spyOn(axios, 'get')
			.mockResolvedValue({ data: { secrets: secrets(2) } })
		await mountIt()

		expect(get).toHaveBeenCalledTimes(1)
		expect(get.mock.calls[0][0]).toContain('/apps/keepiq/api/v1/secrets')
		expect(get.mock.calls[0][1]).toEqual({
			params: { limit: 5, sort: 'last_accessed_at:desc' },
		})
	})

	it('lists the secrets by name, one button each, whichever key the answer uses', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: { results: secrets(2) } })
		const wrapper = await mountIt()

		const names = wrapper.findAll('.recent-secrets-widget__name')
		expect(names.map((name) => name.text())).toEqual(['Secret 0', 'Secret 1'])
		expect(wrapper.findAll('button[type="button"]')).toHaveLength(2)
		expect(
			wrapper.find('.recent-secrets-widget__icon').attributes('data-type'),
		).toBe('login')
		expect(wrapper.text()).not.toContain('Loading…')
	})

	it('reads a bare list answer and shows at most five rows', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: secrets(8) })
		const wrapper = await mountIt()

		expect(wrapper.findAll('li')).toHaveLength(5)
	})

	it('says nothing was accessed when the list is empty', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: { secrets: [] } })
		const wrapper = await mountIt()

		expect(wrapper.text()).toContain('No secrets accessed yet')
		expect(wrapper.find('ul').exists()).toBe(false)
	})

	it('shows the empty state, and logs a warning, when the load fails', async () => {
		vi.spyOn(axios, 'get').mockRejectedValue(new Error('offline'))
		const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
		const wrapper = await mountIt()

		expect(wrapper.text()).toContain('No secrets accessed yet')
		expect(wrapper.text()).not.toContain('Loading…')
		expect(warn).toHaveBeenCalled()
	})

	it('opens the secret through the router when there is one', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: { secrets: secrets(2) } })
		const push = vi.fn()
		const wrapper = await mountIt({
			global: { mocks: { $router: { push } } },
		})

		await wrapper.findAll('button')[1].trigger('click')

		expect(push).toHaveBeenCalledWith({
			name: 'secret-detail',
			params: { id: 's1' },
		})
	})
})
