/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Passwork 7 key chain, opened in the browser (passwork-sync design D1, D8).
 *
 * Follows passwork-python (MIT, passwork-europe/passwork-python) step by step:
 *
 *  1. PBKDF2 over the master password gives the master key, base64 text.
 *  2. `X-Master-Key-Hash` is the SHA-256 hex of that text.
 *  3. `privateEncrypted` is OpenSSL-style AES-256-CBC (`EVP_BytesToKey`, MD5)
 *     under the master key, written as Passwork base32 of base64 of
 *     `Salted__` + salt + ciphertext. Inside is a PEM RSA private key.
 *  4. A vault's `masterKeyEncrypted` is RSA-OAEP-SHA256, falling back to
 *     PKCS#1 v1.5, base64. Inside is the vault key, text.
 *  5. An item's `keyEncrypted` opens with the vault key; the item key opens
 *     the password, each custom field and each attachment key, all with the
 *     same AES format. An attachment's data opens to base64 of its bytes and
 *     is checked against `hash`.
 *
 * Web Crypto does everything except MD5 (`spark-md5`) and RSA PKCS#1 v1.5
 * decryption (`node-forge`, loaded only when a vault key needs it). Plaintext
 * stays in memory; nothing here writes anywhere.
 */

import SparkMD5 from 'spark-md5'
import { fromBase64, toBase64 } from '../../crypto/base64.js'

const BASE32_ALPHABET = '0123456789abcdefghjkmnpqrtuvwxyz'
const BASE32_ALIASES = { o: 0, i: 1, l: 1, s: 5 }
const BASE32_LOOKUP = (() => {
	const lookup = {}
	for (let i = 0; i < BASE32_ALPHABET.length; i++) {
		lookup[BASE32_ALPHABET[i]] = i
	}
	return { ...lookup, ...BASE32_ALIASES }
})()

const SALTED = 'Salted__'
const PBKDF2_DIGESTS = {
	sha256: 'SHA-256',
	sha384: 'SHA-384',
	sha512: 'SHA-512',
	sha1: 'SHA-1',
}
const RSA_ENCRYPTION_OID = [
	0x06, 0x09, 0x2a, 0x86, 0x48, 0x86, 0xf7, 0x0d, 0x01, 0x01, 0x01,
]

const encoder = new TextEncoder()
const strictDecoder = new TextDecoder('utf-8', { fatal: true })

/**
 * A step of the Passwork key chain that did not open.
 *
 * `code` names the step: `wrong-master-password`, `vault-key`, `item-key`,
 * `decrypt`, `attachment-hash` or `bad-format`.
 */
export class PassworkCryptoError extends Error {
	/**
	 * @param {string} code The failed step.
	 * @param {string} message What went wrong, without any secret value.
	 */
	constructor(code, message) {
		super(message)
		this.name = 'PassworkCryptoError'
		this.code = code
	}
}

/**
 * Decode Passwork's base32 (its own alphabet, with aliases) into text.
 *
 * Characters outside the alphabet are skipped, as in passwork-python.
 *
 * @param {string} input The base32 text.
 * @return {Uint8Array} The decoded bytes.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-004
 */
export function base32Decode(input) {
	const out = []
	let buffer = 0
	let bits = 0
	for (const char of String(input).toLowerCase()) {
		const value = BASE32_LOOKUP[char]
		if (value === undefined) {
			continue
		}
		buffer = ((buffer << 5) | value) & 0x1fff
		bits += 5
		if (bits >= 8) {
			out.push((buffer >> (bits - 8)) & 0xff)
			bits -= 8
		}
	}
	return Uint8Array.from(out)
}

/**
 * Parse `masterKeyOptions`, `pbkdf:<digest>:<iterations>:<bytes>:<salt>`.
 *
 * @param {string} options The options string from `GET /api/v1/users/master-key/options`.
 * @return {{digest: string, iterations: number, bytes: number, salt: string}} The parsed options.
 * @throws {PassworkCryptoError} When the string is not in that form.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-004
 */
export function parseMasterKeyOptions(options) {
	const parts = String(options ?? '').split(':')
	const iterations = Number(parts[2])
	const bytes = Number(parts[3])
	const digest = (parts[1] || '').toLowerCase()
	if (
		parts.length < 5
		|| parts[0] !== 'pbkdf'
		|| PBKDF2_DIGESTS[digest] === undefined
		|| !Number.isInteger(iterations)
		|| iterations < 1
		|| !Number.isInteger(bytes)
		|| bytes < 1
	) {
		throw new PassworkCryptoError(
			'bad-format',
			'Unexpected Passwork master key options',
		)
	}
	return { digest, iterations, bytes, salt: parts.slice(4).join(':') }
}

