/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Passwork item to Keepiq secret, one test per row of design D6, and the
 * fingerprint of REQ-PWS-007.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-005
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-006
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-007
 */

import { describe, expect, it } from 'vitest'
import {
	decryptAttachment,
	decryptItem,
	openPrivateKey,
} from '../../../../src/sync/passwork/crypto.js'
import {
	fingerprintItem,
	folderPath,
	mapItem,
	NOTES_FIELD,
	TAGS_FIELD,
} from '../../../../src/sync/passwork/mapper.js'
import { synthetic } from './fixtures.js'

const expected = synthetic('expected.json')
const folders = synthetic('folders.json')
const SMTP_RELAY = '6c0000000000000000000001'
const GITHUB_ADMIN = '6c0000000000000000000002'
const CANARY = '6c0000000000000000000004'

/**
 * Decrypt and map one synthetic item.
 *
 * @param {string} id The item id.
 * @return {Promise<object>} The mapped item.
 */
async function mapped(id) {
	const privateKey = await openPrivateKey(
		synthetic('users-keys.json').keys.privateEncrypted,
		expected.masterKey,
	)
	const item = synthetic(`items/${id}.json`)
	const decrypted = await decryptItem(item, privateKey)
	const attachments = []
	for (const ref of item.attachments) {
		const opened = await decryptAttachment(
			synthetic(`attachments/${id}/${ref.id}.json`),
			decrypted.itemKey,
		)
		attachments.push({ id: ref.id, ...opened })
	}
	return mapItem(item, decrypted, { folders, attachments })
}

/**
 * A plain Passwork item with nothing set.
 *
 * @param {object} [overrides] Fields to set.
 * @return {object} The item.
 */
function plainItem(overrides = {}) {
	return {
		id: 'i1',
		vaultId: 'v1',
		folderId: null,
		name: 'Plain',
		login: '',
		url: '',
		urls: [],
		description: '',
		tags: [],
		attachments: [],
		...overrides,
	}
}

