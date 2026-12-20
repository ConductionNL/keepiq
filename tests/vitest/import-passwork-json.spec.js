/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for the Passwork JSON export parser
 * (`src/import/parsers/passworkJson.js`). Every fixture is synthetic: no real
 * vault data.
 *
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-json-export-import
 */

import { describe, expect, it } from 'vitest'
import { listParsers } from '../../src/import/parserRegistry.js'
import {
	ATTACHMENT_NOTE,
	parsePassworkJson,
	passworkJsonParser,
} from '../../src/import/parsers/passworkJson.js'

import '../../src/import/parsers/index.js'

const SEED = 'JBSWY3DPEHPK3PXP'

/** A flat export: vaults with their folders, passwords with a path. */
const FLAT = {
	vaults: [
		{
			id: 'v1',
			name: 'Team',
			folders: [
				{ id: 'f1', name: 'Infra', parentId: null },
				{ id: 'f2', name: 'Servers', parentId: 'f1' },
			],
		},
	],
	passwords: [
		{
			vaultName: 'Team',
			path: [
				{ id: 'f1', name: 'Infra' },
				{ id: 'f2', name: 'Servers' },
			],
			folderId: 'f2',
			fields: {
				name: 'Web server',
				login: 'root',
				password: 'pw-1',
				url: 'https://web.example.test',
				note: 'Rotate monthly',
				custom: [
					{ name: 'TOTP 1', value: SEED, type: 'totp' },
					{ name: 'Port', value: '2222', type: 'text' },
				],
			},
			tags: ['prod', { name: 'ssh' }],
		},
		{
			vaultId: 'v1',
			folderId: 'f2',
			fields: { name: 'Backup box', login: 'bk', password: 'pw-2' },
			attachments: [{ name: 'key.pem' }],
		},
		{
			vaultName: 'Team',
			fields: { name: 'Root item', password: 'pw-3', hostId: 'h-9' },
		},
	],
}

describe('Passwork JSON parser', () => {
	it('registers as "Passwork (JSON export)" in the wizard formats', () => {
		const parser = listParsers().find((p) => p.id === 'passwork-json')
		expect(parser?.label).toBe('Passwork (JSON export)')
		expect(passworkJsonParser.requiresPassphrase).toBe(false)
	})

	it('maps fields, vault + folder path, TOTP, custom fields and tags', () => {
		const [row] = parsePassworkJson(JSON.stringify(FLAT))
		expect(row).toMatchObject({
			sourceRow: 1,
			name: 'Web server',
			login: 'root',
			password: 'pw-1',
			url: 'https://web.example.test',
			folder: 'Team/Infra/Servers',
			type: 'login',
			errors: [],
		})
		expect(row.totp).toBeTruthy()
		expect(row.additionalFields).toEqual({
			notes: 'Rotate monthly',
			Port: '2222',
			tags: 'prod, ssh',
		})
	})

	it('resolves the folder from folderId + parentId when there is no path', () => {
		const rows = parsePassworkJson(FLAT)
		expect(rows[1].folder).toBe('Team/Infra/Servers')
		expect(rows[2].folder).toBe('Team')
	})

	it('notes attachments the export left out', () => {
		const rows = parsePassworkJson(FLAT)
		expect(rows[1].additionalFields.notes).toBe(ATTACHMENT_NOTE)
	})

	it('keeps unknown fields as additional fields instead of dropping them', () => {
		const rows = parsePassworkJson(FLAT)
		expect(rows[2].additionalFields).toEqual({ hostId: 'h-9' })
	})

	it('keeps a TOTP value that is no authenticator key as an additional field', () => {
		const [row] = parsePassworkJson({
			passwords: [
				{
					fields: {
						name: 'Game',
						password: 'x',
						custom: [
							{ name: 'TOTP 1', value: 'not a seed!', type: 'totp' },
						],
					},
				},
			],
		})
		expect(row.totp).toBeUndefined()
		expect(row.additionalFields).toEqual({ 'TOTP 1': 'not a seed!' })
	})

	it('reads a nested export (vaults → folders/children → passwords)', () => {
		const rows = parsePassworkJson({
			vaults: [
				{
					name: 'Personal',
					passwords: [{ name: 'Mail', login: 'me', password: 'a' }],
					folders: [
						{
							name: 'Bank',
							children: [
								{
									name: 'Cards',
									passwords: [
										{
											name: 'Visa',
											password: 'b',
											description: 'Old card',
											customs: [
												{ name: 'Port', value: '1' },
												{ name: 'Port', value: '2' },
											],
										},
									],
								},
							],
						},
					],
				},
			],
		})
		expect(rows.map((r) => [r.name, r.folder])).toEqual([
			['Mail', 'Personal'],
			['Visa', 'Personal/Bank/Cards'],
		])
		expect(rows[1].additionalFields).toEqual({
			notes: 'Old card',
			Port: '1',
			'Port (2)': '2',
		})
	})

	it('rejects a password without a name through the row validation', () => {
		const [row] = parsePassworkJson({
			passwords: [{ fields: { password: 'x' } }],
		})
		expect(row.errors.length).toBeGreaterThan(0)
	})

	it('throws on a file that is not a Passwork export', () => {
		expect(() => parsePassworkJson({ items: null, foo: 1 })).toThrow(/Passwork/)
		expect(() => parsePassworkJson('null')).toThrow(/Passwork/)
		expect(() => parsePassworkJson('{not json')).toThrow()
	})

	it('parses through the registry contract', async () => {
		const rows = await passworkJsonParser.parse(JSON.stringify(FLAT))
		expect(rows).toHaveLength(3)
	})
})
