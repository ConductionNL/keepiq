/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The rendered account recovery section: it loads the policy into the form,
 * shows the active key's fingerprint or a hint that none exists yet, warns
 * after officers were removed, and saves what the form holds.
 *
 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
 */

import axios from '@nextcloud/axios'
import { confirmPassword } from '@nextcloud/password-confirmation'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import AccountRecoverySection from '../../src/components/settings/AccountRecoverySection.vue'

vi.mock('@nextcloud/password-confirmation', () => ({
	confirmPassword: vi.fn(async () => {}),
}))

const API = '/apps/keepiq/api/v1/recovery/admin'
const MEMBERS = '/apps/keepiq/api/v1/admin/members'
const ADA = { userId: 'ada', displayName: 'Ada Lovelace', vaultStatus: 'active' }
const BOB = { userId: 'bob', displayName: 'Bob Builder', vaultStatus: 'active' }

const stubs = {
	CnSettingsSection: { template: '<section><slot /></section>' },
	NcButton: {
		props: ['variant', 'disabled'],
		emits: ['click'],
		template:
			'<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
	},
	NcSelect: {
		props: ['value', 'options', 'selectable', 'ariaLabelCombobox'],
		emits: ['input', 'search'],
		template:
			'<div class="select" :data-label="ariaLabelCombobox"><span v-for="o in options" :key="o.userId" class="opt" :data-uid="o.userId" :data-selectable="selectable(o)"><slot name="option" v-bind="o" /></span></div>',
	},
	NcNoteCard: {
		props: ['type'],
		template: '<div class="note" :data-type="type"><slot /></div>',
	},
}

/**
 * @param {object} data The settings the server returns.
 * @return {Promise<object>} The loaded section.
 */
async function mountWith(data, members = []) {
	vi.spyOn(axios, 'get').mockImplementation(async (url, config) => {
		if (url === MEMBERS) {
			const term = config?.params?.search
			const status = config?.params?.status
			return {
				data: {
					results: members.filter(
						(m) =>
							(!status || m.vaultStatus === status)
							&& (m.userId.includes(term)
								|| m.displayName.includes(term)),
					),
				},
			}
		}
		return { data }
	})
	const wrapper = mount(AccountRecoverySection, { global: { stubs } })
	await flushPromises()
	return wrapper
}

