/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The offline edit queue (offline-edit-queue), as pure functions: sealing an
 * entry to the owner's own certificate, opening it with the private key,
 * coalescing changes to one secret, overlaying the queue on the cached vault,
 * and classifying a replay answer. No IndexedDB and no network here.
 *
 * An entry at rest:
 *   { entryId, op: 'create'|'update'|'delete', secretId, baseUpdatedAt,
 *     sourceBaseUpdatedAt, conflictUpdatedAt, conflictSourceUpdatedAt,
 *     queuedAt, suiteId, status: 'queued'|'sync'|'conflict'|'failed', sealed,
 *     sealedFailure }
 * `sourceBaseUpdatedAt` is, for an edit through a copy, the source version
 * the edit was made from, and null when it was not known (or the entry is
 * older than it). A coalesced entry keeps the first one recorded, so a change
 * that recorded none does not leave the replay to the source version of its
 * own moment.
 * `conflictUpdatedAt` and `conflictSourceUpdatedAt` are the versions keeping
 * the change after a replay's 409 replays on, also after a reload: the row
 * version a `stale` 409 returned, and the source version a share save of a
 * copy named with its `stale` or `stale_source` 409. Each is null until a
 * conflict and when the 409 gave none.
 * `sealed` is the hybrid envelope (RSA-OAEP + AES-256-GCM, the one
 * emergencyEnvelope.js builds) of the JSON body: the same `key`, `login`,
 * `additionalFields`, `totp` and `passkeys` ciphertext an online save sends,
 * plus the index fields `name`, `url`, `typeId` and `folderId`, and the
 * SHA-256 digests of the request-filled pending blobs an edit merged, as
 * `mergedPendingIds`, which the replay never sends. Recipient
 * ciphertext is never queued; it is made at replay time. `sealedFailure` is the same envelope of
 * a failed entry's reason, which can name partners, and null otherwise.
 *
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-offline-changes-go-into-a-sealed-local-queue
 */
import {
	buildRecoveryEnvelope,
	openRecoveryEnvelope,
} from '../crypto/emergencyEnvelope.js'
import { isRefusal } from '../utils/refusal.js'

/** The fields an entry keeps in plain. Everything else is sealed. */
export const PLAIN_FIELDS = Object.freeze([
	'entryId',
	'op',
	'secretId',
	'baseUpdatedAt',
	'sourceBaseUpdatedAt',
	'conflictUpdatedAt',
	'conflictSourceUpdatedAt',
	'queuedAt',
	'suiteId',
	'status',
	'sealed',
	'sealedFailure',
])

/**
 *
 */
function uuid() {
	return crypto.randomUUID()
}

/**
 * Seal an opened entry for storage.
 *
 * @param {object} entry The opened entry, with `body` and, when failed, `failure`.
 * @param {string} certificatePem The owner's own certificate.
 * @return {Promise<object>} The entry as stored.
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-failed-entries-are-kept-never-dropped-silently
 */
export async function sealEntry(entry, certificatePem) {
	return {
		entryId: entry.entryId || uuid(),
		op: entry.op,
		secretId: entry.secretId,
		baseUpdatedAt: entry.baseUpdatedAt ?? null,
		sourceBaseUpdatedAt: entry.sourceBaseUpdatedAt ?? null,
		conflictUpdatedAt: entry.conflictUpdatedAt ?? null,
		conflictSourceUpdatedAt: entry.conflictSourceUpdatedAt ?? null,
		queuedAt: entry.queuedAt || new Date().toISOString(),
		suiteId: entry.suiteId,
		status: entry.status || 'queued',
		sealed: await buildRecoveryEnvelope(
			JSON.stringify(entry.body || {}),
			certificatePem,
		),
		sealedFailure: entry.failure
			? await buildRecoveryEnvelope(
					JSON.stringify(entry.failure),
					certificatePem,
				)
			: null,
	}
}

