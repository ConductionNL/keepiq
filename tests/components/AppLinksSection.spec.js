/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Apple Team ID section: it loads the stored value, saves it trimmed and
 * refuses a malformed one without a request.
 *
 * @spec openspec/changes/archive/2026-12-30-clients-mobile-apps/tasks.md#3.6
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import AppLinksSection from '../../src/components/settings/AppLinksSection.vue'

const ROUTE = '/apps/keepiq/api/settings/admin/general'

const stubs = {
	CnSettingsSection: { template: '<section><slot /></section>' },
	NcNoteCard: {
		props: ['type'],
		template: '<div class="note" :data-type="type"><slot /></div>',
	},
	NcTextField: {
		props: ['modelValue', 'label'],
		emits: ['update:modelValue', 'blur'],
		template:
			'<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" @blur="$emit(\'blur\')">',
	},
}

async function mountSection(stored = {}) {
	vi.spyOn(axios, 'get').mockResolvedValue({ data: stored })
	const wrapper = mount(AppLinksSection, { global: { stubs } })
	await flushPromises()
	return wrapper
}

async function type(wrapper, value) {
	const input = wrapper.find('[data-testid="app-links-team-id"]')
	await input.setValue(value)
	await input.trigger('blur')
	await flushPromises()
}

describe('AppLinksSection', () => {
	afterEach(() => vi.restoreAllMocks())

	it('starts empty when no Team ID is stored', async () => {
		const wrapper = await mountSection()

		expect(axios.get).toHaveBeenCalledWith(ROUTE)
		expect(
			wrapper.find('[data-testid="app-links-team-id"]').element.value,
		).toBe('')
	})

	it('shows the stored Team ID', async () => {
		const wrapper = await mountSection({ ios_team_id: 'ABCDE12345' })

		expect(
			wrapper.find('[data-testid="app-links-team-id"]').element.value,
		).toBe('ABCDE12345')
	})

	it('saves the Team ID trimmed', async () => {
		const put = vi.spyOn(axios, 'put').mockResolvedValue({ data: {} })
		const wrapper = await mountSection()

		await type(wrapper, ' ABCDE12345 ')

		expect(put).toHaveBeenLastCalledWith(ROUTE, { ios_team_id: 'ABCDE12345' })
	})

	it('saves an empty value to switch the links off', async () => {
		const put = vi.spyOn(axios, 'put').mockResolvedValue({ data: {} })
		const wrapper = await mountSection({ ios_team_id: 'ABCDE12345' })

		await type(wrapper, '')

		expect(put).toHaveBeenLastCalledWith(ROUTE, { ios_team_id: '' })
	})

	it('refuses a malformed Team ID without a request', async () => {
		const put = vi.spyOn(axios, 'put').mockResolvedValue({ data: {} })
		const wrapper = await mountSection()

		await type(wrapper, 'not-a-team')

		expect(put).not.toHaveBeenCalled()
		expect(wrapper.find('.note[data-type="error"]').exists()).toBe(true)
	})
})
