/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The folder form's name field (labelled for a vault or a folder, with the
 * save error above it) and the item's master-password switch: what each one
 * shows and what it emits.
 *
 * @spec openspec/specs/item-master-password-reprompt/spec.md
 */

import { NcCheckboxRadioSwitch, NcNoteCard, NcTextField } from '@nextcloud/vue'
import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import FolderNameField from '../../src/components/FolderNameField.vue'
import RepromptSwitch from '../../src/components/RepromptSwitch.vue'

describe('FolderNameField', () => {
	it('labels the field as a folder name, and shows no error without one', () => {
		const wrapper = mount(FolderNameField, { props: { modelValue: 'Work' } })

		const field = wrapper.findComponent(NcTextField)
		expect(field.props('label')).toBe('Folder name')
		expect(field.props('modelValue')).toBe('Work')
		expect(field.attributes('required')).toBeDefined()
		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)
	})

	it('labels the field as a vault name at the top level', () => {
		const wrapper = mount(FolderNameField, {
			props: { modelValue: 'Family', vaultLevel: true },
		})

		expect(wrapper.findComponent(NcTextField).props('label')).toBe('Vault name')
	})

	it('shows the save error as an error note above the field', () => {
		const wrapper = mount(FolderNameField, {
			props: { modelValue: 'Work', error: 'A folder with this name exists.' },
		})

		const note = wrapper.findComponent(NcNoteCard)
		expect(note.props('type')).toBe('error')
		expect(note.text()).toBe('A folder with this name exists.')
	})

	it('passes what is typed on as the new name', async () => {
		const wrapper = mount(FolderNameField, { props: { modelValue: '' } })

		wrapper.findComponent(NcTextField).vm.$emit('update:modelValue', 'Travel')

		expect(wrapper.emitted('update:modelValue')).toEqual([['Travel']])
	})
})

describe('RepromptSwitch', () => {
	it('shows the switch as set, with its question, and enabled by default', () => {
		const wrapper = mount(RepromptSwitch, { props: { modelValue: true } })

		const toggle = wrapper.findComponent(NcCheckboxRadioSwitch)
		expect(toggle.props('modelValue')).toBe(true)
		expect(toggle.props('disabled')).toBe(false)
		expect(toggle.attributes('data-testid')).toBe('secret-reprompt')
		expect(wrapper.text()).toContain(
			'Ask for my master password before showing or filling this item',
		)
	})

	it('is off by default and can be disabled while the dialog saves', () => {
		const wrapper = mount(RepromptSwitch, { props: { disabled: true } })

		const toggle = wrapper.findComponent(NcCheckboxRadioSwitch)
		expect(toggle.props('modelValue')).toBe(false)
		expect(toggle.props('disabled')).toBe(true)
	})

	it('emits the new value when it is switched', () => {
		const wrapper = mount(RepromptSwitch, { props: { modelValue: false } })

		wrapper
			.findComponent(NcCheckboxRadioSwitch)
			.vm.$emit('update:modelValue', true)

		expect(wrapper.emitted('update:modelValue')).toEqual([[true]])
	})
})
