/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * What a CXF import does with credit-card and identity-document entries
 * today: the mapping has no card or identity type yet, so each entry is
 * rejected with a reason and nothing is stored silently wrong.
 *
 * @spec openspec/specs/cxf-import-export/spec.md#requirement-unmapped-item-report
 */

import { describe, expect, it } from 'vitest'
import { cxfToRows, parseCxfDocument } from '../../src/cxf/cxf.js'

const doc = {
	version: { major: 1, minor: 0 },
	exporter: 'other-vault',
	timestamp: 1750000000,
	accounts: [
		{
			id: 'acc-1',
			userName: 'alice',
			items: [
				{
					id: 'it-1',
					title: 'Visa',
					credentials: [
						{
							type: 'credit-card',
							number: { value: '4111111111111111' },
						},
					],
				},
				{
					id: 'it-2',
					title: 'Passport',
					credentials: [
						{
							type: 'identity-document',
							identificationNumber: { value: 'NL123' },
						},
					],
				},
				{
					id: 'it-3',
					title: 'Plain note',
					credentials: [{ type: 'note', content: { value: 'hello' } }],
				},
			],
		},
	],
}

describe('CXF import of card and identity entries', () => {
	const rows = cxfToRows(parseCxfDocument(JSON.stringify(doc)))
	const byName = Object.fromEntries(rows.map((row) => [row.name, row]))

	it('rejects a credit-card entry with a reason instead of storing it', () => {
		expect(byName.Visa.errors).toHaveLength(1)
		expect(byName.Visa.errors[0]).toMatch(
			/Unsupported CXF credential type "credit-card"/,
		)
	})

	it('rejects an identity-document entry with a reason instead of storing it', () => {
		expect(byName.Passport.errors).toHaveLength(1)
		expect(byName.Passport.errors[0]).toMatch(
			/Unsupported CXF credential type "identity-document"/,
		)
	})

	it('still imports the supported entries of the same document', () => {
		expect(byName['Plain note'].type).toBe('note')
		expect(byName['Plain note'].errors ?? []).toHaveLength(0)
	})
})
