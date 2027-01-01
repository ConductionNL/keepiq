import axios from '@nextcloud/axios'
/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Offline read-only cache store (offline-readonly-cache §2/§4).
 *
 * Orchestrates the encrypted IndexedDB snapshot: a write-through refresh on
 * each online unlock, an offline unlock + read served entirely from cache,
 * the stale-data banner state, and deterministic eviction on lock / logout /
 * rotation / admin-disable. The master password never leaves the browser;
 * cached ciphertext is as safe as the server copy and plaintext metadata is
 * encrypted at rest under the vault unlock key.
 */
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { defineStore } from 'pinia'
import { decryptPrivateKey } from '../../crypto/aes.js'
import { importPrivateKey, rsaDecrypt } from '../../crypto/rsa.js'
import {
	clearQueue,
	deleteQueueEntry,
	isCacheAvailable,
	purge,
	putQueueEntry,
	readQueue,
	readSnapshot,
	writeSnapshot,
} from '../../offline/cache.js'
import {
	keptMineBody,
	recountMergedPending,
	sendableBody,
} from '../../offline/mergedPending.js'
import {
	applyQueue,
	classifyReplayError,
	coalesce,
	openEntry,
	replayOrder,
	sealEntry,
} from '../../offline/queue.js'
import { decryptSnapshot, encryptSnapshot } from '../../offline/snapshot.js'
import {
	notifyPartnerNotes,
	pausedForAnotherReason,
	pausedPartnersText,
	saveShared,
	ShareSaveError,
	shareSaveErrorText,
	VALUE_FIELDS,
} from '../../services/shareSave.js'
import { isRefusal, REFUSAL_STATUS } from '../../utils/refusal.js'
import { onVaultLock, useSessionStore } from './session.js'

/** The fields whose change fans out to recipients. */
const SENSITIVE = VALUE_FIELDS

/**
 * A queued entry whose op is none of create, update and delete: it is kept as
 * failed and never sent.
 */
class UnknownQueueOpError extends Error {
	/**
	 * @param {string} op The entry's op.
	 */
	constructor(op) {
		super(`Unknown offline change: ${String(op)}`)
		this.name = 'UnknownQueueOpError'
	}
}

/**
 * How a replay error settles its entry. A queued entry has no "save without
 * them", so an unreachable partner, a partner lookup limit that outlasted the
 * wait, a partner certificate this device's clock rejects or a malformed
 * share save fails the entry instead of holding up every later one. So does a
 * copy without a write grade, which no retry can save.
 * A partner share that is not the owner's is a 409 but no version conflict:
 * keeping the change would only be refused again until an administrator repairs the partner shares, so it fails the entry too.
 *
 * @param {Error|object} e The error.
 * @return {string} conflict, failed or retry.
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-saves-value-changes-through-the-share-save
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-failed-entries-are-kept-never-dropped-silently
 */
function replayKind(e) {
	if (e instanceof UnknownQueueOpError) {
		return 'failed'
	}
	if (e instanceof ShareSaveError) {
		return (
			{
				stale: 'conflict',
				partner_unreachable: 'failed',
				partner_lookup_limit: 'failed',
				partner_clock: 'failed',
				view_only: 'failed',
				partner_upgrade_required: 'failed',
			}[e.code] ?? 'retry'
		)
	}
	if (
		e?.fromShareSave === true
		&& (e.response?.status === 400
			|| ['partner_upgrade_required', 'partner_share_owner_mismatch'].includes(
				e.response?.data?.error,
			))
	) {
		return 'failed'
	}
	return classifyReplayError(e)
}

/**
 * The source version keeping a change after a 409 replays on: the one a
 * share save of a copy names with its `stale` or `stale_source` answer. Null
 * for an own secret and any other 409; the replay then keeps the source
 * version the edit was made from.
 *
 * @param {object} [answer] The 409's body.
 * @return {string|null}
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-saves-value-changes-through-the-share-save
 */
function conflictSource(answer) {
	return answer?.error === 'stale' || answer?.error === 'stale_source'
		? (answer.sourceUpdatedAt ?? null)
		: null
}

/**
 * @param {Error|object} e The error.
 * @return {Array<string>} The cloud ids of the partners it names.
 */
function partnerIdsOf(e) {
	return (e.partners ?? []).map((p) => p.recipientCloudId)
}

/**
 * @param {Error|object} e The error.
 * @return {boolean} Whether a share save found a partner unreachable.
 */
function isUnreachablePartner(e) {
	return e instanceof ShareSaveError && e.code === 'partner_unreachable'
}

/**
 * @param {Error|object} e The error.
 * @return {boolean} Whether a share save stopped at the partner lookup
 *   limit, at this device's clock or at a view-only copy.
 */
function isLookupLimitClockOrViewOnly(e) {
	return (
		e instanceof ShareSaveError
		&& ['partner_lookup_limit', 'partner_clock', 'view_only'].includes(e.code)
	)
}

/**
 * @param {Error|object} e The error.
 * @return {boolean} Whether a partner must upgrade before it can store this.
 */