describe('AccountRecoverySection', () => {
	beforeEach(() => {
		confirmPassword.mockReset().mockResolvedValue(undefined)
	})

	afterEach(() => {
		vi.restoreAllMocks()
	})

	it('loads the policy, officers and threshold into the form', async () => {
		const wrapper = await mountWith(
			{
				policy: 'optional',
				officers: ['ada', 'bob'],
				threshold: 2,
			},
			[ADA, BOB],
		)

		expect(axios.get).toHaveBeenCalledWith(API)
		expect(
			wrapper.find('[data-testid="account-recovery-policy"]').element.value,
		).toBe('optional')
		expect(wrapper.vm.officers.map((o) => o.displayName)).toEqual([
			'Ada Lovelace',
			'Bob Builder',
		])
		expect(wrapper.find('.select').attributes('data-label')).toBe('Officers')
		const threshold = wrapper.find(
			'[data-testid="account-recovery-threshold"]',
		).element
		expect(threshold.value).toBe('2')
		expect(threshold.getAttribute('max')).toBe('2')
	})

	it('shows the active key fingerprint and a retire button', async () => {
		const wrapper = await mountWith({
			policy: 'required',
			officers: ['ada'],
			threshold: 1,
			activeKey: { id: 'k1', fingerprint: 'AB:CD' },
		})

		expect(
			wrapper.find('[data-testid="account-recovery-fingerprint"]').exists(),
		).toBe(true)
		expect(
			wrapper.find('[data-testid="account-recovery-retire"]').exists(),
		).toBe(true)
		expect(wrapper.text()).not.toContain('No recovery key yet.')
	})

	it('says no key exists yet when recovery is on without one', async () => {
		const wrapper = await mountWith({
			policy: 'optional',
			officers: [],
			threshold: 1,
			activeKey: null,
		})

		expect(
			wrapper.find('[data-testid="account-recovery-fingerprint"]').exists(),
		).toBe(false)
		expect(wrapper.text()).toContain(
			'No recovery key yet. One of the officers creates it in their Keepiq settings.',
		)
	})

	it('shows neither the key nor the hint while recovery is off', async () => {
		const wrapper = await mountWith({ policy: 'off' })

		expect(
			wrapper.find('[data-testid="account-recovery-fingerprint"]').exists(),
		).toBe(false)
		expect(wrapper.text()).not.toContain('No recovery key yet.')
		expect(
			wrapper.find('[data-testid="account-recovery-removed"]').exists(),
		).toBe(false)
	})

	it('keeps the defaults when loading fails', async () => {
		vi.spyOn(axios, 'get').mockRejectedValue(new Error('offline'))
		const wrapper = mount(AccountRecoverySection, { global: { stubs } })
		await flushPromises()

		expect(wrapper.vm.policy).toBe('off')
		expect(wrapper.vm.officers).toEqual([])
		expect(wrapper.vm.threshold).toBe(1)
		expect(wrapper.find('.note').exists()).toBe(false)
	})

	it('saves the edited form and warns about removed ones', async () => {
		const wrapper = await mountWith({
			policy: 'off',
			officers: [],
			threshold: 1,
		})
		const put = vi.spyOn(axios, 'put').mockResolvedValue({
			data: {
				policy: 'required',
				officers: ['ada', 'cy'],
				threshold: 2,
				removed: ['bob'],
			},
		})

		await wrapper
			.find('[data-testid="account-recovery-policy"]')
			.setValue('required')
		wrapper.vm.officers = [
			{ userId: 'ada', displayName: 'Ada', vaultStatus: 'active' },
			{ userId: 'cy', displayName: 'Cy', vaultStatus: 'active' },
		]
		await wrapper
			.find('[data-testid="account-recovery-threshold"]')
			.setValue('2')
		await wrapper.find('[data-testid="account-recovery-save"]').trigger('click')
		await flushPromises()

		expect(confirmPassword).toHaveBeenCalledTimes(1)
		expect(put).toHaveBeenCalledWith(API, {
			policy: 'required',
			officers: ['ada', 'cy'],
			threshold: 2,
		})
		const removed = wrapper.find('[data-testid="account-recovery-removed"]')
		expect(removed.exists()).toBe(true)
		expect(removed.attributes('data-type')).toBe('warning')
		expect(wrapper.vm.officerList).toEqual(['ada', 'cy'])
	})

	it('shows the server message when saving is refused', async () => {
		const wrapper = await mountWith({
			policy: 'optional',
			officers: ['ada'],
			threshold: 1,
		})
		vi.spyOn(axios, 'put').mockRejectedValue({
			response: { data: { message: 'Threshold too high' } },
		})

		await wrapper.find('[data-testid="account-recovery-save"]').trigger('click')
		await flushPromises()

		const note = wrapper.find('.note[data-type="error"]')
		expect(note.text()).toBe('Threshold too high')
		expect(
			wrapper
				.find('[data-testid="account-recovery-save"]')
				.attributes('disabled'),
		).toBeUndefined()
	})

	it('retires the key from its button and then shows the no-key hint', async () => {
		const wrapper = await mountWith({
			policy: 'optional',
			officers: ['ada'],
			threshold: 1,
			activeKey: { id: 'k7', fingerprint: 'EF' },
		})
		const post = vi.spyOn(axios, 'post').mockResolvedValue({ data: {} })

		await wrapper
			.find('[data-testid="account-recovery-retire"]')
			.trigger('click')
		await flushPromises()

		expect(post).toHaveBeenCalledWith(`${API}/keys/k7/retire`)
		expect(
			wrapper.find('[data-testid="account-recovery-fingerprint"]').exists(),
		).toBe(false)
		expect(wrapper.text()).toContain('No recovery key yet.')
	})

	it('keeps the key when retiring fails', async () => {
		const wrapper = await mountWith({
			policy: 'optional',
			officers: ['ada'],
			threshold: 1,
			activeKey: { id: 'k7', fingerprint: 'EF' },
		})
		vi.spyOn(axios, 'post').mockRejectedValue(new Error('Officers must approve'))

		await wrapper
			.find('[data-testid="account-recovery-retire"]')
			.trigger('click')
		await flushPromises()

		expect(wrapper.vm.activeKey).toEqual({ id: 'k7', fingerprint: 'EF' })
		expect(wrapper.find('.note[data-type="error"]').text()).toBe(
			'Officers must approve',
		)
	})

	it('lists the users with a vault before anything is typed, and again when the search is cleared', async () => {
		vi.useFakeTimers()
		try {
			const olga = {
				userId: 'olga',
				displayName: 'Olga',
				vaultStatus: 'active',
			}
			const piet = { userId: 'piet', displayName: 'Piet', vaultStatus: 'none' }
			const wrapper = await mountWith({ policy: 'optional', officers: [] }, [
				olga,
				piet,
			])
			const uids = () =>
				wrapper.findAll('.opt').map((o) => o.attributes('data-uid'))

			expect(uids()).toEqual(['olga'])

			wrapper.vm.search('pi')
			await vi.advanceTimersByTimeAsync(300)
			await flushPromises()
			expect(uids()).toEqual(['piet'])

			wrapper.vm.search(' ')
			await flushPromises()
			expect(uids()).toEqual(['olga'])
		} finally {
			vi.useRealTimers()
		}
	})

	it('searches users by name and only lets users with a vault be picked', async () => {
		vi.useFakeTimers()
		try {
			const olga = {
				userId: 'olga',
				displayName: 'Olga',
				vaultStatus: 'active',
			}
			const piet = { userId: 'piet', displayName: 'Piet', vaultStatus: 'none' }
			const wrapper = await mountWith({ policy: 'optional', officers: [] }, [
				olga,
				piet,
			])

			wrapper.vm.search('l')
			wrapper.vm.search('')
			wrapper.vm.search('i')
			await vi.advanceTimersByTimeAsync(300)
			await flushPromises()

			expect(wrapper.vm.isSelectable(olga)).toBe(true)
			expect(wrapper.vm.isSelectable(piet)).toBe(false)
			const options = wrapper.findAll('.opt')
			expect(options.map((o) => o.attributes('data-uid'))).toEqual(['piet'])
			expect(options[0].attributes('data-selectable')).toBe('false')
			expect(options[0].text()).toContain('has not set up a vault yet')

			wrapper.vm.search('ol')
			await vi.advanceTimersByTimeAsync(300)
			await flushPromises()
			expect(wrapper.find('.opt').attributes('data-selectable')).toBe('true')
			expect(wrapper.vm.optionLabel(olga)).toBe('Olga (olga)')
		} finally {
			vi.useRealTimers()
		}
	})

	it('follows the picks with the threshold and refuses a higher one', async () => {
		const wrapper = await mountWith(
			{ policy: 'optional', officers: ['ada', 'bob'], threshold: 1 },
			[ADA, BOB],
		)
		const threshold = wrapper.find('[data-testid="account-recovery-threshold"]')
		expect(threshold.attributes('max')).toBe('2')
		expect(
			wrapper.find('[data-testid="account-recovery-threshold-hint"]').exists(),
		).toBe(true)

		const put = vi.spyOn(axios, 'put').mockResolvedValue({ data: {} })
		await threshold.setValue('3')
		const save = wrapper.find('[data-testid="account-recovery-save"]')
		expect(save.attributes('disabled')).toBeDefined()
		await wrapper.vm.save()
		expect(put).not.toHaveBeenCalled()
	})

	it('marks a stored officer whose account no longer exists', async () => {
		const wrapper = await mountWith(
			{ policy: 'optional', officers: ['ada', 'ghost'], threshold: 1 },
			[ADA],
		)

		expect(wrapper.vm.officers.map((o) => o.displayName)).toEqual([
			'Ada Lovelace',
			'ghost',
		])
		expect(wrapper.vm.missingOfficers).toEqual(['ghost'])
		expect(
			wrapper.find('[data-testid="account-recovery-missing"]').exists(),
		).toBe(true)
	})
})
