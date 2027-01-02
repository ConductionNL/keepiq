/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 *
 * The extension's side of a device approval: a one-time X25519 key pair kept
 * in memory, and opening the unlock key the web app sealed to it. Mirrors the
 * web app's src/crypto/deviceApproval.js (`openUnlockKey`, info
 * `keepiq-device-approval-v1`, the request id as AAD).
 *
 * @spec openspec/specs/new-device-approval/spec.md#requirement-pickup-is-one-time-and-unlocks-one-session
 */
import { fromBase64, toBase64 } from './base64'
import { generateRecipientKeyPair, open, type RecipientKeyPair } from './hpke'

/** HPKE info for this purpose, so a sealed key cannot be reused elsewhere. */
export const DEVICE_APPROVAL_INFO = 'keepiq-device-approval-v1'

const encoder = new TextEncoder()

export interface ApprovalKey extends RecipientKeyPair {
	/** The public key as the request body carries it, base64. */
	publicKeyBase64: string
}

/** A fresh one-time key pair for one approval request. */
export async function approvalKey(): Promise<ApprovalKey> {
	const pair = await generateRecipientKeyPair()
	return { ...pair, publicKeyBase64: toBase64(pair.publicKeyRaw) }
}

/**
 * Open the sealed unlock key from the pickup with the request's key pair.
 *
 * @param sealed The sealed key, base64 JSON `{enc, ciphertext}`.
 * @param key The request's one-time key pair.
 * @param requestId The request id, bound in as the AAD.
 * @return The raw unlock key. Throws when the sealed value was not made for this key and request.
 */
export async function openUnlockKey(sealed: string, key: RecipientKeyPair, requestId: string): Promise<Uint8Array<ArrayBuffer>> {
	const { enc, ciphertext } = JSON.parse(atob(sealed)) as { enc: string, ciphertext: string }
	return open({
		skR: key.privateKey,
		pkRraw: key.publicKeyRaw,
		enc: fromBase64(enc),
		info: encoder.encode(DEVICE_APPROVAL_INFO),
		aad: encoder.encode(requestId),
		ciphertext: fromBase64(ciphertext),
	})
}
