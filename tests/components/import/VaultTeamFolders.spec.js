/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The import wizard's Passwork team-folder step: the option on by default,
 * one member picker per vault offering users and groups, the picked members
 * stored per vault, and no pickers with the option off.
 *
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
 */

import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useVaultSharingStore } from '../../../src/import/vaultTeamFolders.js'
import { useGroupStore } from '../../../src/store/modules/group.js'
import { useImportStore } from '../../../src/store/modules/import.js'
import { useShareStore } from '../../../src/store/modules/share.js'

// The suite-wide t() stub returns the key unfilled; fill the placeholders so
// the test reads which vault each picker names.
vi.hoisted(() => {
	globalThis.t = (app, s, vars = {}) =>
		s.replace(/{(\w+)}/g, (m, k) => (k in vars ? vars[k] : m))
})

const { default: VaultTeamFolders } =
	await import('../../../src/components/import/VaultTeamFolders.vue')

const stubs = {
	NcCheckboxRadioSwitch: {
		name: 'NcCheckboxRadioSwitch',
		props: ['modelValue'],
		emits: ['update:modelValue'],
		template: '<label class="toggle"><slot /></label>',
	},
	NcSelect: {
		name: 'NcSelect',
		props: ['options', 'modelValue', 'inputLabel', 'multiple', 'loading'],
		emits: ['update:modelValue', 'search'],
		template: '<div class="select" :aria-label="inputLabel" />',
	},
}

/**
 * Mount the step over a parsed two-vault Passwork export.
 *
 * @return {object} The wrapper and the import store.
 */
function mountStep() {
	const store = useImportStore()
	store.format = 'passwork-json'
	store.rows = [{ folderPath: ['Ops'] }, { folderPath: ['Finance', 'Q1'] }]
	const wrapper = mount(VaultTeamFolders, {
		global: { stubs, mixins: [{ methods: { t: globalThis.t } }] },
	})
	return { wrapper, store }
}

describe('VaultTeamFolders', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.useFakeTimers()
	})

	afterEach(() => {
		vi.useRealTimers()
		vi.restoreAllMocks()
	})

	it('is on by default with one member picker per vault', () => {
		const { wrapper } = mountStep()
		const toggle = wrapper.findComponent({ name: 'NcCheckboxRadioSwitch' })
		expect(toggle.props('modelValue')).toBe(true)
		const pickers = wrapper.findAllComponents({ name: 'NcSelect' })
		expect(pickers.map((p) => p.props('inputLabel'))).toEqual([
			'Members of Ops',
			'Members of Finance',
		])
		expect(pickers[0].props('multiple')).toBe(true)
	})

	it('offers users and groups, a user and a group with one id apart', () => {
		useShareStore().shareableRecipients = [{ id: 'ops', label: 'Olga' }]
		useGroupStore().groups = [{ id: 'ops', label: 'ops' }]
		const { wrapper } = mountStep()
		const options = wrapper.findComponent({ name: 'NcSelect' }).props('options')
		expect(options.map((o) => [o.key, o.type, o.id])).toEqual([
			['user:ops', 'user', 'ops'],
			['group:ops', 'group', 'ops'],
		])
	})

	it('stores the members picked for a vault', async () => {
		const { wrapper } = mountStep()
		const member = { key: 'group:ops', type: 'group', id: 'ops', label: 'ops' }
		await wrapper
			.findAllComponents({ name: 'NcSelect' })[1]
			.vm.$emit('update:modelValue', [member])
		expect(useVaultSharingStore().members).toEqual({ Finance: [member] })
		await wrapper
			.findAllComponents({ name: 'NcSelect' })[1]
			.vm.$emit('update:modelValue', null)
		expect(useVaultSharingStore().members).toEqual({ Finance: [] })
	})

	it('searches users and groups after typing stops, not for an empty term', async () => {
		const users = vi
			.spyOn(useShareStore(), 'searchShareableRecipients')
			.mockResolvedValue([])
		const groups = vi.spyOn(useGroupStore(), 'fetchGroups').mockResolvedValue([])
		const { wrapper } = mountStep()
		const picker = wrapper.findComponent({ name: 'NcSelect' })
		picker.vm.$emit('search', '')
		picker.vm.$emit('search', 'op')
		picker.vm.$emit('search', 'ops')
		vi.runAllTimers()
		expect(users.mock.calls).toEqual([['ops']])
		expect(groups.mock.calls).toEqual([['ops']])
	})

	it('hides the pickers with the option off', async () => {
		const { wrapper } = mountStep()
		await wrapper
			.findComponent({ name: 'NcCheckboxRadioSwitch' })
			.vm.$emit('update:modelValue', false)
		expect(useVaultSharingStore().enabled).toBe(false)
		expect(wrapper.findAllComponents({ name: 'NcSelect' })).toHaveLength(0)
	})
})
