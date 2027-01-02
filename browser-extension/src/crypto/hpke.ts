/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 *
 * HPKE base mode (RFC 9180) with DHKEM(X25519, HKDF-SHA256), HKDF-SHA256 and
 * AES-256-GCM, over WebCrypto. The same suite as the web app's
 * src/crypto/hpke.js, so a key the web app seals opens here.
 *
 * @spec openspec/specs/new-device-approval/spec.md#requirement-approval-seals-the-unlock-key-and-needs-proof-of-the-master-password
 */

type Bytes = Uint8Array<ArrayBuffer>

export const KEM_ID = 0x0020
export const KDF_ID = 0x0001
export const AEAD_ID = 0x0002

const NSECRET = 32
const NH = 32
const NK = 32
const NN = 12

function strToBytes(s: string): Bytes {
	return new TextEncoder().encode(s) as Bytes
}

function i2osp(n: number, len: number): Bytes {
	const out = new Uint8Array(len)
	let rest = n
	for (let i = len - 1; i >= 0; i--) {
		out[i] = rest & 0xff
		rest >>>= 8
	}
	return out
}

function concat(...chunks: Uint8Array[]): Bytes {
	const out = new Uint8Array(chunks.reduce((total, c) => total + c.length, 0))
	let off = 0
	for (const c of chunks) {
		out.set(c, off)
		off += c.length
	}
	return out
}

const HPKE_V1 = strToBytes('HPKE-v1')
const KEM_SUITE_ID = concat(strToBytes('KEM'), i2osp(KEM_ID, 2))
const HPKE_SUITE_ID = concat(strToBytes('HPKE'), i2osp(KEM_ID, 2), i2osp(KDF_ID, 2), i2osp(AEAD_ID, 2))

async function hmacSha256(key: Uint8Array, data: Uint8Array): Promise<Bytes> {
	// WebCrypto refuses an empty HMAC key; HMAC pads the key with zeros, so 32 zero bytes hash the same.
	const keyBytes = key.length === 0 ? new Uint8Array(NH) : key
	const k = await crypto.subtle.importKey('raw', keyBytes as Bytes, { name: 'HMAC', hash: 'SHA-256' }, false, ['sign'])
	return new Uint8Array(await crypto.subtle.sign('HMAC', k, data as Bytes))
}

interface Labeled {
	suite: Uint8Array
	label: string
}

async function expand(prk: Uint8Array, { info, length }: { info: Uint8Array; length: number }): Promise<Bytes> {
	if (length > NH) {
		throw new Error('hpke: expand length exceeds one block')
	}
	return (await hmacSha256(prk, concat(info, Uint8Array.of(1)))).slice(0, length)
}

function labeledExtract({ suite, label, salt }: Labeled & { salt: Uint8Array }, ikm: Uint8Array): Promise<Bytes> {
	return hmacSha256(salt, concat(HPKE_V1, suite, strToBytes(label), ikm))
}

function labeledExpand({ suite, label, length, prk }: Labeled & { length: number; prk: Uint8Array }, info: Uint8Array): Promise<Bytes> {
	return expand(prk, { info: concat(i2osp(length, 2), HPKE_V1, suite, strToBytes(label), info), length })
}

const EMPTY = new Uint8Array(0)

async function extractAndExpand(dh: Uint8Array, kemContext: Uint8Array): Promise<Bytes> {
	const eaePrk = await labeledExtract({ suite: KEM_SUITE_ID, label: 'eae_prk', salt: EMPTY }, dh)
	return labeledExpand({ suite: KEM_SUITE_ID, label: 'shared_secret', length: NSECRET, prk: eaePrk }, kemContext)
}

async function dh(privateKey: CryptoKey, publicKey: CryptoKey): Promise<Bytes> {
	return new Uint8Array(await crypto.subtle.deriveBits({ name: 'X25519', public: publicKey }, privateKey, 256))
}

function importPublicKeyRaw(raw: Uint8Array): Promise<CryptoKey> {
	return crypto.subtle.importKey('raw', raw as Bytes, { name: 'X25519' }, true, [])
}

