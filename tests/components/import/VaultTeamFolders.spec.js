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

import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useVaultSharingStore } from '../../../src/import/vaultTeamFolders.js'
import { useGroupStore } from '../../../src/store/modules/group.js'
import { useImportStore } from '../../../src/store/modules/import.js'
import { useShareStore } from '../../../src/store/modules/share.js'
import { useTeamFolderStore } from '../../../src/store/modules/teamFolder.js'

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
		props: [
			'options',
			'modelValue',
			'inputLabel',
			'ariaLabelCombobox',
			'multiple',
			'loading',
		],
		emits: ['update:modelValue', 'search'],
		template: '<div class="select" :aria-label="inputLabel" />',
	},
}

/**
 * The member pickers of the step, in row order.
 *
 * @param {object} wrapper The mounted step.
 * @return {Array<object>} The pickers.
 */
function memberPickers(wrapper) {
	return wrapper
		.findAllComponents({ name: 'NcSelect' })
		.filter((p) => String(p.props('ariaLabelCombobox')).startsWith('Members of'))
}

/**
 * The destination pickers of the step, in row order.
 *
 * @param {object} wrapper The mounted step.
 * @return {Array<object>} The pickers.
 */
function destinationPickers(wrapper) {
	return wrapper
		.findAllComponents({ name: 'NcSelect' })
		.filter((p) => String(p.props('inputLabel')).startsWith('Destination of'))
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
		vi.spyOn(useTeamFolderStore(), 'fetchTeamFolders').mockResolvedValue(
			undefined,
		)
	})

	afterEach(() => {
		vi.useRealTimers()
		vi.restoreAllMocks()
	})

	it('is on by default with one member picker per vault', () => {
		const { wrapper } = mountStep()
		expect(useVaultSharingStore().enabled).toBe(true)
		const pickers = memberPickers(wrapper)
		expect(pickers.map((p) => p.props('ariaLabelCombobox'))).toEqual([
			'Members of Ops',
			'Members of Finance',
		])
		expect(pickers[0].props('multiple')).toBe(true)
	})

	it('offers users and groups, a user and a group with one id apart', () => {
		useShareStore().shareableRecipients = [{ id: 'ops', label: 'Olga' }]
		useGroupStore().groups = [{ id: 'ops', label: 'ops' }]
		const { wrapper } = mountStep()
		const options = memberPickers(wrapper)[0].props('options')
		expect(options.map((o) => [o.key, o.type, o.id])).toEqual([
			['user:ops', 'user', 'ops'],
			['group:ops', 'group', 'ops'],
		])
	})

	it('stores the members picked for a vault', async () => {
		const { wrapper } = mountStep()
		const member = { key: 'group:ops', type: 'group', id: 'ops', label: 'ops' }
		await memberPickers(wrapper)[1].vm.$emit('update:modelValue', [member])
		expect(useVaultSharingStore().members).toEqual({ Finance: [member] })
		await memberPickers(wrapper)[1].vm.$emit('update:modelValue', null)
		expect(useVaultSharingStore().members).toEqual({ Finance: [] })
	})

	it('searches users and groups after typing stops, not for an empty term', async () => {
		const users = vi
			.spyOn(useShareStore(), 'searchShareableRecipients')
			.mockResolvedValue([])
		const groups = vi.spyOn(useGroupStore(), 'fetchGroups').mockResolvedValue([])
		const { wrapper } = mountStep()
		const picker = memberPickers(wrapper)[0]
		picker.vm.$emit('search', '')
		picker.vm.$emit('search', 'op')
		picker.vm.$emit('search', 'ops')
		vi.runAllTimers()
		expect(users.mock.calls).toEqual([['ops']])
		expect(groups.mock.calls).toEqual([['ops']])
	})

	it('shows one named row per vault with its password count and a new team folder proposed', async () => {
		const { wrapper } = mountStep()
		await flushPromises()
		const rows = wrapper.findAll('tbody tr')
		expect(rows.map((row) => row.find('th').text())).toEqual(['Ops', 'Finance'])
		expect(rows.map((row) => row.findAll('td')[0].text())).toEqual(['1', '1'])
		expect(
			destinationPickers(wrapper).map((p) => p.props('modelValue')?.label),
		).toEqual(['New: Ops', 'New: Finance'])
	})

	it('proposes an existing team folder of the same name, with its members read-only', async () => {
		vi.spyOn(useTeamFolderStore(), 'fetchTeamFolders').mockImplementation(
			async function () {
				this.owned = [
					{
						id: 'tf-ops',
						name: 'Ops',
						members: [{ displayName: 'Olga' }],
					},
				]
			},
		)
		const { wrapper } = mountStep()
		await flushPromises()
		expect(destinationPickers(wrapper)[0].props('modelValue')?.label).toBe(
			'Existing: Ops',
		)
		expect(
			wrapper.find('[data-testid="import-vault-existing-members-Ops"]').text(),
		).toBe('Olga')
		expect(
			memberPickers(wrapper).map((p) => p.props('ariaLabelCombobox')),
		).toEqual(['Members of Finance'])
	})

	it('names a member of an existing team folder by its user or group id', async () => {
		vi.spyOn(useTeamFolderStore(), 'fetchTeamFolders').mockImplementation(
			async function () {
				this.owned = [
					{
						id: 'tf-ops',
						name: 'Ops',
						members: [
							{
								id: 'membership-1',
								memberType: 'user',
								memberId: 'olga',
							},
						],
					},
				]
			},
		)
		const { wrapper } = mountStep()
		await flushPromises()
		expect(
			wrapper.find('[data-testid="import-vault-existing-members-Ops"]').text(),
		).toBe('olga')
	})

	it('asks for the labels unescaped, so a name keeps its ampersand', async () => {
		const translate = vi.spyOn(globalThis, 't')
		const { wrapper } = mountStep()
		await flushPromises()
		expect(destinationPickers(wrapper)).toHaveLength(2)
		const named = translate.mock.calls.filter(([, text]) =>
			/\{(vault|name)\}/.test(text),
		)
		expect(named.length).toBeGreaterThan(0)
		for (const call of named) {
			expect(call[4]).toEqual({ escape: false })
		}
	})

	it('names the vaults that would land in one place', async () => {
		const { wrapper } = mountStep()
		await flushPromises()
		const finance = destinationPickers(wrapper)[1]
		useVaultSharingStore().setDestination('Finance', {
			kind: 'new',
			name: 'ops',
		})
		await finance.vm.$nextTick()
		expect(
			wrapper.find('[data-testid="import-vault-collision"]').text(),
		).toContain('Ops, Finance')
	})

	it('hides the pickers when the wizard turns the option off', async () => {
		const { wrapper } = mountStep()
		useVaultSharingStore().enabled = false
		await wrapper.vm.$nextTick()
		expect(wrapper.findAllComponents({ name: 'NcSelect' })).toHaveLength(0)
	})
})
