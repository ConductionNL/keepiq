/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A card and an identity secret through the secret store: the number, CVV,
 * PIN and BSN reach the server only inside the encrypted `key`, and no brand
 * or last-4 is sent beside it, so both can only be derived from the
 * decrypted number when the secret is opened.
 *
 * Crypto is mocked as ENC(<plaintext>): the shape of the request is under
 * test here.
 *
 * @spec openspec/specs/card-identity-items/spec.md#scenario-sensitive-fields-are-ciphertext-brand-and-last-4-are-derived
 */

import axios from '@nextcloud/axios'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('../../src/crypto/index.js', () => ({
	importPublicKey: vi.fn(async (pem) => `KEY(${pem})`),
	rsaEncrypt: vi.fn(async (value) => `ENC(${value})`),
	rsaDecrypt: vi.fn(async (value) =>
		String(value).replace(/^ENC\((.*)\)$/s, '$1'),
	),
}))

import {
	cardBrand,
	cardLast4,
	parsePayload,
	serializeCard,
	serializeIdentity,
} from '../../src/cardIdentity/cardIdentity.js'
import { useSecretStore } from '../../src/store/modules/secret.js'
import { useSessionStore } from '../../src/store/modules/session.js'

/**
 * The request body with its encrypted `key` taken out.
 *
 * @param {object} body The POSTed body.
 * @return {string} Everything else, as JSON.
 */
function besidesKey(body) {
	const { key, ...rest } = body
	expect(key).toMatch(/^ENC\(/)
	return JSON.stringify(rest)
}

describe('secret store: card and identity payloads', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
		const session = useSessionStore()
		session.certificate = 'PEM-OWN'
		session.cryptoKey = { fake: true }
	})

	it('sends the card number, CVV and PIN only inside the encrypted key, with no brand or last-4', async () => {
		const post = vi
			.spyOn(axios, 'post')
			.mockResolvedValue({ data: { id: 'card-1' } })
		const payload = serializeCard({
			number: '4111 1111 1111 1111',
			cvv: '737',
			pin: '4321',
			cardholder: 'A. Jansen',
			expiry: '12/30',
		})

		await useSecretStore().createSecret({
			name: 'Company card',
			typeId: 'type-card',
			key: payload,
		})

		const body = post.mock.calls[0][1]
		expect(body.key).toBe(`ENC(${payload})`)
		const rest = besidesKey(body)
		for (const plain of ['4111', '737', '4321', 'Visa', 'last4', 'brand']) {
			expect(rest).not.toContain(plain)
		}

		// Opened again, the brand and last-4 come from the decrypted number.
		const opened = parsePayload(body.key.replace(/^ENC\((.*)\)$/s, '$1'))
		expect(cardBrand(opened.number)).toBe('Visa')
		expect(cardLast4(opened.number)).toBe('1111')
	})

	it('sends the BSN only inside the encrypted key', async () => {
		const post = vi
			.spyOn(axios, 'post')
			.mockResolvedValue({ data: { id: 'id-1' } })
		const payload = serializeIdentity({
			bsn: '999990019',
			firstName: 'Anna',
		})

		await useSecretStore().createSecret({
			name: 'Passport',
			typeId: 'type-identity',
			key: payload,
		})

		const body = post.mock.calls[0][1]
		expect(body.key).toBe(`ENC(${payload})`)
		expect(besidesKey(body)).not.toContain('999990019')
	})
})