function needsPartnerUpgrade(e) {
	return (
		e?.code === 'partner_upgrade_required'
		|| e?.response?.data?.error === 'partner_upgrade_required'
	)
}

/**
 * @param {Error|object} e The error.
 * @return {boolean} Whether a partner share of the secret is not its owner's.
 */
function isPartnerOwnerMismatch(e) {
	return e?.response?.data?.error === 'partner_share_owner_mismatch'
}

/**
 * @return {object} The stored failure of a save a partner share not the owner's stopped.
 */
function partnerOwnerMismatchFailure() {
	return { code: 'partner_share_owner_mismatch' }
}

/**
 * @param {Error|object} e The error.
 * @return {boolean} Whether the server refused the share save as malformed.
 */
function isRefusedShareSave(e) {
	return e?.fromShareSave === true && e.response?.status === 400
}

/**
 * @param {Error|object} e The error.
 * @return {boolean} Whether the write waits for the share quarantine scan.
 */
function isScanPending(e) {
	return e?.response?.data?.error === 'share_scan_pending'
}

/**
 * @param {Error|object} e The error.
 * @return {boolean} Whether the share save has its own words for it.
 */
function hasShareSaveText(e) {
	return shareSaveErrorText(e) !== null
}

/**
 * @param {Error|object} e A share save error naming the partners it stopped for.
 * @return {object} Its stored failure, with each partner's cloud id and reason.
 */
function unreachableFailure(e) {
	return {
		code: 'partner_unreachable',
		partners: (e.partners ?? []).map((p) => ({
			cloudId: p.recipientCloudId,
			reason: p.reason ?? 'partner_unreachable',
		})),
	}
}

/**
 * @param {Error|object} e A share save error whose code is its reason.
 * @return {object} Its stored failure.
 */
function codeFailure(e) {
	return { code: e.code }
}

/**
 * @param {Error|object} e An error naming partners that must upgrade.
 * @return {object} Its stored failure, with the version they need.
 */
function upgradeFailure(e) {
	return {
		code: 'partner_upgrade_required',
		partners: partnerIdsOf(e),
		requiredVersion: e.response?.data?.requiredVersion ?? null,
	}
}

/**
 * @param {Error|object} e A share save the server refused as malformed.
 * @return {object} Its stored failure, with the server's code.
 */
function refusedFailure(e) {
	return { code: 'refused', reason: e.response.data?.error ?? '' }
}

/**
 * @param {Error|object} e A write the share quarantine scan holds back.
 * @return {object} Its stored failure, with the server's words.
 */
function scanPendingFailure(e) {
	return {
		code: 'share_scan_pending',
		message: e.response.data.message ?? null,
	}
}

/**
 * @return {object} The stored failure of a write the share save refused.
 */
function notAllowedFailure() {
	return { code: 'not_allowed' }
}

/** The failure each kind of replay error is stored as, first match wins. */
const FAILURE_RULES = [
	[isUnreachablePartner, unreachableFailure],
	[isLookupLimitClockOrViewOnly, codeFailure],
	[needsPartnerUpgrade, upgradeFailure],
	[isRefusedShareSave, refusedFailure],
	[isScanPending, scanPendingFailure],
	[isPartnerOwnerMismatch, partnerOwnerMismatchFailure],
	[hasShareSaveText, notAllowedFailure],
]

/**
 * Why a replayed entry failed, as a code with its details, so it is stored
 * with the entry and translated only when shown.
 *
 * @param {Error|object} e The error.
 * @return {object} `{ code, partners?, reason?, message? }`.
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-failed-entries-are-kept-never-dropped-silently
 */
function failureOf(e) {
	const rule = FAILURE_RULES.find(([matches]) => matches(e))
	// The server's own words, already in the user's language.
	return rule
		? rule[1](e)
		: { code: 'server', message: e?.response?.data?.message ?? null }
}

/**
 * Whether a replay must wait: one already runs, Keepiq is offline, the
 * vault was opened from the cache, or it is locked.
 *
 * @param {object} store The offline store.
 * @return {boolean}
 */
function replayBlocked(store) {
	const session = useSessionStore()
	return (
		store.replaying || !store.online || store.servedFromCache || session.isLocked
	)
}

/**
 * @param {object} entry A queued entry.
 * @return {boolean} Whether it waits for the user: failed or in conflict.
 */
function awaitsUser(entry) {
	return entry.status === 'failed' || entry.status === 'conflict'
}

/**
 * Replay the loaded queue oldest first, passing over entries that wait for
 * the user; a retry stops the replay and keeps the rest.
 *
 * @param {object} store The offline store.
 * @return {Promise<{synced: number, stopped: boolean}>}
 */
async function replayInOrder(store) {
	let synced = 0
	for (const entry of replayOrder(store.entries)) {
		if (awaitsUser(entry)) {
			continue
		}
		const outcome = await store.replayOne(entry)
		if (outcome === 'done') {
			synced++
		} else if (outcome === 'retry') {
			return { synced, stopped: true }
		}
	}
	return { synced, stopped: false }
}

