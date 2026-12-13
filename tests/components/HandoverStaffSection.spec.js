/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The handover staff groups in the People area: the stored groups are shown,
 * a choice is saved through the People area settings, and a refusal keeps
 * what was stored.
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import HandoverStaffSection from '../../src/components/settings/HandoverStaffSection.vue'

const URL = '/apps/keepiq/api/settings/admin/people'

const stubs = {
	CnSettingsSection: {
		props: ['name', 'description'],
		template: '<section v-bind="$attrs"><h2>{{ name }}</h2><slot /></section>',
	},
	NcSelect: {
		props: ['modelValue', 'options', 'disabled'],
		emits: ['update:modelValue', 'search'],
		template: '<div v-bind="$attrs" :data-selected="modelValue.map((o) => o.id).join(\',\')" :data-options="options.map((o) => o.id).join(\',\')" />',
	},
}

async function mountIt() {
	const wrapper = mount(HandoverStaffSection, { global: { stubs } })
	await flushPromises()
	return wrapper
}

describe('HandoverStaffSection', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.spyOn(axios, 'get').mockImplementation(async (url) => (url.endsWith(URL)
			? { data: { handover_staff_groups: ['handover-staff'] } }
			: { data: { ocs: { data: { groups: ['admin', 'handover-staff', 'beheer'] } } } }))
	})

	afterEach(() => {
		vi.restoreAllMocks()
	})

	it('shows the stored groups and offers the others', async () => {
		const wrapper = await mountIt()
		const select = wrapper.find('[data-testid="handover-staff-groups"]')
		expect(select.attributes('data-selected')).toBe('handover-staff')
		expect(select.attributes('data-options')).not.toContain('handover-staff')
	})

	it('saves the chosen groups through the People area', async () => {
		const put = vi.spyOn(axios, 'put').mockResolvedValue({ data: { handover_staff_groups: ['handover-staff', 'beheer'] } })
		const wrapper = await mountIt()
		wrapper.findComponent(stubs.NcSelect).vm.$emit('update:modelValue', [{ id: 'handover-staff' }, { id: 'beheer' }])
		await flushPromises()

		expect(put).toHaveBeenCalledWith(expect.stringContaining(URL), { handover_staff_groups: ['handover-staff', 'beheer'] })
		expect(wrapper.find('[data-testid="handover-staff-groups"]').attributes('data-selected')).toBe('handover-staff,beheer')
	})

	it('keeps what was stored when the server refuses', async () => {
		vi.spyOn(axios, 'put').mockRejectedValue(new Error('400'))
		const wrapper = await mountIt()
		wrapper.findComponent(stubs.NcSelect).vm.$emit('update:modelValue', [])
		await flushPromises()

		expect(wrapper.find('[data-testid="handover-staff-error"]').text()).toBe('The handover groups could not be saved.')
		expect(wrapper.find('[data-testid="handover-staff-groups"]').attributes('data-selected')).toBe('handover-staff')
	})
})
