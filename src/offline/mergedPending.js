/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The request-filled pending blobs a queued update merged (keepiq#1268), as
 * pure functions: naming them in the sealed body by digest, recounting the
 * merge count on the list a stale 409 returns, coalescing two changes, and
 * the body the server takes or "keep mine" replays. The queue (queue.js)
 * keeps the names; the replay never sends them.
 */

/** The keys that describe the request fills an `additionalFields` merged. */
const MERGE_KEYS = ['mergedPending', 'mergedPendingIds']

/**
 * The body of two coalesced changes: the later values, with the merge count
 * and its names of the body whose `additionalFields` are sent (keepiq#1268).
 * A later change with extra fields brings its own count and names, or none:
 * those of the earlier one describe fields it replaces, and dropping a fill
 * the sent fields do not hold would lose it. Without extra fields, the
 * earlier fields, count and names stay together.
 *
 * @param {object} existing The pending body.
 * @param {object} incoming The new body.
 * @return {object}
 */
export function coalescedBody(existing, incoming) {
	const body = { ...existing, ...incoming }
	if (incoming.additionalFields === undefined) return body
	for (const key of MERGE_KEYS) {
		if (incoming[key] === undefined) delete body[key]
	}
	return body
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
 * caller's `mergedFrom` list, the copy the count was taken from, since a
 * count lowered for a write-back already in flight leaves out the oldest
 * ones, which that write-back drops. Without that list it names none.
 *
 * @param {object} body The queued body.
 * @param {Array<string>|undefined} pending The caller's `mergedFrom`: the pending blobs of the copy whose count the body carries, oldest first.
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
	const count = await leadingMerged(body.mergedPendingIds, pending)
	const recounted = { ...body, mergedPending: count }
	if (count === 0) delete recounted.mergedPending
	return recounted
}

/**
 * How many blobs at the head of `pending` are among the merged ones.
 *
 * @param {Array<string>|undefined} ids The digests of the merged blobs.
 * @param {Array<string>|undefined} pending The pending blobs, oldest first.
 * @return {Promise<number>}
 */
async function leadingMerged(ids, pending) {
	const merged = new Set(ids ?? [])
	let count = 0
	for (const blob of Array.isArray(pending) ? pending : []) {
		if (!merged.has(await pendingId(blob))) break
		count++
	}
	return count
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
