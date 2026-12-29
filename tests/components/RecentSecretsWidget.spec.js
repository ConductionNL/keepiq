/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for `src/components/dashboard/RecentSecretsWidget.vue`:
 * the dashboard lists the secrets read last, one row each, and a row opens
 * that secret in the secret list.
 *
 * @spec openspec/specs/vault-recently-used/spec.md#requirement-recently-used-on-the-dashboard
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import RecentSecretsWidget from '../../src/components/dashboard/RecentSecretsWidget.vue'

const SECRETS = [
	{ id: 'a1', name: 'Mail login', type: 'login' },
	{ id: 'b2', name: 'Wifi key', type: 'note' },
	{ id: 'c3', name: 'Bank card', type: 'card' },
]

/**
 * @param {object} [router] A router double, or undefined for none.
 * @return {object} The mounted widget.
 */
async function mountWidget(router) {
	const wrapper = mount(RecentSecretsWidget, {
		global: { mocks: { $router: router } },
	})
	await flushPromises()
	return wrapper
}

describe('RecentSecretsWidget', () => {
	beforeEach(() => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: { secrets: SECRETS } })
	})

	afterEach(() => {
		vi.restoreAllMocks()
	})

	it('asks for the five newest secrets and lists one row per secret', async () => {
		const wrapper = await mountWidget({ push: vi.fn() })

		expect(axios.get).toHaveBeenCalledTimes(1)
		expect(axios.get.mock.calls[0][1].params).toEqual({
			limit: 5,
			sort: 'last_accessed_at:desc',
		})
		const names = wrapper
			.findAll('.recent-secrets-widget__name')
			.map((node) => node.text())
		expect(names).toEqual(['Mail login', 'Wifi key', 'Bank card'])
	})

	it('shows at most five rows even when the server returns more', async () => {
		const many = Array.from({ length: 8 }, (_, i) => ({
			id: `s${i}`,
			name: `Secret ${i}`,
			type: 'login',
		}))
		axios.get.mockResolvedValue({ data: { secrets: many } })

		const wrapper = await mountWidget({ push: vi.fn() })

		expect(wrapper.findAll('.recent-secrets-widget__item')).toHaveLength(5)
		expect(wrapper.text()).toContain('Secret 4')
		expect(wrapper.text()).not.toContain('Secret 5')
	})

	it('opens the clicked secret in the secret list', async () => {
		const push = vi.fn()
		const wrapper = await mountWidget({ push })

		await wrapper.findAll('.recent-secrets-widget__button')[1].trigger('click')

		expect(push).toHaveBeenCalledTimes(1)
		expect(push).toHaveBeenCalledWith({
			name: 'secret-detail',
			params: { id: 'b2' },
		})
	})

	it('shows the empty state when no secret was read yet', async () => {
		axios.get.mockResolvedValue({ data: { secrets: [] } })

		const wrapper = await mountWidget({ push: vi.fn() })

		expect(wrapper.find('.recent-secrets-widget__row--empty').exists()).toBe(
			true,
		)
		expect(wrapper.findAll('.recent-secrets-widget__item')).toHaveLength(0)
	})

	it('shows the empty state instead of failing when the request is refused', async () => {
		vi.spyOn(console, 'warn').mockImplementation(() => {})
		axios.get.mockRejectedValue(new Error('offline'))

		const wrapper = await mountWidget({ push: vi.fn() })

		expect(wrapper.find('.recent-secrets-widget__row--empty').exists()).toBe(
			true,
		)
	})
})

/**
 * @param {number} count How many secrets.
 * @return {Array<object>} That many secrets.
 */
function secrets(count) {
	return Array.from({ length: count }, (_, i) => ({
		id: `s${i}`,
		name: `Secret ${i}`,
		type: 'login',
	}))
}

describe('RecentSecretsWidget load states', () => {
	afterEach(() => {
		vi.restoreAllMocks()
	})

	it('shows the loading row until the secrets arrive', () => {
		vi.spyOn(axios, 'get').mockReturnValue(new Promise(() => {}))
		const wrapper = mount(RecentSecretsWidget)

		expect(wrapper.text()).toContain('Loading…')
		expect(wrapper.find('ul').exists()).toBe(false)
	})

	it('lists the secrets by name, one button each, from a results answer', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: { results: secrets(2) } })
		const wrapper = await mountWidget({ push: vi.fn() })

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
		const wrapper = await mountWidget({ push: vi.fn() })

		expect(wrapper.findAll('li')).toHaveLength(5)
	})

	it('logs a warning and stops loading when the load fails', async () => {
		vi.spyOn(axios, 'get').mockRejectedValue(new Error('offline'))
		const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
		const wrapper = await mountWidget({ push: vi.fn() })

		expect(wrapper.text()).toContain('No secrets accessed yet')
		expect(wrapper.text()).not.toContain('Loading…')
		expect(warn).toHaveBeenCalled()
	})
})
