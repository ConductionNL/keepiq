/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A login's seed reaches a recipient's copy: the share path encrypts it for
 * Bob's key with the rest of the value, and Bob's copy computes the same live
 * code as the owner's login. Real RSA-OAEP and real RFC 6238, no mocks.
 *
 * @spec openspec/specs/login-one-time-codes/spec.md#scenario-a-shared-login-gets-its-seed-on-the-copy
 */

import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import {
	generateKeyPair,
	importPrivateKey,
	rsaDecrypt,
} from '../../src/crypto/rsa.js'
import { copyCiphertext, recipientFields } from '../../src/services/recipientCopy.js'
import { useShareStore } from '../../src/store/modules/share.js'
import { generateTotp, parseOtpauth } from '../../src/totp/totp.js'

const SEED =
	'otpauth://totp/Supplier%20portal:alice?secret=JBSWY3DPEHPK3PXP&issuer=Supplier%20portal'

/**
 * A fresh RSA pair: Bob's public key as PEM and his private decrypt key.
 *
 * @return {Promise<{publicKeyPem: string, decryptKey: CryptoKey}>}
 */
async function bobsKeys() {
	const pair = await generateKeyPair()
	const pkcs8 = await crypto.subtle.exportKey('pkcs8', pair.privateKey)
	const pem =
		'-----BEGIN PRIVATE KEY-----\n'
		+ btoa(String.fromCharCode(...new Uint8Array(pkcs8)))
			.match(/.{1,64}/g)
			.join('\n')
		+ '\n-----END PRIVATE KEY-----'
	return {
		publicKeyPem: pair.publicKeyPem,
		decryptKey: await importPrivateKey(pem),
	}
}

describe('a shared login gets its seed on the copy', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
	})

	it("encrypts the seed for Bob, and Bob's copy shows the owner's live code", async () => {
		const bob = await bobsKeys()
		const owners = { key: 'p4ss', login: 'alice', totp: SEED, passkeys: '' }

		const blob = await useShareStore().encryptForRecipient(
			recipientFields(owners),
			bob.publicKeyPem,
		)
		const row = copyCiphertext(blob)

		expect(row.encryptedTotp).toEqual(expect.any(String))
		expect(row.encryptedTotp).not.toContain('JBSWY3DPEHPK3PXP')
		expect(row.encryptedPasskeys).toBeNull()

		const bobsSeed = await rsaDecrypt(row.encryptedTotp, bob.decryptKey)
		expect(bobsSeed).toBe(SEED)

		const now = Date.UTC(2026, 11, 27, 9, 30, 12)
		const ownersCode = await generateTotp(parseOtpauth(SEED), now)
		const bobsCode = await generateTotp(parseOtpauth(bobsSeed), now)
		expect(bobsCode).toMatch(/^\d{6}$/)
		expect(bobsCode).toBe(ownersCode)
	}, 30000)
})
