/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component tests for the import wizard dialog (secret-import §4).
 *
 * Locks down:
 *  - A locked vault blocks the wizard (lock guard) and the file pick reads
 *    nothing.
 *  - The mapping step cannot proceed without at least one parsed row.
 *  - Abandoning before commit creates nothing and resets the store.
 *
 * Runs under jsdom with lightweight @nextcloud/vue stubs.
 *
 * @spec openspec/specs/secret-import/spec.md
 */

import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ImportWizardDialog from '../../src/dialogs/ImportWizardDialog.vue'
import { useImportStore } from '../../src/store/modules/import.js'
import { useSessionStore } from '../../src/store/modules/session.js'

const ncStubs = {
	NcDialog: {
		props: ['name', 'open', 'size'],
		template: '<div><slot /><slot name="actions" /></div>',
	},
	NcButton: {
		props: ['type', 'disabled'],
		template:
			'<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
	},
	NcNoteCard: { props: ['type'], template: '<div class="note"><slot /></div>' },
	NcSelect: {
		props: ['options', 'reduce', 'inputLabel', 'clearable', 'modelValue'],
		template: '<div />',
	},
	NcPasswordField: {
		props: ['value', 'label'],
		template: '<input type="password" />',
	},
	NcCheckboxRadioSwitch: {
		props: ['modelValue'],
		template: '<label><slot /></label>',
	},
	NcLoadingIcon: { props: ['size'], template: '<div />' },
	NcEmptyContent: { props: ['name'], template: '<div><slot /></div>' },
}

const mountOpts = { global: { stubs: ncStubs, mocks: { t: (app, s, _vars) => s } } }