/**
 * Fetch the manifest and write it as an encrypted snapshot; a manifest the
 * two-factor vault policy blocks drops any stored snapshot instead, so it
 * cannot open offline either.
 *
 * @param {object} store The offline store.
 * @param {object} session The session store, whose key seals the snapshot.
 * @return {Promise<boolean>} Whether a snapshot was written.
 */
async function writeThroughSnapshot(store, session) {
	const response = await axios.get(
		generateUrl('/apps/keepiq/api/v1/offline/manifest'),
	)
	if (response.data?.unlockBlocked) {
		await purge().catch(() => {})
		return false
	}
	const snapshot = await encryptSnapshot(session.aesKey, response.data)
	const written = await writeSnapshot(snapshot)
	if (written) {
		store.servedFromCache = false
		store.syncedAt = response.data.syncedAt
	}
	return written
}

/**
 * Admin disabled offline caching org-wide: purge the snapshot, and the queue
 * when nothing in it is still pending. Any other failure keeps both.
 *
 * @param {object} store The offline store.
 * @param {Error|object} e Why the refresh failed.
 * @return {Promise<void>}
 */
async function evictWhenRefused(store, e) {
	if (!isRefusal(e)) {
		return
	}
	await purge().catch(() => {})
	if (store.pendingCount === 0) {
		await clearQueue().catch(() => {})
	}
}

/**
 * The entry a change is queued as, before it is merged with the one queued
 * for the same secret.
 *
 * @param {object} change { op, secretId, body, baseUpdatedAt, sourceBaseUpdatedAt }
 * @param {string} suiteId The suite the entry is sealed under.
 * @return {object}
 */
function incomingEntry(change, suiteId) {
	return {
		op: change.op,
		secretId: change.secretId,
		baseUpdatedAt: change.baseUpdatedAt ?? null,
		sourceBaseUpdatedAt: change.sourceBaseUpdatedAt ?? null,
		suiteId,
		status: 'queued',
		body: change.body || {},
	}
}

/**
 * Merge a change into the entry queued for its secret, store what is kept
 * sealed, and drop the entry it replaced.
 *
 * @param {object} store The offline store.
 * @param {object} change The change.
 * @return {Promise<object|null>} The kept entry, or null when it cancelled out.
 */
async function queueChange(store, change) {
	const session = useSessionStore()
	const existing = store.entries.find(
		(e) => e.secretId === change.secretId && e.status !== 'failed',
	)
	const kept = coalesce(existing || null, incomingEntry(change, session.suiteId))
	if (existing && (!kept || kept.entryId !== existing.entryId)) {
		await deleteQueueEntry(existing.entryId)
	}
	store.entries = store.entries.filter((e) => e !== existing)
	if (kept) {
		await storeQueued(store, kept)
	}
	return kept
}

/**
 * Seal and store a kept entry, and list it with its stored id and time.
 *
 * @param {object} store The offline store.
 * @param {object} kept The kept entry.
 * @return {Promise<void>}
 */
async function storeQueued(store, kept) {
	const stored = await sealEntry(kept, useSessionStore().certificate)
	await putQueueEntry(stored)
	store.entries.push({
		...kept,
		entryId: stored.entryId,
		queuedAt: stored.queuedAt,
	})
}

/**
 * The vault's rows with a queued change shown on its secret's row: the row
 * as the kept entry leaves it, or none when the change cancelled out.
 *
 * @param {Array<object>} secrets The vault's rows.
 * @param {{secretId: string, kept: ?object}} queued The secret and what was kept.
 * @return {Array<object>}
 */
function secretsWithQueued(secrets, queued) {
	const base = secrets.filter((s) => s.id !== queued.secretId)
	const current = secrets.find((s) => s.id === queued.secretId)
	const withThis = queued.kept
		? applyQueue(current ? [current] : [], [queued.kept])
		: []
	return [...base, ...withThis]
}

/**
 * The text for an entry of a kind Keepiq does not know.
 *
 * @return {string}
 */
function unknownOpText() {
	return t(
		'keepiq',
		'This offline change is of a kind Keepiq does not know, so it was not saved. Discard it and make the change again online.',
	)
}

/**
 * The partners a stored failure names, as share-save partners. A failure
 * stored as plain cloud ids names unreachable partners.
 *
 * @param {object} failure The stored failure.
 * @return {Array<{recipientCloudId: string, reason: string}>}
 */
function storedPartners(failure) {
	return (failure.partners ?? []).map((partner) =>
		typeof partner === 'string'
			? { recipientCloudId: partner, reason: 'partner_unreachable' }
			: { recipientCloudId: partner?.cloudId, reason: partner?.reason },
	)
}

/**
 * The text for a stored failure of partners the save stopped for, naming
 * the partners it recorded and why for each when one is not merely
 * unreachable.
 *
 * @param {object} failure The stored failure.
 * @return {string}
 * @spec openspec/changes/partner-share-temporary-refusals/specs/federated-sharing/spec.md#requirement-an-unreachable-partner-stops-the-save-unless-the-user-saves-without-them
 */