/**
 * Derive the Passwork master key: PBKDF2 over the master password, base64.
 *
 * @param {string} masterPassword The Passwork master password.
 * @param {string} options The `masterKeyOptions` string.
 * @return {Promise<string>} The master key as base64 text.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-004
 */
export async function deriveMasterKey(masterPassword, options) {
	const { digest, iterations, bytes, salt } = parseMasterKeyOptions(options)
	const base = await crypto.subtle.importKey(
		'raw',
		encoder.encode(String(masterPassword)),
		'PBKDF2',
		false,
		['deriveBits'],
	)
	const bits = await crypto.subtle.deriveBits(
		{
			name: 'PBKDF2',
			hash: PBKDF2_DIGESTS[digest],
			salt: encoder.encode(salt),
			iterations,
		},
		base,
		bytes * 8,
	)
	return toBase64(new Uint8Array(bits))
}

/**
 * The `X-Master-Key-Hash` value: SHA-256 hex of the master key text.
 *
 * @param {string} masterKey The master key (base64 text).
 * @return {Promise<string>} Lower-case hex.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-004
 */
export async function masterKeyHash(masterKey) {
	return toHex(
		await crypto.subtle.digest('SHA-256', encoder.encode(String(masterKey))),
	)
}

/**
 * OpenSSL `EVP_BytesToKey` with MD5, one round: a 32-byte key and 16-byte IV.
 *
 * @param {Uint8Array} passphrase The passphrase bytes.
 * @param {Uint8Array} salt The 8-byte salt.
 * @return {{key: Uint8Array, iv: Uint8Array}} The AES key and IV.
 */
function evpBytesToKey(passphrase, salt) {
	const out = new Uint8Array(48)
	let filled = 0
	let previous = new Uint8Array(0)
	while (filled < out.length) {
		const md5 = new SparkMD5.ArrayBuffer()
		md5.append(concat(previous, passphrase, salt).buffer)
		previous = binaryToBytes(md5.end(true))
		out.set(previous.subarray(0, out.length - filled), filled)
		filled += previous.length
	}
	return { key: out.slice(0, 32), iv: out.slice(32, 48) }
}

/**
 * Open a Passwork AES value: base32 of base64 of `Salted__` + salt + ciphertext.
 *
 * @param {string} encrypted The base32 text.
 * @param {string} passphrase The key text (master key, vault key or item key).
 * @return {Promise<Uint8Array>} The plaintext bytes.
 * @throws {PassworkCryptoError} `decrypt` when it does not open.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-004
 */
export async function decryptAes(encrypted, passphrase) {
	let raw
	try {
		raw = fromBase64(bytesToBinary(base32Decode(encrypted)))
	} catch {
		throw new PassworkCryptoError(
			'bad-format',
			'Passwork value is not base32 of base64',
		)
	}
	if (raw.length < 32 || bytesToBinary(raw.subarray(0, 8)) !== SALTED) {
		throw new PassworkCryptoError(
			'bad-format',
			'Passwork value has no OpenSSL salt header',
		)
	}
	const { key, iv } = evpBytesToKey(
		encoder.encode(String(passphrase)),
		raw.subarray(8, 16),
	)
	try {
		const aesKey = await crypto.subtle.importKey('raw', key, 'AES-CBC', false, [
			'decrypt',
		])
		const plain = await crypto.subtle.decrypt(
			{ name: 'AES-CBC', iv },
			aesKey,
			raw.subarray(16),
		)
		return new Uint8Array(plain)
	} catch {
		throw new PassworkCryptoError('decrypt', 'Passwork value did not decrypt')
	}
}

/**
 * Open a Passwork AES value that holds UTF-8 text.
 *
 * @param {string} encrypted The base32 text.
 * @param {string} passphrase The key text.
 * @return {Promise<string>} The text.
 * @throws {PassworkCryptoError} `decrypt` when it does not open or is not UTF-8.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-004
 */
export async function decryptAesText(encrypted, passphrase) {
	const bytes = await decryptAes(encrypted, passphrase)
	try {
		return strictDecoder.decode(bytes)
	} catch {
		throw new PassworkCryptoError('decrypt', 'Passwork value is not text')
	}
}

/**
 * Open the user's Passwork private key with the master key.
 *
 * Passwork stores PKCS#1 (`RSA PRIVATE KEY`) or PKCS#8 (`PRIVATE KEY`) PEM;
 * both are imported for RSA-OAEP-SHA256.
 *
 * @param {string} privateEncrypted `keys.privateEncrypted` from `GET /api/v1/users/keys`.
 * @param {string} masterKey The master key.
 * @return {Promise<{pem: string, oaepKey: CryptoKey}>} The opened key.
 * @throws {PassworkCryptoError} `wrong-master-password` when it does not open.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-004
 */