describe('D6 field mapping', () => {
	it('name, url and login map to the same Keepiq fields; other urls become additional urls', async () => {
		const { secret } = await mapped(SMTP_RELAY)
		expect(secret.name).toBe('SMTP relay')
		expect(secret.url).toBe('smtp://mail.example.test')
		expect(secret.login).toBe('relay@example.test')
		expect(secret.additionalUrls).toEqual(['smtps://backup.example.test'])

		const empty = mapItem(plainItem(), { password: '', customs: [] })
		expect(empty.secret.url).toBeNull()
		expect(empty.secret.login).toBeNull()
		expect(empty.secret.additionalUrls).toBeUndefined()
	})

	it('the password maps to key', async () => {
		expect((await mapped(SMTP_RELAY)).secret.key).toBe('T3st!pass')
		expect((await mapped(CANARY)).secret.key).toBe('canary-pass-7f3a')
	})

	it('description maps to the additional field Notes', async () => {
		const { secret } = await mapped(SMTP_RELAY)
		expect(secret.additionalFields[NOTES_FIELD]).toBe('Primary outbound relay.')
		expect(
			mapItem(plainItem(), { password: '', customs: [] }).secret
				.additionalFields,
		).toEqual({})
	})

	it("a totp custom maps to the secret's own totp field", async () => {
		const { secret } = await mapped(GITHUB_ADMIN)
		expect(secret.totp).toBe('JBSWY3DPEHPK3PXP')
		expect(Object.keys(secret.additionalFields)).not.toContain('One-time code')
		expect((await mapped(SMTP_RELAY)).secret.totp).toBe('')
	})

	it('other customs become additional fields under their own name, hidden for password customs', async () => {
		const { secret } = await mapped(SMTP_RELAY)
		expect(secret.additionalFields['API secret']).toBe('sk-test-0123456789')
		expect(secret.additionalFields.Port).toBe('587')
		expect(secret.additionalFields['@schema']).toEqual({
			'API secret': { type: 'string', hidden: true },
		})
	})

	it('a custom whose name clashes with a Keepiq column or another field keeps its value under a free name', () => {
		const { secret } = mapItem(plainItem({ description: 'note' }), {
			password: 'p',
			customs: [
				{ name: 'login', type: 'text', value: 'a' },
				{ name: 'Notes', type: 'text', value: 'b' },
				{ name: 'Notes', type: 'text', value: 'c' },
				{ name: '@schema', type: 'text', value: 'd' },
				{ name: 'First code', type: 'totp', value: 'SEED1' },
				{ name: 'Second code', type: 'totp', value: 'SEED2' },
			],
		})
		expect(secret.totp).toBe('SEED1')
		expect(secret.additionalFields).toMatchObject({
			Notes: 'note',
			'login (2)': 'a',
			'Notes (2)': 'b',
			'Notes (3)': 'c',
			'@schema (2)': 'd',
			'Second code': 'SEED2',
		})
		expect(secret.additionalFields['@schema']).toEqual({
			'Second code': { type: 'string', hidden: true },
		})
	})

	it('tags map to the additional field Tags', async () => {
		expect((await mapped(SMTP_RELAY)).secret.additionalFields[TAGS_FIELD]).toBe(
			'mail, infra',
		)
		expect(
			(await mapped(CANARY)).secret.additionalFields[TAGS_FIELD],
		).toBeUndefined()
	})

	it('attachments map to encrypted attachments under their own names and bytes', async () => {
		const result = await mapped(GITHUB_ADMIN)
		const want = expected.items[GITHUB_ADMIN].attachments[0]
		expect(result.attachments).toHaveLength(1)
		expect(result.attachments[0].name).toBe('recovery-codes.txt')
		expect(result.attachments[0].passworkId).toBe(want.id)
		expect(result.attachments[0].bytes).toEqual(
			Uint8Array.from(atob(want.base64), (c) => c.charCodeAt(0)),
		)
	})

	it('the folder path below the vault maps to a folder path below the team folder', async () => {
		expect((await mapped(SMTP_RELAY)).folderPath).toBe('Mail/Relays')
		expect((await mapped(GITHUB_ADMIN)).folderPath).toBe('')
		expect(folderPath('6b0000000000000000000001', folders)).toBe('Mail')
		expect(folderPath('unknown', folders)).toBe('')
		const loop = [
			{ id: 'a', parentId: 'b', name: 'A' },
			{ id: 'b', parentId: 'a', name: 'B/C' },
		]
		expect(folderPath('a', loop)).toBe('B-C/A')
	})
})

describe('fingerprint (REQ-PWS-007)', () => {
	it('is stable for an unchanged item, also across key order and ignored fields', async () => {
		const item = synthetic(`items/${SMTP_RELAY}.json`)
		const first = await fingerprintItem(item)
		expect(first).toMatch(/^[0-9a-f]{64}$/)
		expect(await fingerprintItem(synthetic(`items/${SMTP_RELAY}.json`))).toBe(
			first,
		)

		const reordered = Object.fromEntries(Object.entries(item).reverse())
		expect(await fingerprintItem(reordered)).toBe(first)
		expect(await fingerprintItem({ ...item, isFavorite: true, color: 3 })).toBe(
			first,
		)

		const fromBatch = synthetic('batch.json').responses.find(
			(response) => response.body.id === SMTP_RELAY,
		).body
		expect(await fingerprintItem(fromBatch)).toBe(first)
	})

	it.each([
		[
			'passwordEncrypted',
			(item) => ({
				...item,
				passwordEncrypted: synthetic(`items/${CANARY}.json`)
					.passwordEncrypted,
			}),
		],
		['name', (item) => ({ ...item, name: 'SMTP relay 2' })],
		['folderId', (item) => ({ ...item, folderId: null })],
		['tags', (item) => ({ ...item, tags: ['mail'] })],
		['customs', (item) => ({ ...item, customs: item.customs.slice(1) })],
		['attachments', (item) => ({ ...item, attachments: [] })],
	])('changes when %s changes', async (_field, change) => {
		const item = synthetic(`items/${SMTP_RELAY}.json`)
		expect(await fingerprintItem(change(item))).not.toBe(
			await fingerprintItem(item),
		)
	})

	it('holds no plaintext name', async () => {
		const fingerprint = await fingerprintItem(synthetic(`items/${CANARY}.json`))
		expect(fingerprint).not.toContain('pw-canary-7f3a')
	})
})
