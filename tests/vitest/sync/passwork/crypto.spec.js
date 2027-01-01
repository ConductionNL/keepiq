/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The Passwork key chain against ciphertext this code did not make.
 *
 * Two fixture sets, neither written by keepiq's JS:
 *  - `upstream/`: responses Passwork recorded, from passwork-python's own tests
 *    (MIT), with the master key and values passwork-python asserts.
 *  - `synthetic/`: a test vault encrypted by passwork-python's crypto module
 *    and read back by passwork-python's client (generate-synthetic.py).
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-004
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-006
 */

import { describe, expect, it } from 'vitest'
import {
	attachmentHash,
	base32Decode,
	decryptAesText,
	decryptAttachment,
	decryptItem,
	deriveMasterKey,
	masterKeyHash,
	openItemKey,
	openPrivateKey,
	openVaultKey,
	parseMasterKeyOptions,
	PassworkCryptoError,
} from '../../../../src/sync/passwork/crypto.js'
import { synthetic, upstream } from './fixtures.js'

const UPSTREAM_MASTER_KEY =
	'/SzdXs1hNVP1H1+8m7AGrcVpbN2AaBV/cEdWYtF7TQwfizY+K1ukUNX6j6rNHvLG0v/wCICkDXSd6yQiD0ou9w=='

const expected = synthetic('expected.json')
const SMTP_RELAY = '6c0000000000000000000001'
const GITHUB_ADMIN = '6c0000000000000000000002'
const BROKEN = '6c0000000000000000000003'
const CANARY = '6c0000000000000000000004'
const LEGACY = '6c0000000000000000000005'

/**
 * Decode base64 to bytes.
 *
 * @param {string} text Base64.
 * @return {Uint8Array} Bytes.
 */
function bytesOf(text) {
	return Uint8Array.from(atob(text), (char) => char.charCodeAt(0))
}

describe('Passwork primitives', () => {
	it('parses master key options and refuses anything else', () => {
		expect(parseMasterKeyOptions('pbkdf:sha256:300000:64:abc:def')).toEqual({
			digest: 'sha256',
			iterations: 300000,
			bytes: 64,
			salt: 'abc:def',
		})
		for (const bad of [
			'',
			'scrypt:sha256:1:1:s',
			'pbkdf:md4:1:1:s',
			'pbkdf:sha256:x:64:s',
			'pbkdf:sha256:1:64',
		]) {
			expect(() => parseMasterKeyOptions(bad)).toThrow(PassworkCryptoError)
		}
	})

	it('decodes Passwork base32 with its own alphabet and aliases', () => {
		// "hi" -> 0x68 0x69 -> 01101 00001 10100 1(0000) with the Passwork alphabet.
		expect(new TextDecoder().decode(base32Decode('d1mg'))).toBe('hi')
		// o, i, l and s are aliases for 0, 1, 1 and 5; unknown characters are skipped.
		expect(base32Decode('D1MG')).toEqual(base32Decode('d1mg'))
		expect(base32Decode('d-1 m_g')).toEqual(base32Decode('d1mg'))
		expect(base32Decode('oils')).toEqual(base32Decode('0115'))
	})

	it('hashes attachments the way Passwork does, bytes above 0x7f as two UTF-8 bytes', async () => {
		const all = Uint8Array.from({ length: 256 }, (_, i) => i)
		const relay = expected.items[SMTP_RELAY].attachments[0]
		expect(await attachmentHash(all)).toBe(relay.hash)
		const plain = new TextEncoder().encode('abc')
		const sha = await crypto.subtle.digest('SHA-256', plain)
		expect(await attachmentHash(plain)).toBe(Buffer.from(sha).toString('hex'))
	})
})

describe('recorded Passwork responses (passwork-python mock_data)', () => {
	it('opens the PKCS#1 private key, the vault key, the item and its customs', async () => {
		const keys = upstream('user_keys_response.json')
		const privateKey = await openPrivateKey(
			keys.keys.privateEncrypted,
			UPSTREAM_MASTER_KEY,
		)
		expect(privateKey.pem).toMatch(/^-----BEGIN RSA PRIVATE KEY-----/)

		const vault = upstream('encrypted_vault_response.json')
		expect(await openVaultKey(vault.masterKeyEncrypted, privateKey)).toBe(
			'NhlTuNz2O4Qt!Y!y@hGRoWFNiPyPZBwncheCT7Es3i!EXur5DP8fRmib7tit1ruTUlw3zjO7d0zEid5AmVjdpoWxsu6H39Jx4rrM',
		)

		const item = upstream('encrypted_item_response.json')
		const decrypted = await decryptItem(item, privateKey)
		expect(decrypted.password).toBe('kzwugR]VH-9KF0:~d8h%')
		expect(decrypted.customs).toEqual([
			{ name: 'Custom name', type: 'text', value: 'custom-login' },
			{
				name: 'Custom password',
				type: 'password',
				value: 'lANeOlEzJ9f2isl$60=q',
			},
			{
				name: 'Custom TOTP',
				type: 'totp',
				value: 'RNYGXTPKMNW53KSCMLCMMYQ3Z6',
			},
		])
	})

	it('reads an item from a vault without encryption as base64', async () => {
		const decrypted = await decryptItem(upstream('item_response.json'), null)
		expect(decrypted.itemKey).toBe('')
		expect(decrypted.password).toBe('kzwugR]VH-9KF0:~d8h%')
		expect(decrypted.customs[2]).toEqual({
			name: 'Custom TOTP',
			type: 'totp',
			value: 'RNYGXTPKMNW53KSCMLCMMYQ3Z6',
		})
	})
})

