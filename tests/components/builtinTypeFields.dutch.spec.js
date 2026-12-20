/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A Dutch user saves a certificate with a private key: the encrypted
 * additional fields hold it under the fixed English name "Private key", and
 * the edit form and the detail sidebar label it in Dutch. `@nextcloud/l10n`
 * is faked with the shipped Dutch value (l10n/nl.js) so the labels are built
 * exactly as they are for a Dutch reader.
 *
 * @spec openspec/specs/builtin-type-fields/spec.md#requirement-built-in-field-values-keep-a-fixed-name
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

const DUTCH = {
	'Private key': 'Privésleutel',
	Passphrase: 'Wachtwoordzin',
	Certificate: 'Certificaat',
}

vi.mock('@nextcloud/l10n', async (importOriginal) => ({
	...(await importOriginal()),
	translate: (_app, text) => DUTCH[text] ?? text,
	t: (_app, text) => DUTCH[text] ?? text,
}))

const { memberLabel, typeFieldsOf } = await import(
	'../../src/utils/builtinTypeFields.js'
)
const { mergeTypedValues } = await import('../../src/utils/typedFields.js')
const { default: TypedFieldsForm } = await import(
	'../../src/components/TypedFieldsForm.vue'
)

const PEM = '-----BEGIN PRIVATE KEY-----\nMIIB\n-----END PRIVATE KEY-----'

describe('A Dutch user saves a private key', () => {
	it('stores it under "Private key" and shows it as Privésleutel', () => {
		const fields = typeFieldsOf({ name: 'certificate' })

		const blob = mergeTypedValues({}, fields, { 'private-key': PEM })
		expect(blob).toEqual({ 'Private key': PEM })
		expect(Object.keys(blob)).not.toContain('Privésleutel')

		// The detail sidebar labels a stored member through the field's displayLabel.
		expect(memberLabel('certificate', 'Private key')).toBe('Privésleutel')

		// The edit dialog's typed form.
		const wrapper = mount(TypedFieldsForm, {
			props: { fields, values: { 'private-key': PEM } },
			global: {
				stubs: {
					MaskedTextArea: {
						props: ['label', 'modelValue'],
						template: '<label class="multi">{{ label }}</label>',
					},
					NcPasswordField: {
						props: ['label'],
						template: '<label class="pw">{{ label }}</label>',
					},
					NcTextField: {
						props: ['label'],
						template: '<label class="text">{{ label }}</label>',
					},
				},
			},
		})
		expect(wrapper.findAll('label').map((l) => l.text())).toEqual([
			'Privésleutel',
			'Wachtwoordzin',
		])
	})
})
