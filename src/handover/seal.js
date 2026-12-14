/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Sealing a portal handover item in the staff browser (ADR-008, portal-handover
 * D1 step 1). The fields staff chose are encrypted with AES-256-GCM under a
 * fresh 256-bit key and a 96-bit nonce; the additional data binds the item id
 * and the client organisation id, so a ciphertext cannot be moved to another
 * item or client. The server wraps the key with ICrypto at once.
 *
 * The shape matches lib/Service/Handover/HandoverSealer.php exactly:
 *   - plaintext: UTF-8 JSON `{"fields":[{"label":"…","value":"…"}]}`
 *   - ciphertext: base64(ciphertext || 16-byte GCM tag), as WebCrypto returns it
 *   - nonce: base64 of 12 bytes
 *   - key: base64 of the 32 raw key bytes
 *   - additional data: `keepiq-handover-v1|<itemId>|<clientOrganisationId>`
 *
 * Pure module: no network, no framework.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
 */

import { toBase64 } from '../send/sendCrypto.js'

/** The additional-data prefix, shared with HandoverSealer::AAD_PREFIX. */
export const AAD_PREFIX = 'keepiq-handover-v1'

/** The largest plaintext payload, in bytes (HandoverSealer::MAX_PAYLOAD_BYTES). */
export const MAX_PAYLOAD_BYTES = 16384

/** A value shorter than this is not looked for in the note (see noteContainsSecret). */
export const MIN_SECRET_LENGTH = 4

const NONCE_BYTES = 12

/**
 * The error a payload over 16 KiB raises; `code` lets the form tell it apart.
 */
export class PayloadTooLargeError extends Error {
	/**
	 * @param {number} size The payload size in bytes.
	 */
	constructor(size) {
		super('The sealed item is larger than 16 KiB')
		this.name = 'PayloadTooLargeError'
		this.code = 'size'
		this.size = size
	}
}

/**
 * The additional data that binds a ciphertext to one item and one client.
 *
 * @param {string} itemId The handover item id (uuid v4).
 * @param {string} clientOrganisationId The pipelinq client uuid.
 * @return {string}
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
 */
export function additionalData(itemId, clientOrganisationId) {
	return AAD_PREFIX + '|' + itemId + '|' + clientOrganisationId
}

/**
 * The plaintext payload bytes of a field list.
 *
 * @param {Array<{label: string, value: string}>} fields The chosen fields.
 * @return {Uint8Array}
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
 */
export function payloadBytes(fields) {
	const list = (fields || []).map((field) => ({
		label: String(field.label ?? ''),
		value: String(field.value ?? ''),
	}))
	return new TextEncoder().encode(JSON.stringify({ fields: list }))
}

/**
 * A fresh handover item id (uuid v4), made in the browser.
 *
 * @return {string}
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
 */
export function newItemId() {
	return crypto.randomUUID()
}

/**
 * Seal the chosen fields of one item. The raw key bytes and the plaintext
 * bytes are overwritten with zeros once they are encoded; the base64 strings
 * live on only until the request is sent (JavaScript strings cannot be wiped).
 *
 * @param {Array<{label: string, value: string}>} fields The decrypted fields staff chose.
 * @param {string} itemId The handover item id (uuid v4).
 * @param {string} clientOrganisationId The client organisation id.
 * @return {Promise<{ciphertext: string, nonce: string, key: string}>} Base64 values for the create request.
 * @throws {PayloadTooLargeError} When the payload is over 16 KiB.
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
 */
export async function sealFields(fields, itemId, clientOrganisationId) {
	const plain = payloadBytes(fields)
	if (plain.length > MAX_PAYLOAD_BYTES) {
		const size = plain.length
		plain.fill(0)
		throw new PayloadTooLargeError(size)
	}

	const nonce = crypto.getRandomValues(new Uint8Array(NONCE_BYTES))
	const cryptoKey = await crypto.subtle.generateKey(
		{ name: 'AES-GCM', length: 256 },
		true,
		['encrypt'],
	)
	let sealed
	try {
		sealed = new Uint8Array(
			await crypto.subtle.encrypt(
				{
					name: 'AES-GCM',
					iv: nonce,
					additionalData: new TextEncoder().encode(
						additionalData(itemId, clientOrganisationId),
					),
				},
				cryptoKey,
				plain,
			),
		)
	} finally {
		plain.fill(0)
	}

	const raw = new Uint8Array(await crypto.subtle.exportKey('raw', cryptoKey))
	const key = toBase64(raw)
	raw.fill(0)

	return { ciphertext: toBase64(sealed), nonce: toBase64(nonce), key }
}

/**
 * Whether a note contains a value of the items being handed over
 * (REQ-PHO-011). The server never sees the values, so only the browser can
 * check this.
 *
 * Decision: a value counts when the note contains it as a whole, exactly
 * (case-sensitive, surrounding whitespace of the value ignored). Values
 * shorter than MIN_SECRET_LENGTH (4) characters are skipped: a one- to
 * three-character value ("1", "ok", "api") would match ordinary prose and
 * block every note without protecting anything. Fragments of a value are not
 * matched, because a long password often shares words with the note
 * (a client or domain name) and that would refuse honest notes.
 *
 * @param {string} note The note for the client.
 * @param {Array<string>} values The plaintext values of the chosen fields.
 * @return {boolean}
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-note-never-carries-a-secret-req-pho-011
 */
export function noteContainsSecret(note, values) {
	const text = String(note ?? '')
	if (text === '') {
		return false
	}
	return (values || []).some((value) => {
		const needle = String(value ?? '').trim()
		return needle.length >= MIN_SECRET_LENGTH && text.includes(needle)
	})
}