export async function openPrivateKey(privateEncrypted, masterKey) {
	let pem
	try {
		pem = await decryptAesText(privateEncrypted, masterKey)
	} catch {
		throw new PassworkCryptoError(
			'wrong-master-password',
			'The Passwork master password did not open the account',
		)
	}
	const match =
		/-----BEGIN (RSA PRIVATE KEY|PRIVATE KEY)-----([\s\S]+?)-----END \1-----/.exec(
			pem,
		)
	if (match === null) {
		throw new PassworkCryptoError(
			'wrong-master-password',
			'The Passwork master password did not open the account',
		)
	}
	const der = fromBase64(match[2].replace(/\s/g, ''))
	const pkcs8 = match[1] === 'RSA PRIVATE KEY' ? pkcs1ToPkcs8(der) : der
	const oaepKey = await crypto.subtle.importKey(
		'pkcs8',
		pkcs8,
		{ name: 'RSA-OAEP', hash: 'SHA-256' },
		false,
		['decrypt'],
	)
	return { pem, oaepKey }
}

/**
 * Open a vault key: RSA-OAEP-SHA256, falling back to PKCS#1 v1.5.
 *
 * @param {string} masterKeyEncrypted The vault's (or item's `vaultMasterKeyEncrypted`) base64 value.
 * @param {{pem: string, oaepKey: CryptoKey}} privateKey The opened private key.
 * @return {Promise<string>} The vault key text.
 * @throws {PassworkCryptoError} `vault-key` when neither padding opens it.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-004
 */
export async function openVaultKey(masterKeyEncrypted, privateKey) {
	let wrapped
	try {
		wrapped = fromBase64(String(masterKeyEncrypted))
	} catch {
		throw new PassworkCryptoError('bad-format', 'Vault key is not base64')
	}
	try {
		const plain = await crypto.subtle.decrypt(
			{ name: 'RSA-OAEP' },
			privateKey.oaepKey,
			wrapped,
		)
		return strictDecoder.decode(plain)
	} catch {
		// Older Passwork keys use PKCS#1 v1.5, which Web Crypto cannot decrypt.
	}
	try {
		const { default: forge } = await import('node-forge')
		const key = forge.pki.privateKeyFromPem(privateKey.pem)
		const plain = key.decrypt(bytesToBinary(wrapped), 'RSAES-PKCS1-V1_5')
		return strictDecoder.decode(binaryToBytes(plain))
	} catch {
		throw new PassworkCryptoError('vault-key', 'The vault key did not open')
	}
}

/**
 * Work out an item's key, as passwork-python's `get_encryption_key`.
 *
 * An item in a vault without encryption has no key (empty string); an item
 * without `keyEncrypted` in an encrypted vault uses the vault key itself.
 *
 * @param {object} item The Passwork item (`vaultMasterKeyEncrypted`, `keyEncrypted`).
 * @param {{pem: string, oaepKey: CryptoKey}|null} privateKey The opened private key.
 * @return {Promise<string>} The item key, or '' for an unencrypted vault.
 * @throws {PassworkCryptoError} `vault-key` or `item-key` when a step does not open.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-004
 */
export async function openItemKey(item, privateKey) {
	if (!item.vaultMasterKeyEncrypted) {
		return ''
	}
	const vaultKey = await openVaultKey(item.vaultMasterKeyEncrypted, privateKey)
	if (!item.keyEncrypted) {
		return vaultKey
	}
	try {
		return await decryptAesText(item.keyEncrypted, vaultKey)
	} catch {
		throw new PassworkCryptoError('item-key', 'The item key did not open')
	}
}

/**
 * Open one item value with the item key, or read it as base64 when the
 * vault has no encryption.
 *
 * @param {string} value The encrypted value.
 * @param {string} itemKey The item key, '' for none.
 * @return {Promise<string>} The text.
 */
async function openValue(value, itemKey) {
	if (itemKey) {
		return decryptAesText(value, itemKey)
	}
	try {
		return strictDecoder.decode(fromBase64(String(value)))
	} catch {
		throw new PassworkCryptoError(
			'bad-format',
			'Passwork value is not base64 text',
		)
	}
}

/**
 * Decrypt an item's password and custom fields.
 *
 * @param {object} item The Passwork item from `GET /api/v1/items/{id}`.
 * @param {{pem: string, oaepKey: CryptoKey}|null} privateKey The opened private key.
 * @return {Promise<{itemKey: string, password: string, customs: Array<{name: string, type: string, value: string}>}>} The plaintext.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-004
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-006
 */
export async function decryptItem(item, privateKey) {
	const itemKey = await openItemKey(item, privateKey)
	const password = item.passwordEncrypted
		? await openValue(item.passwordEncrypted, itemKey)
		: ''
	const customs = []
	for (const custom of item.customs || []) {
		customs.push({
			name: await openValue(custom.name, itemKey),
			type: await openValue(custom.type, itemKey),
			value: await openValue(custom.value, itemKey),
		})
	}
	return { itemKey, password, customs }
}