/**
 * Open a stored entry with the owner's private key.
 *
 * @param {object} stored The stored entry.
 * @param {CryptoKey} privateKey The owner's private key.
 * @return {Promise<object>} The entry with its `body`, and `failure` when it has one.
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-failed-entries-are-kept-never-dropped-silently
 */
export async function openEntry(stored, privateKey) {
	const { sealed, sealedFailure, ...plain } = stored
	return {
		...plain,
		body: JSON.parse(await openRecoveryEnvelope(sealed, privateKey)),
		...(sealedFailure
			? {
					failure: JSON.parse(
						await openRecoveryEnvelope(sealedFailure, privateKey),
					),
				}
			: {}),
	}
}

/**
 * The body of two coalesced changes: the later values, and the request
 * fills both merged named together (keepiq#1268). Only the later count is
 * kept, as before; the names of the earlier one stay with it, so a stale
 * 409 can still drop the fills the earlier change merged.
 *
 * @param {object} existing The pending body.
 * @param {object} incoming The new body.
 * @return {object}
 */
function coalescedBody(existing, incoming) {
	const body = { ...existing, ...incoming }
	const ids = [
		...(existing.mergedPendingIds ?? []),
		...(incoming.mergedPendingIds ?? []),
	]
	if (ids.length > 0) body.mergedPendingIds = [...new Set(ids)]
	return body
}

/**
 * Combine a new change with the pending change for the same secret (D4).
 *
 * @param {object|null} existing The opened pending entry for the secret, or null.
 * @param {object} incoming The opened new change.
 * @return {object|null} The entry to keep, or null when both cancel out.
 */
export function coalesce(existing, incoming) {
	if (!existing) return incoming
	if (existing.op === 'delete') return existing
	const merged = coalescedBody(existing.body, incoming.body)
	if (existing.op === 'create') {
		if (incoming.op === 'delete') return null
		return { ...existing, body: merged, status: 'queued' }
	}
	// existing update: keep the earliest bases, the latest values.
	if (incoming.op === 'delete') {
		return {
			...incoming,
			entryId: existing.entryId,
			baseUpdatedAt: existing.baseUpdatedAt,
			queuedAt: existing.queuedAt,
			body: {},
		}
	}
	return {
		...existing,
		sourceBaseUpdatedAt:
			existing.sourceBaseUpdatedAt ?? incoming.sourceBaseUpdatedAt ?? null,
		body: merged,
		status: 'queued',
	}
}

/**
 * A request-filled pending blob by its SHA-256, so the sealed body names it
 * without holding it.
 *
 * @param {string} blob The pending ciphertext.
 * @return {Promise<string>} Hex digest.
 */
async function pendingId(blob) {
	const digest = await crypto.subtle.digest(
		'SHA-256',
		new TextEncoder().encode(blob),
	)
	return [...new Uint8Array(digest)]
		.map((b) => b.toString(16).padStart(2, '0'))
		.join('')
}

/**
 * The body of a queued update with the pending blobs its `mergedPending`
 * count merged named in `mergedPendingIds` (keepiq#1268): the newest of the
 * open secret's list, since a count lowered for a write-back already in
 * flight leaves out the oldest ones, which that write-back drops.
 *
 * @param {object} body The queued body.
 * @param {Array<string>|undefined} pending The pending blobs of the open secret, oldest first.
 * @return {Promise<object>}
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-saves-value-changes-through-the-share-save
 */
export async function withMergedPendingIds(body, pending) {
	if (!(body.mergedPending > 0) || !Array.isArray(pending)) {
		return body
	}
	const merged = pending.slice(-body.mergedPending)
	return { ...body, mergedPendingIds: await Promise.all(merged.map(pendingId)) }
}