describe('ImportWizardDialog', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
	})

	it('shows the lock guard and reads no file when the vault is locked', async () => {
		const session = useSessionStore()
		session.cryptoKey = null // locked
		const wrapper = mount(ImportWizardDialog, {
			propsData: { open: true },
			...mountOpts,
		})
		const store = useImportStore()
		const parseSpy = vi.spyOn(store, 'parseFile')

		expect(wrapper.vm.locked).toBe(true)
		// A file pick while locked must not read/parse.
		await wrapper.vm.onFilePicked({
			target: {
				files: [
					{
						text: async () => 'x',
						slice: () => ({
							arrayBuffer: async () => new Uint8Array(4).buffer,
						}),
					},
				],
			},
		})
		expect(parseSpy).not.toHaveBeenCalled()
	})

	it('cannot proceed from mapping without at least one parsed row', async () => {
		useSessionStore().cryptoKey = { fake: true }
		const wrapper = mount(ImportWizardDialog, {
			propsData: { open: true },
			...mountOpts,
		})
		const store = useImportStore()
		store.goToStep('mapping')
		store.rows = []
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.canProceed).toBe(false)

		store.rows = [{ sourceRow: 1, name: 'X', errors: [] }]
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.canProceed).toBe(true)
	})

	it('marks a preview row that brings a code or passkeys along (keepiq#1327)', async () => {
		useSessionStore().cryptoKey = { fake: true }
		const wrapper = mount(ImportWizardDialog, {
			propsData: { open: true },
			...mountOpts,
		})
		const store = useImportStore()
		store.goToStep('mapping')
		store.rows = [
			{
				sourceRow: 1,
				name: 'Bank',
				totp: 'JBSWY3DPEHPK3PXP',
				passkeys: '[{}]',
				errors: [],
			},
			{ sourceRow: 2, name: 'Plain', errors: [] },
		]
		await wrapper.vm.$nextTick()

		const [bank, plain] = wrapper.findAll('tbody tr')
		expect(bank.find('[data-testid="login-marker-totp"]').exists()).toBe(true)
		expect(bank.find('[data-testid="login-marker-passkeys"]').exists()).toBe(
			true,
		)
		expect(plain.find('[data-testid="login-marker-totp"]').exists()).toBe(false)
		expect(plain.find('[data-testid="login-marker-passkeys"]').exists()).toBe(
			false,
		)
	})

	it('marks a duplicate row that brings a code along', async () => {
		useSessionStore().cryptoKey = { fake: true }
		const wrapper = mount(ImportWizardDialog, {
			propsData: { open: true },
			...mountOpts,
		})
		const store = useImportStore()
		store.goToStep('duplicates')
		store.duplicates = [
			{ sourceRow: 1, name: 'Bank', totp: 'JBSWY3DPEHPK3PXP', errors: [] },
			{ sourceRow: 2, name: 'Plain', errors: [] },
		]
		await wrapper.vm.$nextTick()

		const [bank, plain] = wrapper.findAll('tbody tr')
		expect(bank.find('[data-testid="login-marker-totp"]').exists()).toBe(true)
		expect(plain.find('[data-testid="login-marker-totp"]').exists()).toBe(false)
	})

	it('passes the one-folder choice to the commit, named after the file and date (keepiq#749)', async () => {
		useSessionStore().cryptoKey = { fake: true }
		const wrapper = mount(ImportWizardDialog, {
			propsData: { open: true },
			...mountOpts,
		})
		const store = useImportStore()
		const commit = vi.spyOn(store, 'commit').mockResolvedValue()
		store.goToStep('duplicates')
		wrapper.vm.sourceName = 'bitwarden_export.json'
		wrapper.vm.underOneFolder = true

		await wrapper.vm.next()

		const today = new Date().toISOString().slice(0, 10)
		expect(commit).toHaveBeenCalledWith({
			rootFolder: `bitwarden_export ${today}`,
		})
	})

	it('commits without a root folder when the switch is off', async () => {
		useSessionStore().cryptoKey = { fake: true }
		const wrapper = mount(ImportWizardDialog, {
			propsData: { open: true },
			...mountOpts,
		})
		const store = useImportStore()
		const commit = vi.spyOn(store, 'commit').mockResolvedValue()
		store.goToStep('duplicates')

		await wrapper.vm.next()

		expect(commit).toHaveBeenCalledWith({ rootFolder: '' })
	})

	it('shows how many batches have been imported while a large import commits', async () => {
		vi.spyOn(ImportWizardDialog.methods, 't').mockImplementation(
			(_app, text, vars = {}) =>
				text.replace(/\{(\w+)\}/g, (_, key) => vars[key]),
		)
		useSessionStore().cryptoKey = { fake: true }
		const wrapper = mount(ImportWizardDialog, {
			propsData: { open: true },
			...mountOpts,
		})
		const store = useImportStore()
		store.goToStep('commit')
		store.totalChunks = 40
		store.committedChunks = 7
		await wrapper.vm.$nextTick()

		expect(wrapper.text()).toContain(
			'Encrypting and importing… 7 of 40 batches.',
		)
		vi.restoreAllMocks()
	})

	it('abandoning before commit resets the store and creates nothing', async () => {
		useSessionStore().cryptoKey = { fake: true }
		const wrapper = mount(ImportWizardDialog, {
			propsData: { open: true },
			...mountOpts,
		})
		const store = useImportStore()
		store.goToStep('mapping')
		store.rows = [{ sourceRow: 1, name: 'X', errors: [] }]

		wrapper.vm.onUpdateOpen(false)
		expect(store.rows).toEqual([])
		expect(store.step).toBe('pick')
		expect(store.summary).toBeNull()
		expect(wrapper.emitted('update:open')[0]).toEqual([false])
	})

	it('detects a KDBX file on pick and shows guidance instead of parsing', async () => {
		useSessionStore().cryptoKey = { fake: true }
		const wrapper = mount(ImportWizardDialog, {
			propsData: { open: true },
			...mountOpts,
		})
		const store = useImportStore()
		const parseSpy = vi.spyOn(store, 'parseFile')

		const kdbxHead = new Uint8Array([0x9a, 0xa2, 0xd9, 0x03]).buffer
		await wrapper.vm.onFilePicked({
			target: {
				files: [
					{
						slice: () => ({ arrayBuffer: async () => kdbxHead }),
						text: async () => '',
					},
				],
			},
		})
		expect(wrapper.vm.kdbxDetected).toBe(true)
		expect(parseSpy).not.toHaveBeenCalled()
		await wrapper.vm.$nextTick()
		expect(wrapper.text()).toContain(
			'In KeePass, choose File → Export → KeePass XML (2.x) and import the resulting XML file instead.',
		)
	})
})