/**
 * Passwork's attachment hash: SHA-256 hex over the bytes read as Latin-1
 * characters and written back as UTF-8, so bytes above 0x7f count twice.
 *
 * @param {Uint8Array} bytes The attachment bytes.
 * @return {Promise<string>} Lower-case hex.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-006
 */
export async function attachmentHash(bytes) {
	const widened = []
	for (const byte of bytes) {
		if (byte < 0x80) {
			widened.push(byte)
		} else {
			widened.push(0xc0 | (byte >> 6), 0x80 | (byte & 0x3f))
		}
	}
	return toHex(await crypto.subtle.digest('SHA-256', Uint8Array.from(widened)))
}

/**
 * Decrypt an attachment from `GET /api/v1/items/{id}/attachment/{attachmentId}`
 * and check it against its hash.
 *
 * @param {object} attachment The attachment (`name`, `encryptedKey`, `encryptedData`, `hash`).
 * @param {string} itemKey The item key, '' for an unencrypted vault.
 * @return {Promise<{name: string, bytes: Uint8Array}>} The file name and bytes.
 * @throws {PassworkCryptoError} `attachment-hash` when the bytes do not match, `decrypt` when they do not open.
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-006
 */
export async function decryptAttachment(attachment, itemKey) {
	let bytes
	try {
		if (itemKey) {
			const key = await decryptAesText(attachment.encryptedKey, itemKey)
			bytes = fromBase64(
				bytesToBinary(await decryptAes(attachment.encryptedData, key)),
			)
		} else {
			bytes = fromBase64(atob(String(attachment.encryptedData)))
		}
	} catch (error) {
		if (error instanceof PassworkCryptoError) {
			throw error
		}
		throw new PassworkCryptoError('decrypt', 'The attachment did not decrypt')
	}
	if (
		(await attachmentHash(bytes)) !== String(attachment.hash ?? '').toLowerCase()
	) {
		throw new PassworkCryptoError(
			'attachment-hash',
			'The attachment does not match its hash',
		)
	}
	return { name: String(attachment.name ?? ''), bytes }
}

/**
 * Wrap a PKCS#1 RSAPrivateKey in a PKCS#8 PrivateKeyInfo, which Web Crypto imports.
 *
 * @param {Uint8Array} pkcs1 The PKCS#1 DER.
 * @return {Uint8Array} The PKCS#8 DER.
 */
function pkcs1ToPkcs8(pkcs1) {
	const version = Uint8Array.from([0x02, 0x01, 0x00])
	const algorithm = derElement(
		0x30,
		concat(Uint8Array.from(RSA_ENCRYPTION_OID), Uint8Array.from([0x05, 0x00])),
	)
	return derElement(0x30, concat(version, algorithm, derElement(0x04, pkcs1)))
}

/**
 * One DER element: tag, length, content.
 *
 * @param {number} tag The tag byte.
 * @param {Uint8Array} content The content.
 * @return {Uint8Array} The element.
 */
function derElement(tag, content) {
	let length
	if (content.length < 0x80) {
		length = [content.length]
	} else {
		const bytes = []
		for (let n = content.length; n > 0; n = Math.floor(n / 256)) {
			bytes.unshift(n & 0xff)
		}
		length = [0x80 | bytes.length, ...bytes]
	}
	return concat(Uint8Array.from([tag, ...length]), content)
}

/**
 * Join byte arrays.
 *
 * @param {...Uint8Array} parts The parts.
 * @return {Uint8Array} The joined bytes.
 */
function concat(...parts) {
	const out = new Uint8Array(parts.reduce((sum, part) => sum + part.length, 0))
	let offset = 0
	for (const part of parts) {
		out.set(part, offset)
		offset += part.length
	}
	return out
}

/**
 * Bytes to a binary string (one char per byte).
 *
 * @param {Uint8Array} bytes The bytes.
 * @return {string} The binary string.
 */
function bytesToBinary(bytes) {
	let out = ''
	for (let i = 0; i < bytes.length; i++) {
		out += String.fromCharCode(bytes[i])
	}
	return out
}

/**
 * A binary string (one char per byte) to bytes.
 *
 * @param {string} binary The binary string.
 * @return {Uint8Array} The bytes.
 */
function binaryToBytes(binary) {
	const out = new Uint8Array(binary.length)
	for (let i = 0; i < binary.length; i++) {
		out[i] = binary.charCodeAt(i) & 0xff
	}
	return out
}

/**
 * Bytes to lower-case hex.
 *
 * @param {ArrayBuffer} buffer The bytes.
 * @return {string} The hex.
 */
function toHex(buffer) {
	return Array.from(new Uint8Array(buffer), (byte) =>
		byte.toString(16).padStart(2, '0'),
	).join('')
}