/**
 * The body to replay after a `stale` 409, with the merge count recounted on
 * the pending list of the row that 409 returned: the server drops the oldest
 * `mergedPending` blobs, so only the leading ones this edit merged may go. A
 * blob another save already dropped is gone from the list, and one filled
 * since is not among the merged, so it stays. Without that list, or without
 * the merged ones named, nothing is dropped: a merged blob that stays is
 * merged again on the next open, where a dropped one would be lost.
 *
 * @param {object} body The queued body.
 * @param {Array<string>|undefined} pending The pending blobs of the 409's row, oldest first.
 * @return {Promise<object>}
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-saves-value-changes-through-the-share-save
 */
export async function recountMergedPending(body, pending) {
	if (body.mergedPending === undefined) {
		return body
	}
	const merged = new Set(body.mergedPendingIds ?? [])
	let count = 0
	for (const blob of Array.isArray(pending) ? pending : []) {
		if (!merged.has(await pendingId(blob))) break
		count++
	}
	const recounted = { ...body, mergedPending: count }
	if (count === 0) delete recounted.mergedPending
	return recounted
}

/**
 * A queued body as the server takes it: without the names of the merged
 * pending blobs, which only the queue keeps.
 *
 * @param {object} body The queued body.
 * @return {object}
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-saves-value-changes-through-the-share-save
 */
export function sendableBody(body) {
	const sendable = { ...body }
	delete sendable.mergedPendingIds
	return sendable
}

/**
 * The body "keep mine" replays on the conflict's version: a merge count
 * that names no blobs is dropped. A 409 recounts the count on the blobs it
 * names, so such a count is one stored before they were named, still the
 * count of the version the change was made from; on the conflict's version
 * it could drop fills the change never held. Kept, a merged fill is merged
 * again on the next open; dropped, it is lost.
 *
 * @param {object} body The queued body.
 * @return {object}
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-saves-value-changes-through-the-share-save
 */
export function keptMineBody(body) {
	if (body.mergedPending === undefined || body.mergedPendingIds) {
		return body
	}
	const kept = { ...body }
	delete kept.mergedPending
	return kept
}

/**
 * The cached secrets with the pending changes on top, each changed one
 * marked `pendingSync`.
 *
 * @param {Array<object>} secrets The cached, decrypted secrets.
 * @param {Array<object>} entries The opened entries.
 * @return {Array<object>}
 */
export function applyQueue(secrets, entries) {
	let list = [...(secrets || [])]
	for (const entry of entries || []) {
		const fields = indexAndCiphertext(entry.body)
		if (entry.op === 'create') {
			list.push({
				id: entry.secretId,
				...fields,
				pendingSync: true,
				localOnly: true,
			})
		} else if (entry.op === 'update') {
			list = list.map((s) =>
				s.id === entry.secretId ? { ...s, ...fields, pendingSync: true } : s,
			)
		} else if (entry.op === 'delete') {
			list = list.filter((s) => s.id !== entry.secretId)
		}
	}
	return list
}

/**
 *
 * @param body
 */
function indexAndCiphertext(body) {
	const out = {}
	for (const k of [
		'name',
		'url',
		'typeId',
		'folderId',
		'key',
		'login',
		'additionalFields',
		'totp',
		'passkeys',
	]) {
		if (body && body[k] !== undefined) out[k] = body[k]
	}
	return out
}

/**
 * Replay order: oldest first.
 *
 * @param {Array<object>} entries The entries.
 * @return {Array<object>}
 */
export function replayOrder(entries) {
	return [...(entries || [])].sort((a, b) =>
		String(a.queuedAt).localeCompare(String(b.queuedAt)),
	)
}

/**
 * What a failed replay request means for its entry (D5).
 *
 * @param {object} error The axios error.
 * @return {'conflict'|'failed'|'retry'}
 */
export function classifyReplayError(error) {
	const status = error?.response?.status
	// Not a version conflict: the server waits for the share quarantine scan,
	// which can take longer than the user should be kept from the rest.
	if (error?.response?.data?.error === 'share_scan_pending') return 'failed'
	if (status === 409) return 'conflict'
	if (isRefusal(error) || status === 404) return 'failed'
	return 'retry'
}
