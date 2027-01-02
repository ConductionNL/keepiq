/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * CXF credit-card and identity-document entities map to `card` and
 * `identity` secrets on import, back to CXF on export, and survive a round
 * trip.
 *
 * @spec openspec/specs/card-identity-items/spec.md#requirement-cxf-credit-card-and-identity-document-alignment
 */

import { describe, expect, it } from 'vitest'
import { buildCxfDocument, cxfToRows, parseCxfDocument } from '../../src/cxf/cxf.js'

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
							fullName: { value: 'A. Example' },
							expiryDate: { value: '2029-03' },
							verificationNumber: { value: '123' },
							pin: { value: '4321' },
						},
					],
				},
				{
					id: 'it-2',
					title: 'Passport',
					credentials: [
						{
							type: 'identity-document',
							fullName: { value: 'Jan van der Berg' },
							identificationNumber: { value: 'NL123' },
							issuingCountry: { value: 'NL' },
							issueDate: { value: '2024-01-02' },
							expiryDate: { value: '2034-01-02' },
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

const rowsOf = (input) => cxfToRows(parseCxfDocument(JSON.stringify(input)))
const byNameOf = (rows) => Object.fromEntries(rows.map((row) => [row.name, row]))

describe('CXF import of card and identity entries', () => {
	const byName = byNameOf(rowsOf(doc))

	it('imports a credit-card as a card secret with its payload', () => {
		expect(byName.Visa.errors ?? []).toHaveLength(0)
		expect(byName.Visa.type).toBe('card')
		expect(JSON.parse(byName.Visa.password)).toEqual({
			number: '4111111111111111',
			expiry: '03/29',
			cvv: '123',
			pin: '4321',
			cardholder: 'A. Example',
		})
	})

	it('imports an identity-document as an identity secret', () => {
		expect(byName.Passport.errors ?? []).toHaveLength(0)
		expect(byName.Passport.type).toBe('identity')
		expect(JSON.parse(byName.Passport.password)).toMatchObject({
			firstName: 'Jan',
			lastName: 'van der Berg',
		})
		expect(byName.Passport.additionalFields).toEqual({
			documentNumber: 'NL123',
			issuingCountry: 'NL',
			issueDate: '2024-01-02',
			expiryDate: '2034-01-02',
		})
	})

	it('reads a card expiry that is already MM/YY and drops one it cannot read', () => {
		const card = (expiryDate) =>
			rowsOf({
				...doc,
				accounts: [
					{
						id: 'a',
						items: [
							{
								id: 'c',
								title: 'Card',
								credentials: [
									{
										type: 'credit-card',
										number: '4111111111111111',
										expiryDate,
									},
								],
							},
						],
					},
				],
			})[0]
		expect(JSON.parse(card('05/30').password).expiry).toBe('05/30')
		expect(JSON.parse(card('soon').password).expiry).toBe('')
	})

	it('still imports the other entries of the same document', () => {
		expect(byName['Plain note'].type).toBe('note')
	})
})

describe('CXF export of card and identity secrets', () => {
	const exported = buildCxfDocument(
		rowsOf(doc).filter((row) => row.type === 'card' || row.type === 'identity'),
	)
	const credentials = exported.document.accounts[0].items.map(
		(item) => item.credentials,
	)

	it('carries credit-card and identity-document credentials with the core fields', () => {
		expect(exported.unmapped).toEqual([])
		expect(credentials[0][0]).toMatchObject({
			type: 'credit-card',
			number: { value: '4111111111111111' },
			fullName: { value: 'A. Example' },
			expiryDate: { value: '2029-03' },
			verificationNumber: { value: '123' },
			pin: { value: '4321' },
		})
		expect(credentials[1][0]).toMatchObject({
			type: 'identity-document',
			fullName: { value: 'Jan van der Berg' },
			identificationNumber: { value: 'NL123' },
			issuingCountry: { value: 'NL' },
		})
	})

	it('does not repeat the document members as custom fields', () => {
		expect(
			credentials[1].some((credential) => credential.type === 'custom-fields'),
		).toBe(false)
	})

	it('reports a card or identity whose payload is unreadable instead of exporting it', () => {
		const result = buildCxfDocument([
			{ name: 'Old card', type: 'card', password: 'plain text' },
			{ name: 'Old ID', type: 'identity', password: '' },
		])
		expect(result.itemCount).toBe(0)
		expect(result.unmapped).toHaveLength(2)
	})
})

describe('CXF round trip of card and identity secrets', () => {
	it('importing an export reproduces the rows', () => {
		const first = rowsOf(doc).filter(
			(row) => row.type === 'card' || row.type === 'identity',
		)
		const { document } = buildCxfDocument(first)
		const second = rowsOf(document)

		expect(second.map((row) => [row.name, row.type, row.password])).toEqual(
			first.map((row) => [row.name, row.type, row.password]),
		)
		expect(second[1].additionalFields).toEqual(first[1].additionalFields)
	})
})