function unreachableText(failure) {
	const named = storedPartners(failure)
	if (pausedForAnotherReason(named)) {
		// Each sentence escaped its own partners already.
		return t(
			'keepiq',
			'{reasons} Make the change again online, where you can save without them.',
			{ reasons: pausedPartnersText(named) },
			undefined,
			{ escape: false },
		)
	}
	const partners = named
		.map((partner) => partner.recipientCloudId)
		.filter(Boolean)
		.join(', ')
	if (partners === '') {
		return t(
			'keepiq',
			'A partner organisation this secret is shared with cannot be reached. Make the change again online, where you can save without them.',
		)
	}
	return t(
		'keepiq',
		'A partner organisation this secret is shared with cannot be reached ({partners}). Make the change again online, where you can save without them.',
		{ partners },
	)
}

/**
 * The share save's own text for a failure that needs only its code.
 *
 * @param {object} failure The stored failure.
 * @return {string|null}
 */
function shareSaveCodeText(failure) {
	return shareSaveErrorText(new ShareSaveError(failure.code))
}

/**
 * The text for a partner that runs a Keepiq too old for a value field.
 *
 * @param {object} failure The stored failure.
 * @return {string|null}
 */
function upgradeText(failure) {
	return shareSaveErrorText({
		code: failure.code,
		partners: (failure.partners ?? []).map((recipientCloudId) => ({
			recipientCloudId,
		})),
		response: { data: { requiredVersion: failure.requiredVersion } },
	})
}

/**
 * The text for a share save the server refused. The server's code stays
 * stored with the entry; the list shows words, never the code.
 *
 * @param {object} failure The stored failure.
 * @return {string}
 */
function refusedText(failure) {
	return (
		shareSaveErrorText({
			fromShareSave: true,
			response: { status: 400, data: { error: failure.reason } },
		}) ?? t('keepiq', 'Failed to save secret')
	)
}

/**
 * The text for a share save that was not allowed.
 *
 * @return {string|null}
 */
function notAllowedText() {
	return shareSaveErrorText({
		fromShareSave: true,
		response: { status: REFUSAL_STATUS, data: { error: 'not_allowed' } },
	})
}

/** The text of each stored failure code; any other shows its own message. */
const FAILURE_TEXTS = new Map([
	['unknown_op', unknownOpText],
	['partner_unreachable', unreachableText],
	['partner_lookup_limit', shareSaveCodeText],
	['partner_clock', shareSaveCodeText],
	['view_only', shareSaveCodeText],
	['partner_share_owner_mismatch', shareSaveCodeText],
	['partner_upgrade_required', upgradeText],
	['refused', refusedText],
	['not_allowed', notAllowedText],
])

/**
 * The text the failed list shows for a stored failure.
 *
 * @param {object|undefined} failure The entry's `failure`.
 * @return {string|null}
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-failed-entries-are-kept-never-dropped-silently
 */
export function failureText(failure) {
	const text = FAILURE_TEXTS.get(failure?.code)
	return text ? text(failure) : (failure?.message ?? null)
}

let lockHookRegistered = false

/**
 * A conflict entry queued again with "keep mine". It overrides only the
 * versions the 409 left: a row or source that moves again before the replay
 * is refused again. A version the 409 gave none of keeps the entry's. A
 * merge count that names no blobs is dropped (keptMineBody).
 *
 * @param {object} entry The opened conflict entry.
 * @return {object}
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
 */
function keptMineEntry(entry) {
	return {
		...entry,
		body: keptMineBody(entry.body),
		baseUpdatedAt: entry.conflictUpdatedAt ?? entry.baseUpdatedAt ?? null,
		sourceBaseUpdatedAt:
			entry.conflictSourceUpdatedAt ?? entry.sourceBaseUpdatedAt ?? null,
		conflictUpdatedAt: null,
		conflictSourceUpdatedAt: null,
		status: 'queued',
	}
}

/**
 * An entry a 409 stopped, as it is stored: with that 409's versions, so
 * keeping the change replays on them, also after a reload, and with the
 * merge count recounted, so it drops only the merged request fills that row
 * still holds back (keepiq#1268).
 *
 * @param {object} entry The opened entry.
 * @param {object|undefined} answer The 409's answer.
 * @return {Promise<object>}
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-saves-value-changes-through-the-share-save
 */
async function conflictEntry(entry, answer) {
	return {
		...entry,
		body: await recountMergedPending(
			entry.body,
			answer?.current?.pendingAdditionalFields,
		),
		conflictUpdatedAt: answer?.current?.updatedAt ?? null,
		conflictSourceUpdatedAt: conflictSource(answer),
	}
}

