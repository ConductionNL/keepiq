/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The browser seal of a handover item opens with the same additional data
 * and the shape HandoverSealer::open() expects, and with nothing else.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-note-never-carries-a-secret-req-pho-011
 */

import { describe, expect, it } from 'vitest'
import {
	additionalData,
	MAX_PAYLOAD_BYTES,
	newItemId,
	noteContainsSecret,
	payloadBytes,
	PayloadTooLargeError,
	sealFields,
} from '../../../src/handover/seal.js'
import { fromBase64 } from '../../../src/send/sendCrypto.js'

const CLIENT = '0b6f8f53-2f4b-4f5e-9d1c-2f1d9a1e7c11'

/**
 * Open a sealed item the way HandoverSealer::open() does: raw key, 12-byte
 * nonce, ciphertext with its tag, the item's additional data.
 *
 * @param {{ciphertext: string, nonce: string, key: string}} sealed The seal.
 * @param {string} itemId The item id.
 * @param {string} clientId The client id.
 * @return {Promise<object>} The parsed payload.
 */
async function open(sealed, itemId, clientId) {
	const key = await crypto.subtle.importKey(
		'raw',
		fromBase64(sealed.key),
		'AES-GCM',
		false,
		['decrypt'],
	)
	const plain = await crypto.subtle.decrypt(
		{
			name: 'AES-GCM',
			iv: fromBase64(sealed.nonce),
			additionalData: new TextEncoder().encode(
				additionalData(itemId, clientId),
			),
		},
		key,
		fromBase64(sealed.ciphertext),
	)
	return JSON.parse(new TextDecoder().decode(plain))
}

describe('sealFields', () => {
	const fields = [
		{ label: 'API key', value: 'sk-live-0123456789abcdef' },
		{ label: 'URL', value: 'https://zuiddrecht.conduction.cloud/api' },
	]

	it('round-trips with the same item and client', async () => {
		const itemId = newItemId()
		const sealed = await sealFields(fields, itemId, CLIENT)
		expect(await open(sealed, itemId, CLIENT)).toEqual({ fields })
	})

	it('uses a 256-bit key, a 96-bit nonce and appends the 16-byte tag', async () => {
		const itemId = newItemId()
		const sealed = await sealFields(fields, itemId, CLIENT)
		expect(fromBase64(sealed.key)).toHaveLength(32)
		expect(fromBase64(sealed.nonce)).toHaveLength(12)
		expect(fromBase64(sealed.ciphertext).length).toBe(
			payloadBytes(fields).length + 16,
		)
	})

	it('makes item ids as uuid v4, as the server checks them', () => {
		expect(newItemId()).toMatch(
			/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/,
		)
	})

	it('binds the additional data in the server format', () => {
		expect(additionalData('item-1', 'client-1')).toBe(
			'keepiq-handover-v1|item-1|client-1',
		)
	})

	it('does not open for another item id', async () => {
		const itemId = newItemId()
		const sealed = await sealFields(fields, itemId, CLIENT)
		await expect(open(sealed, newItemId(), CLIENT)).rejects.toThrow()
	})

	it('does not open for another client', async () => {
		const itemId = newItemId()
		const sealed = await sealFields(fields, itemId, CLIENT)
		await expect(open(sealed, itemId, 'another-client')).rejects.toThrow()
	})

	it('uses a fresh key and nonce every time', async () => {
		const itemId = newItemId()
		const a = await sealFields(fields, itemId, CLIENT)
		const b = await sealFields(fields, itemId, CLIENT)
		expect(a.key).not.toBe(b.key)
		expect(a.nonce).not.toBe(b.nonce)
	})

	it('accepts a payload of exactly 16 KiB and refuses one byte more', async () => {
		const overhead = payloadBytes([{ label: 'k', value: '' }]).length
		const exact = [
			{ label: 'k', value: 'x'.repeat(MAX_PAYLOAD_BYTES - overhead) },
		]
		expect(payloadBytes(exact).length).toBe(MAX_PAYLOAD_BYTES)
		await expect(sealFields(exact, newItemId(), CLIENT)).resolves.toHaveProperty(
			'ciphertext',
		)

		const over = [
			{ label: 'k', value: 'x'.repeat(MAX_PAYLOAD_BYTES - overhead + 1) },
		]
		await expect(sealFields(over, newItemId(), CLIENT)).rejects.toBeInstanceOf(
			PayloadTooLargeError,
		)
	})

	it('counts the limit in UTF-8 bytes, not characters', async () => {
		const overhead = payloadBytes([{ label: 'k', value: '' }]).length
		const chars = Math.ceil((MAX_PAYLOAD_BYTES - overhead) / 2) + 1
		await expect(
			sealFields(
				[{ label: 'k', value: 'é'.repeat(chars) }],
				newItemId(),
				CLIENT,
			),
		).rejects.toMatchObject({ code: 'size' })
	})
})

describe('noteContainsSecret', () => {
	const values = ['Tr0ub4dor&3', 'abc', '']

	it('refuses a note that contains a value', () => {
		expect(
			noteContainsSecret(
				'Het wachtwoord is Tr0ub4dor&3, bewaar het goed.',
				values,
			),
		).toBe(true)
	})

	it('ignores surrounding whitespace of the value', () => {
		expect(noteContainsSecret('key: Tr0ub4dor&3', ['  Tr0ub4dor&3\n'])).toBe(
			true,
		)
	})

	it('accepts a note without a value', () => {
		expect(
			noteContainsSecret(
				'De API-sleutel is voor de koppeling met het zaaksysteem.',
				values,
			),
		).toBe(false)
	})

	it('skips values shorter than four characters', () => {
		expect(noteContainsSecret('abc is in this note', values)).toBe(false)
	})

	it('is case-sensitive and does not match fragments', () => {
		expect(noteContainsSecret('tr0ub4dor&3', values)).toBe(false)
		expect(noteContainsSecret('Tr0ub4dor', values)).toBe(false)
	})

	it('accepts an empty note', () => {
		expect(noteContainsSecret('', values)).toBe(false)
		expect(noteContainsSecret(null, values)).toBe(false)
	})
})
