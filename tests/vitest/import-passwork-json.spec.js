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
		})
		expect(row.tags).toEqual(['prod', 'ssh'])
		expect(row.folderPath).toEqual(['Team', 'Infra', 'Servers'])
	})

	it('masks a password-type custom field', () => {
		const [row] = parsePassworkJson({
			passwords: [
				{
					fields: {
						name: 'Db',
						password: 'x',
						custom: [
							{
								name: 'Root password',
								value: 's3cret',
								type: 'password',
							},
							{ name: 'Host', value: 'db.test', type: 'text' },
						],
					},
				},
			],
		})
		expect(row.additionalFields).toEqual({
			'Root password': 's3cret',
			Host: 'db.test',
			'@schema': { 'Root password': { type: 'string', hidden: true } },
		})
	})

	it('keeps a slash inside a vault or folder name in one folder', () => {
		const [row, second] = parsePassworkJson({
			vaults: [
				{
					id: 'v1',
					name: 'Clients A/B',
					folders: [{ id: 'f1', name: 'Web / API', parentId: null }],
				},
			],
			passwords: [
				{
					vaultId: 'v1',
					folderId: 'f1',
					fields: { name: 'One', password: 'x' },
				},
				{
					vaultId: 'v1',
					path: [{ id: 'f1', name: 'Web / API' }],
					fields: { name: 'Two', password: 'y' },
				},
			],
		})
		expect(row.folderPath).toEqual(['Clients A/B', 'Web / API'])
		expect(second.folderPath).toEqual(['Clients A/B', 'Web / API'])
	})

	it('keeps two same-named vaults apart', () => {
		const rows = parsePassworkJson({
			vaults: [
				{
					id: 'v1',
					name: 'Clients',
					folders: [{ id: 'f1', name: 'Web', parentId: null }],
				},
				{
					id: 'v2',
					name: 'Clients',
					folders: [{ id: 'f2', name: 'Web', parentId: null }],
				},
				{ id: 'v3', name: 'Clients' },
			],
			passwords: [
				{
					vaultId: 'v1',
					folderId: 'f1',
					fields: { name: 'A', password: 'x' },
				},
				{
					vaultId: 'v2',
					vaultName: 'Clients',
					folderId: 'f2',
					fields: { name: 'B', password: 'y' },
				},
			],
		})
		expect(rows[0].folderPath).toEqual(['Clients', 'Web'])
		expect(rows[1].folderPath).toEqual(['Clients (2)', 'Web'])
		expect(rows.folderPaths).toEqual([
			['Clients'],
			['Clients (2)'],
			['Clients (3)'],
			['Clients', 'Web'],
			['Clients (2)', 'Web'],
		])
	})

	it('keeps two same-named vaults of a nested export apart', () => {
		const rows = parsePassworkJson({
			vaults: [
				{ name: 'Ops', passwords: [{ name: 'A', password: 'a' }] },
				{ name: 'Ops', passwords: [{ name: 'B', password: 'b' }] },
			],
		})
		expect(rows[0].folderPath).toEqual(['Ops'])
		expect(rows[1].folderPath).toEqual(['Ops (2)'])
		expect(rows.folderPaths).toEqual([['Ops'], ['Ops (2)']])
	})

	it('lists every vault and folder path, also the empty ones', () => {
		const rows = parsePassworkJson({
			vaults: [
				{
					id: 'v1',
					name: 'Team',
					folders: [
						{ id: 'f1', name: 'Infra', parentId: null },
						{ id: 'f2', name: 'Servers', parentId: 'f1' },
						{ id: 'f3', name: 'Empty / old', parentId: 'f1' },
					],
				},
				{ id: 'v2', name: 'Empty vault' },
			],
			passwords: [
				{
					vaultId: 'v1',
					folderId: 'f2',
					fields: { name: 'A', password: 'x' },
				},
			],
		})
		expect(Object.keys(rows)).toEqual(['0'])
		expect(rows.folderPaths).toEqual([
			['Team'],
			['Empty vault'],
			['Team', 'Infra'],
			['Team', 'Infra', 'Servers'],
			['Team', 'Infra', 'Empty / old'],
		])
	})

	it('lists the paths of a nested export, also an empty folder', () => {
		const rows = parsePassworkJson({
			vaults: [
				{
					name: 'Personal',
					passwords: [{ name: 'Mail', password: 'a' }],
					folders: [{ name: 'Empty', children: [] }],
				},
			],
		})
		expect(rows.folderPaths).toEqual([['Personal'], ['Personal', 'Empty']])
	})

	it('drops the redundant folderName field', () => {
		const [row] = parsePassworkJson({
			passwords: [
				{
					folderName: 'Infra',
					fields: { name: 'Box', password: 'x' },
				},
			],
		})
		expect(row.additionalFields).toBeNull()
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