export interface RecipientKeyPair {
	publicKey: CryptoKey
	privateKey: CryptoKey
	publicKeyRaw: Bytes
}

/** A one-time X25519 key pair; the private key is not extractable and lives in memory only. */
export async function generateRecipientKeyPair(): Promise<RecipientKeyPair> {
	const kp = (await crypto.subtle.generateKey({ name: 'X25519' }, false, ['deriveBits'])) as CryptoKeyPair
	const publicKeyRaw = new Uint8Array(await crypto.subtle.exportKey('raw', kp.publicKey))
	return { publicKey: kp.publicKey, privateKey: kp.privateKey, publicKeyRaw }
}

async function keySchedule(sharedSecret: Uint8Array, info: Uint8Array): Promise<{ key: Bytes, baseNonce: Bytes }> {
	const suite = HPKE_SUITE_ID
	const pskIdHash = await labeledExtract({ suite, label: 'psk_id_hash', salt: EMPTY }, EMPTY)
	const infoHash = await labeledExtract({ suite, label: 'info_hash', salt: EMPTY }, info)
	const context = concat(Uint8Array.of(0x00), pskIdHash, infoHash)
	const secret = await labeledExtract({ suite, label: 'secret', salt: sharedSecret }, EMPTY)
	return {
		key: await labeledExpand({ suite, label: 'key', length: NK, prk: secret }, context),
		baseNonce: await labeledExpand({ suite, label: 'base_nonce', length: NN, prk: secret }, context),
	}
}

function aeadKey(key: Bytes): Promise<CryptoKey> {
	return crypto.subtle.importKey('raw', key, { name: 'AES-GCM' }, false, ['encrypt', 'decrypt'])
}

export interface SealInput {
	pkRraw: Uint8Array
	info: Uint8Array
	aad: Uint8Array
	plaintext: Uint8Array
}

/** Seal `plaintext` to the recipient's raw X25519 public key. */
export async function seal({ pkRraw, info, aad, plaintext }: SealInput): Promise<{ enc: Bytes, ciphertext: Bytes }> {
	const eph = (await crypto.subtle.generateKey({ name: 'X25519' }, true, ['deriveBits'])) as CryptoKeyPair
	const enc = new Uint8Array(await crypto.subtle.exportKey('raw', eph.publicKey))
	const sharedSecret = await extractAndExpand(await dh(eph.privateKey, await importPublicKeyRaw(pkRraw)), concat(enc, pkRraw))
	const { key, baseNonce } = await keySchedule(sharedSecret, info)
	const ciphertext = new Uint8Array(await crypto.subtle.encrypt({ name: 'AES-GCM', iv: baseNonce, additionalData: aad as Bytes }, await aeadKey(key), plaintext as Bytes))
	return { enc, ciphertext }
}

export interface OpenInput {
	skR: CryptoKey
	pkRraw: Uint8Array
	enc: Uint8Array
	info: Uint8Array
	aad: Uint8Array
	ciphertext: Uint8Array
}

/** Open what `seal` produced, with the recipient's private key. Throws when it does not authenticate. */
export async function open({ skR, pkRraw, enc, info, aad, ciphertext }: OpenInput): Promise<Bytes> {
	const sharedSecret = await extractAndExpand(await dh(skR, await importPublicKeyRaw(enc)), concat(enc, pkRraw))
	const { key, baseNonce } = await keySchedule(sharedSecret, info)
	return new Uint8Array(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: baseNonce, additionalData: aad as Bytes }, await aeadKey(key), ciphertext as Bytes))
}

/** DHKEM's ExtractAndExpand over `enc || pkR`, exposed for the RFC 9180 A.1 known-answer test. */
export function deriveSharedSecret(dhBytes: Uint8Array, { enc, pkRraw }: { enc: Uint8Array; pkRraw: Uint8Array }): Promise<Bytes> {
	return extractAndExpand(dhBytes, concat(enc, pkRraw))
}