export const useOfflineStore = defineStore('offline', {
	state: () => ({
		/** @type {boolean} Whether the browser reports a network connection. */
		online: typeof navigator === 'undefined' ? true : navigator.onLine,
		/** @type {boolean} Whether the current data was served from the cache. */
		servedFromCache: false,
		/** @type {string|null} syncedAt of the served snapshot (stale banner). */
		syncedAt: null,
		/** @type {object|null} The decrypted offline vault {secrets, folders}. */
		vault: null,
		/** @type {boolean} Whether offline caching is available + enabled. */
		available: isCacheAvailable(),
		/** @type {boolean} Whether the administrator allows offline edits (from the snapshot). */
		editsEnabled: false,
		/** @type {Array<object>} The opened queue entries (offline-edit-queue). */
		entries: [],
		/** @type {Array<object>} Stored entries sealed under another suite, waiting for the previous password. */
		foreignEntries: [],
		/** @type {Object<string, object|null>} entryId → the server row a 409 returned, shown in the conflict dialog (memory only). */
		conflicts: {},
		/** @type {boolean} Whether a replay is running. */
		replaying: false,
	}),

	getters: {
		/**
		 * Read-only whenever data is served from the offline cache.
		 *
		 * @param state
		 */
		readOnly: (state) => state.servedFromCache,

		/**
		 * Whether secret creates, edits, moves and deletes go into the queue:
		 * served from the cache AND the administrator allows offline edits.
		 *
		 * @param state
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-offline-changes-go-into-a-sealed-local-queue
		 */
		editsQueued: (state) => state.servedFromCache && state.editsEnabled,

		/**
		 * Entries not yet on the server (every state but failed).
		 *
		 * @param state
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-pending-changes-block-logout-and-rotation
		 */
		pendingCount: (state) =>
			state.entries.filter((e) => e.status !== 'failed').length
			+ state.foreignEntries.length,

		/**
		 * Entries the server refused (403/404), kept for copy or discard.
		 *
		 * @param state
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-failed-entries-are-kept-never-dropped-silently
		 */
		failedEntries: (state) => state.entries.filter((e) => e.status === 'failed'),

		/**
		 * Entries waiting for the user's choice after a 409.
		 *
		 * @param state
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
		 */
		conflictEntries: (state) =>
			state.entries.filter((e) => e.status === 'conflict'),
	},

	actions: {
		/**
		 * Register the lock hook once. On vault lock (explicit, timeout, or
		 * tab-close) the in-memory decrypted vault + banner state are cleared
		 * for security — but the ENCRYPTED at-rest snapshot is deliberately
		 * NOT purged here.
		 *
		 * Design note (divergence from D4, decided under live verification):
		 * a literal "purge on every lock" makes offline unlock impossible,
		 * because `beforeunload`/timeout both call `session.lock()` — so a
		 * routine tab close would wipe the snapshot before the user could ever
		 * reopen offline. The snapshot is safe at rest (secret values are RSA
		 * ciphertext; metadata is AES-GCM-encrypted under the master-password
		 * key), so it persists across lock/reload and is evicted only on the
		 * key-lifecycle events that truly invalidate it: logout, suite
		 * rotation / compromise recovery, and admin-disable (see `evict()`).
		 *
		 * @return {void}
		 *
		 * @spec openspec/specs/offline-readonly-cache/spec.md#requirement-the-cache-is-evicted-on-lock-logout-and-suite-rotation
		 */
		ensureLockHook() {
			if (lockHookRegistered) {
				return
			}
			lockHookRegistered = true
			onVaultLock(() => {
				// Clear only the in-memory view; the at-rest snapshot survives so
				// the user can unlock offline on the next (possibly offline) load.
				this.servedFromCache = false
				this.vault = null
			})
		},

		/**
		 * Track online/offline transitions.
		 *
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-sharing-and-membership-actions-stay-online-only
		 */
		bindConnectivity() {
			if (typeof window === 'undefined') {
				return
			}
			window.addEventListener('online', () => {
				this.online = true
				// Replay pending offline changes as soon as the connection is back
				// (offline-edit-queue D6); a no-op unless unlocked online.
				this.replayQueue().catch(() => {})
			})
			window.addEventListener('offline', () => {
				this.online = false
			})
		},

		/**
		 * Write-through refresh: fetch the consolidated manifest and commit an
		 * encrypted snapshot atomically. Called after a successful ONLINE
		 * unlock. Fail-soft — a cache write failure never breaks the session.
		 *
		 * @return {Promise<boolean>} Whether a snapshot was written.
		 * @spec openspec/specs/offline-readonly-cache/spec.md#requirement-online-sessions-write-through-an-encrypted-local-snapshot
		 * @spec openspec/specs/vault-policies/spec.md#requirement-vault-unlock-requires-nextcloud-two-factor-login
		 */
		async syncNow() {
			this.ensureLockHook()
			const session = useSessionStore()
			if (!this.available || session.aesKey === null) {
				return false
			}
			// Pending offline changes go first; the snapshot is only replaced
			// once no entry still needs the old suite envelope (D6).
			await this.replayQueue().catch(() => {})
			if (this.foreignEntries.length > 0) {
				return false
			}
			try {
				return await writeThroughSnapshot(this, session)
			} catch (e) {
				// The queue was replayed above.
				await evictWhenRefused(this, e)
				return false
			}
		},

		/**
		 * Offline unlock: read the cached suite blob, derive the key from the
		 * master password + cached KDF params, and open the vault read-only
		 * with NO network request. Then decrypt the cached metadata for listing.
		 *
		 * @param {string} masterPassword The master password (never leaves the browser).
		 * @return {Promise<boolean>} Whether the offline vault opened.
		 *
		 * @spec openspec/specs/offline-readonly-cache/spec.md#requirement-offline-unlock-re-derives-the-master-key-locally
		 */
		async unlockOffline(masterPassword) {
			this.ensureLockHook()
			const snapshot = await readSnapshot()
			if (!snapshot || !snapshot.suite?.privateKey) {
				throw new Error('No offline snapshot available')
			}
			const session = useSessionStore()
			await session.unlockFromBlob({
				privateKeyEnvelope: snapshot.suite.privateKey,
				certificate: snapshot.suite.certificate,
				suiteId: snapshot.suite.id,
				masterPassword,
			})
			this.vault = await decryptSnapshot(session.aesKey, snapshot)
			this.editsEnabled = this.vault.offlineEditsEnabled === true
			this.servedFromCache = true
			this.syncedAt = snapshot.syncedAt
			await this.loadQueue()
			this.vault.secrets = applyQueue(this.vault.secrets, this.entries)
			return true
		},

		/**
		 * Open the stored queue with the in-memory private key. Entries sealed
		 * under another suite (a rotation ran elsewhere) are kept apart until
		 * the previous master password reopens them.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-offline-changes-go-into-a-sealed-local-queue
		 */
		async loadQueue() {
			const session = useSessionStore()
			const stored = await readQueue().catch(() => [])
			const entries = []
			const foreign = []
			for (const entry of stored) {
				if (entry.suiteId !== session.suiteId) {
					foreign.push(entry)
					continue
				}
				entries.push(await openEntry(entry, session.cryptoKey))
			}
			this.entries = replayOrder(entries)
			this.foreignEntries = foreign
		},

		/**
		 * Queue one change made offline (offline-edit-queue D1/D4). The body
		 * holds what an online save would send: own-certificate ciphertext and
		 * the index fields. It is sealed before it is stored.
		 *
		 * @param {object} change { op, secretId, body, baseUpdatedAt, sourceBaseUpdatedAt }
		 * @return {Promise<object>} The kept entry, or null when it cancelled out.
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-offline-changes-go-into-a-sealed-local-queue
		 */
		async enqueue(change) {
			if (!this.editsQueued) {
				throw new Error(
					t(
						'keepiq',
						'Keepiq is read-only offline. Your administrator has not turned on offline edits.',
					),
				)
			}
			const kept = await queueChange(this, change)
			if (this.vault) {
				this.vault.secrets = secretsWithQueued(this.vault.secrets, {
					secretId: change.secretId,
					kept,
				})
			}
			return kept
		},

		/**
		 * Decrypt a queued body's sensitive fields with the private key, for
		 * the share save, the conflict dialog and copying.
		 *
		 * @param {object} body The entry body (ciphertext).
		 * @return {Promise<object>} { key, login, additionalFields, totp, passkeys } in plain, only those present.
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-runs-through-the-online-paths-with-a-fresh-fan-out
		 */
		async plaintextOf(body) {
			const session = useSessionStore()
			const out = {}
			for (const field of SENSITIVE) {
				if (
					body[field] !== undefined
					&& body[field] !== null
					&& body[field] !== ''
				) {
					out[field] = await rsaDecrypt(body[field], session.cryptoKey)
				} else if (body[field] !== undefined) {
					out[field] = body[field]
				}
			}
			return out
		},

		/**
		 * Replay the queue oldest first through the online paths (D2, D5).
		 * Runs only online with the vault unlocked online. A 409 stops that
		 * entry for the user's choice, 403, 404 and a 409 that waits for the
		 * share quarantine scan move it to the failed list, a 423 or a network
		 * error stops the replay and keeps the rest.
		 *
		 * @return {Promise<{synced: number, stopped: boolean}>}
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-runs-through-the-online-paths-with-a-fresh-fan-out
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-failed-entries-are-kept-never-dropped-silently
		 */
		async replayQueue() {
			if (replayBlocked(this)) {
				return { synced: 0, stopped: true }
			}
			this.replaying = true
			try {
				await this.loadQueue()
				return await replayInOrder(this)
			} finally {
				this.replaying = false
			}
		},

		/**
		 * Replay one entry. Returns done, conflict, failed or retry.
		 *
		 * @param {object} entry The opened entry.
		 * @return {Promise<string>}
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-runs-through-the-online-paths-with-a-fresh-fan-out
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-saves-value-changes-through-the-share-save
		 */
		async replayOne(entry) {
			try {
				if (entry.status === 'sync') {
					return await this.replayPendingSync(entry)
				}
				await this.sendEntry(entry)
			} catch (e) {
				return this.replayFailure(entry, e)
			}
			await this.drop(entry)
			return 'done'
		},

		/**
		 * Send one queued change to the server: a create, a share save when
		 * an update touches a sensitive field, a plain update, or a delete.
		 *
		 * @param {object} entry The queued entry.
		 * @return {Promise<void>}
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-saves-value-changes-through-the-share-save
		 */
		async sendEntry(entry) {
			const base = `/apps/keepiq/api/v1/secrets`
			if (entry.op === 'create') {
				await axios.post(generateUrl(base), entry.body)
			} else if (
				entry.op === 'update'
				&& SENSITIVE.some((f) => entry.body[f] !== undefined)
			) {
				// Every copy and partner share is encrypted for the holders
				// of this moment (D2), in the same transaction as the row.
				await this.shareSave(
					entry,
					entry.baseUpdatedAt,
					entry.body,
					entry.sourceBaseUpdatedAt ?? null,
				)
			} else if (entry.op === 'update') {
				await axios.put(generateUrl(`${base}/${entry.secretId}`), {
					...sendableBody(entry.body),
					baseUpdatedAt: entry.baseUpdatedAt ?? undefined,
				})
			} else if (entry.op === 'delete') {
				await axios.delete(generateUrl(`${base}/${entry.secretId}`), {
					params: entry.baseUpdatedAt
						? { baseUpdatedAt: entry.baseUpdatedAt }
						: {},
				})
			} else {
				throw new UnknownQueueOpError(entry.op)
			}
		},

		/**
		 * Keep a change the server refused: a conflict keeps the server's
		 * current version with it, a failure keeps why; anything else is
		 * retried later.
		 *
		 * @param {object} entry The queued entry.
		 * @param {Error|object} error The thrown error.
		 * @return {Promise<string>} 'conflict', 'failed' or 'retry'.
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-failed-entries-are-kept-never-dropped-silently
		 */
		async replayFailure(entry, error) {
			const kind = replayKind(error)
			if (kind === 'conflict') {
				const answer = error.response?.data
				this.conflicts = {
					...this.conflicts,
					[entry.entryId]: answer?.current ?? null,
				}
				await this.setStatus(await conflictEntry(entry, answer), 'conflict')
				return 'conflict'
			}
			if (kind === 'failed') {
				// An entry of an unknown kind keeps its own reason: no server
				// answered it.
				const failure =
					error instanceof UnknownQueueOpError
						? { code: 'unknown_op' }
						: failureOf(error)
				await this.setStatus(entry, 'failed', failure)
				return 'failed'
			}
			return 'retry'
		},

		/**
		 * Save a queued value change through the share save.
		 *
		 * @param {object} entry The opened entry.
		 * @param {string|null} baseUpdatedAt The version the change was made from.
		 * @param {object} [patch] The own-row patch; the queued body by default.
		 * @param {string|null} [sourceBaseUpdatedAt] Through a copy, the source version the change was made from; null takes the source version of replay time.
		 * @return {Promise<object>} The share-save answer.
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-saves-value-changes-through-the-share-save
		 */
		async shareSave(
			entry,
			baseUpdatedAt,
			patch = entry.body,
			sourceBaseUpdatedAt = null,
		) {
			const result = await saveShared({
				id: entry.secretId,
				plainDiff: await this.plaintextOf(patch),
				patch: sendableBody(patch),
				baseUpdatedAt,
				sourceBaseUpdatedAt,
			})
			await notifyPartnerNotes(result)
			return result
		},

		/**
		 * Finish an entry stored with status `sync`: its row was saved, the
		 * recipient step was not. When the row still holds the queued value, it
		 * is saved again with every copy; when it moved on, the newer save
		 * takes over and the entry is dropped.
		 *
		 * @param {object} entry The opened entry.
		 * @return {Promise<string>} done.
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-saves-value-changes-through-the-share-save
		 */
		async replayPendingSync(entry) {
			const row = (
				await axios.get(
					generateUrl(`/apps/keepiq/api/v1/secrets/${entry.secretId}`),
				)
			).data
			// A `totp` or `passkeys` cleared with `''` is stored as null.
			const unchanged = SENSITIVE.every(
				(f) =>
					entry.body[f] === undefined
					|| (entry.body[f] || null) === (row[f] || null),
			)
			if (unchanged) {
				// The row already merged those request-filled fields; naming
				// the count again would drop ones that arrived since.
				const patch = { ...entry.body }
				delete patch.mergedPending
				await this.shareSave(entry, row.updatedAt, patch)
			}
			await this.drop(entry)
			return 'done'
		},

		/**
		 * Store a new status for an entry, resealed, with why it failed.
		 *
		 * @param {object} entry The opened entry.
		 * @param {string} status The new status.
		 * @param {object} [failure] Why it failed; any other status clears it.
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-failed-entries-are-kept-never-dropped-silently
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-failed-entries-are-kept-never-dropped-silently
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-saves-value-changes-through-the-share-save
		 */
		async setStatus(entry, status, failure) {
			const session = useSessionStore()
			// A `sync` entry's row is already saved: replaying it as a plain
			// update from its old base would be a false conflict.
			if (status === 'failed' && entry.status === 'sync') {
				failure = { ...failure, resumeAs: 'sync' }
			}
			const updated = { ...entry, status, failure }
			await putQueueEntry(await sealEntry(updated, session.certificate))
			this.entries = this.entries.map((e) =>
				e.entryId === entry.entryId ? updated : e,
			)
		},

		/**
		 * Remove a synced or discarded entry from the store and from memory.
		 *
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-runs-through-the-online-paths-with-a-fresh-fan-out
		 */
		async drop(entry) {
			await deleteQueueEntry(entry.entryId)
			this.entries = this.entries.filter((e) => e.entryId !== entry.entryId)
			const rest = { ...this.conflicts }
			delete rest[entry.entryId]
			this.conflicts = rest
		},

		/**
		 * Settle a conflict: keep the offline change (replayed again on the
		 * server's new version) or keep the server version (entry dropped).
		 *
		 * @param {string} entryId The entry.
		 * @param {'mine'|'server'} choice The user's choice.
		 * @return {Promise<void>}
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-replay-saves-value-changes-through-the-share-save
		 */
		async resolveConflict(entryId, choice) {
			const entry = this.entries.find((e) => e.entryId === entryId)
			if (!entry) return
			if (choice === 'server') {
				await this.drop(entry)
				return
			}
			// Read from the entry, not the 409 held in memory, so a reload
			// changes nothing.
			const updated = keptMineEntry(entry)
			const session = useSessionStore()
			await putQueueEntry(await sealEntry(updated, session.certificate))
			this.entries = this.entries.map((e) =>
				e.entryId === entryId ? updated : e,
			)
			await this.replayQueue()
		},

		/**
		 * Discard one entry (failed list, or the user gave up on it).
		 *
		 * @param {string} entryId The entry.
		 * @return {Promise<void>}
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-failed-entries-are-kept-never-dropped-silently
		 */
		async discardEntry(entryId) {
			const entry = this.entries.find((e) => e.entryId === entryId)
			if (entry) await this.drop(entry)
		},

		/**
		 * Queue a failed entry again, in the status it failed from, and
		 * replay, for a failure that can pass on its own, such as a partner
		 * that could not be reached.
		 *
		 * @param {string} entryId The entry.
		 * @return {Promise<void>}
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-failed-entries-are-kept-never-dropped-silently
		 */
		async retryEntry(entryId) {
			const entry = this.entries.find((e) => e.entryId === entryId)
			if (!entry) return
			await this.setStatus(entry, entry.failure?.resumeAs ?? 'queued')
			await this.replayQueue()
		},

		/**
		 * Reopen entries sealed under a previous suite with the previous master
		 * password and the cached old envelope, and reseal them to the current
		 * certificate (D6).
		 *
		 * @param {string} previousPassword The master password before the rotation.
		 * @return {Promise<number>} How many entries were reopened.
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-pending-changes-block-logout-and-rotation
		 */
		async reopenWithPreviousPassword(previousPassword) {
			const snapshot = await readSnapshot()
			if (!snapshot?.suite?.privateKey) {
				throw new Error(
					t(
						'keepiq',
						'The previous vault copy is gone, so these changes cannot be opened.',
					),
				)
			}
			const pem = await decryptPrivateKey(
				snapshot.suite.privateKey,
				previousPassword,
			)
			const oldKey = await importPrivateKey(pem)
			const session = useSessionStore()
			let count = 0
			for (const stored of this.foreignEntries) {
				const opened = await openEntry(stored, oldKey)
				// Values were encrypted to the old certificate: re-encrypt them
				// to the current one before resealing.
				const { importPublicKey, rsaEncrypt } =
					await import('../../crypto/rsa.js')
				const publicKey = await importPublicKey(session.certificate)
				for (const field of SENSITIVE) {
					if (opened.body[field]) {
						opened.body[field] = await rsaEncrypt(
							await rsaDecrypt(opened.body[field], oldKey),
							publicKey,
						)
					}
				}
				await putQueueEntry(
					await sealEntry(
						{ ...opened, suiteId: session.suiteId },
						session.certificate,
					),
				)
				count++
			}
			this.foreignEntries = []
			await this.loadQueue()
			return count
		},

		/**
		 * Drop every entry sealed under a previous suite.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-pending-changes-block-logout-and-rotation
		 */
		async discardForeignEntries() {
			for (const stored of this.foreignEntries) {
				await deleteQueueEntry(stored.entryId)
			}
			this.foreignEntries = []
		},

		/**
		 * Refuse a suite rotation while changes are pending (D6).
		 *
		 * @return {void}
		 * @throws {Error} When entries are pending.
		 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-pending-changes-block-logout-and-rotation
		 */
		assertNoPendingChanges() {
			if (this.pendingCount > 0) {
				throw new Error(
					t(
						'keepiq',
						'Sync or discard your offline changes before you rotate your keys.',
					),
				)
			}
		},

		/**
		 * Purge the snapshot on logout / suite rotation / compromise recovery.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/offline-readonly-cache/spec.md#requirement-the-cache-is-evicted-on-lock-logout-and-suite-rotation
		 */
		async evict() {
			this.servedFromCache = false
			this.vault = null
			this.syncedAt = null
			await purge().catch(() => {})
		},
	},
})
