/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The import wizard's source-format select renders each format name whole.
 * The library's default option splits a name of ten or more characters in
 * two for ellipsising, which showed "Generic CSV" as "Generi c CSV".
 *
 * @spec openspec/specs/secret-import/spec.md#requirement-supported-import-formats
 */

import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import ImportWizardDialog from '../../src/dialogs/ImportWizardDialog.vue'
import { listParsers } from '../../src/import/parserRegistry.js'
import { useSessionStore } from '../../src/store/modules/session.js'

import '../../src/import/parsers/index.js'

const stubs = {
	CnDialog: {
		props: ['name', 'open', 'size'],
		template: '<div><slot /><slot name="actions" /></div>',
	},
	NcDialog: {
		props: ['name', 'open', 'size'],
		template: '<div><slot /><slot name="actions" /></div>',
	},
	NcButton: { template: '<button><slot /></button>' },
	NcNoteCard: { template: '<div><slot /></div>' },
	// Renders the caller's option and selected-option slots, the way the
	// real select does in its dropdown and its toggle.
	NcSelect: {
		props: ['options', 'reduce', 'inputLabel', 'clearable', 'modelValue'],
		template: `<div>
			<div v-for="o in options" :key="o.value" class="opt"><slot name="option" v-bind="o" /></div>
			<div class="selected"><slot name="selected-option" v-bind="options[0]" /></div>
		</div>`,
	},
	NcPasswordField: { template: '<input />' },
	NcCheckboxRadioSwitch: { template: '<label><slot /></label>' },
	NcLoadingIcon: { template: '<div />' },
	NcEmptyContent: { template: '<div />' },
}

describe('ImportWizardDialog source-format labels', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
	})

	it('renders every format name as one unbroken label', () => {
		useSessionStore().cryptoKey = { fake: true }
		const wrapper = mount(ImportWizardDialog, {
			props: { open: true },
			global: { stubs },
		})

		const labels = wrapper
			.findAll('.opt .import-wizard__format')
			.map((w) => w.text())
		expect(labels).toEqual(listParsers().map((p) => p.label))
		expect(labels).toContain('Generic CSV')
		expect(wrapper.find('.opt .name-parts').exists()).toBe(false)
		expect(wrapper.find('.selected .import-wizard__format').text()).toBe(
			listParsers()[0].label,
		)
	})
})