describe('synthetic test vault (made and read back by passwork-python)', () => {
	it('derives the master key and its hash from the test master password', async () => {
		const options = synthetic('master-key-options.json').masterKeyOptions
		const masterKey = await deriveMasterKey(expected.masterPassword, options)
		expect(masterKey).toBe(expected.masterKey)
		const hash = await masterKeyHash(masterKey)
		expect(hash).toMatch(/^[0-9a-f]{64}$/)
		expect(hash).toBe(
			Buffer.from(
				await crypto.subtle.digest(
					'SHA-256',
					new TextEncoder().encode(masterKey),
				),
			).toString('hex'),
		)
	})

	it('stops at the key step on a wrong master password', async () => {
		const options = synthetic('master-key-options.json').masterKeyOptions
		const wrongKey = await deriveMasterKey('not-the-master-password', options)
		const keys = synthetic('users-keys.json')
		await expect(
			openPrivateKey(keys.keys.privateEncrypted, wrongKey),
		).rejects.toMatchObject({
			name: 'PassworkCryptoError',
			code: 'wrong-master-password',
		})
	})

	it.each([
		['users-keys.json', 'RSA PRIVATE KEY'],
		['users-keys-pkcs8.json', 'PRIVATE KEY'],
	])(
		'opens both vault keys with %s, OAEP and PKCS#1 v1.5',
		async (file, label) => {
			const privateKey = await openPrivateKey(
				synthetic(file).keys.privateEncrypted,
				expected.masterKey,
			)
			expect(privateKey.pem.startsWith(`-----BEGIN ${label}-----`)).toBe(true)
			for (const vault of synthetic('vaults.json')) {
				expect(
					await openVaultKey(vault.masterKeyEncrypted, privateKey),
				).toBe(expected.vaultKeys[vault.id])
			}
		},
	)

	it('decrypts every item to its known values', async () => {
		const privateKey = await openPrivateKey(
			synthetic('users-keys.json').keys.privateEncrypted,
			expected.masterKey,
		)
		for (const [id, want] of Object.entries(expected.items)) {
			const item = synthetic(`items/${id}.json`)
			const decrypted = await decryptItem(item, privateKey)
			expect(item.name).toBe(want.name)
			expect(decrypted.itemKey).toBe(want.itemKey)
			expect(decrypted.password).toBe(want.password)
			expect(decrypted.customs).toEqual(want.customs)
		}
	})

	it('yields SMTP relay with key T3st!pass (REQ-PWS-004 scenario)', async () => {
		const privateKey = await openPrivateKey(
			synthetic('users-keys.json').keys.privateEncrypted,
			expected.masterKey,
		)
		const item = synthetic(`items/${SMTP_RELAY}.json`)
		const decrypted = await decryptItem(item, privateKey)
		expect(item.name).toBe('SMTP relay')
		expect(decrypted.password).toBe('T3st!pass')
		const attachment = await decryptAttachment(
			synthetic(`attachments/${SMTP_RELAY}/${item.attachments[0].id}.json`),
			decrypted.itemKey,
		)
		expect(attachment.name).toBe('relay-cert.der')
		expect(attachment.bytes).toEqual(
			Uint8Array.from({ length: 256 }, (_, i) => i),
		)
	})

	it('opens the item in the PKCS#1 v1.5 vault and the canary item', async () => {
		const privateKey = await openPrivateKey(
			synthetic('users-keys.json').keys.privateEncrypted,
			expected.masterKey,
		)
		expect(
			(await decryptItem(synthetic(`items/${LEGACY}.json`), privateKey))
				.password,
		).toBe('L3gacy-r0uter')
		expect(
			(await decryptItem(synthetic(`items/${CANARY}.json`), privateKey))
				.password,
		).toBe('canary-pass-7f3a')
	})

	it('decrypts the TOTP attachment item, and refuses the broken attachment hash', async () => {
		const privateKey = await openPrivateKey(
			synthetic('users-keys.json').keys.privateEncrypted,
			expected.masterKey,
		)
		const github = await openItemKey(
			synthetic(`items/${GITHUB_ADMIN}.json`),
			privateKey,
		)
		const codes = expected.items[GITHUB_ADMIN].attachments[0]
		const opened = await decryptAttachment(
			synthetic(`attachments/${GITHUB_ADMIN}/${codes.id}.json`),
			github,
		)
		expect(opened.name).toBe('recovery-codes.txt')
		expect(opened.bytes).toEqual(bytesOf(codes.base64))

		const brokenKey = await openItemKey(
			synthetic(`items/${BROKEN}.json`),
			privateKey,
		)
		const tampered = expected.items[BROKEN].attachments[0]
		await expect(
			decryptAttachment(
				synthetic(`attachments/${BROKEN}/${tampered.id}.json`),
				brokenKey,
			),
		).rejects.toMatchObject({ code: 'attachment-hash' })
	})

	it('refuses a value opened with the wrong item key', async () => {
		const item = synthetic(`items/${SMTP_RELAY}.json`)
		await expect(
			decryptAesText(item.passwordEncrypted, 'not-the-item-key'),
		).rejects.toBeInstanceOf(PassworkCryptoError)
	})
})
