/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * One Passwork vault synced into its Keepiq team folder (passwork-sync D5, D7).
 *
 * A run lists the vault's items, fingerprints each listed item and compares it
 * with the item map. Only new and changed items are fetched (in batches, by
 * the client), decrypted, mapped and written: a new item is created, a changed
 * one updated (Passwork wins; `updateSecret` keeps the overwritten value as a
 * version), and a mapped item missing from the listing goes to the trash and
 * is never purged. The item map is written per item, right after its secret
 * and attachments, so an interrupted run resumes where it stopped: the items
 * already written count as unchanged the next time.
 *
 * An item whose attachment does not open is held back whole: no secret write
 * and no map write, so the next run tries it again.
 *
 * The runner holds no state and talks to Keepiq only through `writer`, so the
 * store wires the real actions and the tests a recorder.
 */

import { decryptAttachment, decryptItem } from './crypto.js'
import { fingerprintItem, mapItem } from './mapper.js'

/**
 * The item map's fingerprint for an item sent to the trash. A trashed item
 * is not trashed again; if it comes back in Passwork its real fingerprint
 * differs, so the next run updates it.
 */
export const TRASHED_FINGERPRINT = 'trashed'

/**
 * Index the item map by Passwork item id.
 *
 * @param {Array<object>} itemMaps The vault map's item rows (`passworkItemId`, `secretId`, `fingerprint`, `attachments`).
 * @return {Map<string, object>} The rows by Passwork item id.
 */
function indexMaps(itemMaps) {
	return new Map((itemMaps || []).map((row) => [String(row.passworkItemId), row]))
}

/**
 * Keep only the rows of one vault when the answer carries a `vaultId`.
 *
 * @param {Array<object>} rows Listed items or folders.
 * @param {string} vaultId The Passwork vault id.
 * @return {Array<object>} The rows of that vault.
 */
function ofVault(rows, vaultId) {
	return (rows || []).filter(
		(row) =>
			row
			&& (row.vaultId === undefined
				|| row.vaultId === null
				|| String(row.vaultId) === String(vaultId)),
	)
}

/**
 * A failure reason without vault data: the error's code, else its name.
 *
 * @param {unknown} error The error.
 * @param {string} step The step that failed.
 * @return {string} The reason.
 */
function reasonOf(error, step) {
	const code =
		error && typeof error === 'object' && typeof error.code === 'string'
			? error.code
			: null
	return `${step}: ${code ?? (error instanceof Error ? error.name : 'error')}`
}

/**
 * Decrypt an item's attachments; throws on the first that does not open.
 *
 * @param {object} client The Passwork client.
 * @param {object} item The full Passwork item.
 * @param {string} itemKey The item key from `decryptItem`.
 * @return {Promise<Array<{id: string, name: string, bytes: Uint8Array}>>} The opened attachments.
 */
async function openAttachments(client, item, itemKey) {
	const opened = []
	for (const attachment of Array.isArray(item.attachments)
		? item.attachments
		: []) {
		const full = await client.getAttachment(item.id, attachment.id)
		const { name, bytes } = await decryptAttachment(full, itemKey)
		opened.push({ id: String(attachment.id), name, bytes })
	}
	return opened
}

/**
 * Write one new or changed item: its secret, its new attachments, then its map row.
 *
 * @param {object} context The run context.
 * @param {object} item The full Passwork item.
 * @param {string} fingerprint The listed item's fingerprint.
 * @return {Promise<'created'|'updated'>} What happened.
 */
async function writeItem(context, item, fingerprint) {
	const { client, privateKey, vaultMap, folders, maps, writer, report } = context
	const decrypted = await decryptItem(item, privateKey)
	const attachments = await openAttachments(client, item, decrypted.itemKey)
	const mapped = mapItem(item, decrypted, { folders, attachments })
	const folderId = await writer.resolveFolder(
		vaultMap.teamFolderId,
		mapped.folderPath,
	)
	const data = { ...mapped.secret, folderId }

	const known = maps.get(String(item.id))
	let secretId
	let outcome
	if (known) {
		secretId = known.secretId
		await writer.updateSecret(secretId, data)
		outcome = 'updated'
	} else {
		const created = await writer.createSecret(data)
		secretId = created.id
		outcome = 'created'
	}

	const pairs = Array.isArray(known?.attachments) ? known.attachments.slice() : []
	const moved = new Set(pairs.map((pair) => String(pair.passwork)))
	for (const attachment of mapped.attachments) {
		if (moved.has(String(attachment.passworkId))) {
			continue
		}
		const keepiqId = await writer.uploadAttachment(secretId, {
			name: attachment.name,
			bytes: attachment.bytes,
		})
		pairs.push({
			passwork: String(attachment.passworkId),
			keepiq: String(keepiqId),
		})
		report.attachments += 1
	}

	await writer.saveItemMap(String(item.id), {
		vaultMapId: vaultMap.id,
		secretId,
		fingerprint,
		attachments: pairs,
	})
	maps.set(String(item.id), {
		passworkItemId: String(item.id),
		secretId,
		fingerprint,
		attachments: pairs,
	})
	return outcome
}

/**
 * Split the listed items into the ones to write and the ones already in sync.
 *
 * @param {object} options The listing.
 * @param {Array<object>} options.listed The vault's items.
 * @param {Map<string, object>} options.maps The item rows by Passwork id.
 * @param {object} options.report The run report; `unchanged` is counted here.
 * @return {Promise<{changed: Array<{id: string, fingerprint: string}>, seen: Set<string>}>} The items to write and every id the vault still lists.
 */
async function findChanged({ listed, maps, report }) {
	const changed = []
	const seen = new Set()
	for (const item of listed) {
		const id = String(item.id)
		seen.add(id)
		const fingerprint = await fingerprintItem(item)
		if (maps.get(id)?.fingerprint === fingerprint) {
			report.unchanged += 1
			continue
		}
		changed.push({ id, fingerprint })
	}
	return { changed, seen }
}

/**
 * Record one failed item on the run report.
 *
 * @param {object} options The failure.
 * @param {object} options.report The run report.
 * @param {string} options.id The Passwork item id.
 * @param {string} options.reason Why it failed.
 * @return {void}
 */
function recordFailure({ report, id, reason }) {
	report.failed.push({ passworkItemId: id, reason })
}

/**
 * Write one fetched item, recording a failure instead of throwing.
 *
 * @param {object} options The item.
 * @param {object} options.context The sync context `writeItem` takes.
 * @param {{id: string, fingerprint: string}} options.entry The changed entry.
 * @param {{item?: object, status?: number}|undefined} options.result The fetched item.
 * @return {Promise<boolean>} False when the item could not be fetched, true once a write was tried.
 */
async function writeEntry({ context, entry, result }) {
	const { report } = context
	const id = entry.id
	if (!result?.item) {
		const reason = `fetch: ${result?.status ?? 'missing'}`
		recordFailure({ report, id, reason })
		return false
	}
	try {
		report[await writeItem(context, result.item, entry.fingerprint)] += 1
	} catch (error) {
		recordFailure({ report, id, reason: reasonOf(error, 'item') })
	}
	return true
}

/**
 * Fetch and write each changed item, recording a failure per item.
 *
 * @param {object} options The run.
 * @param {object} options.context The sync context `writeItem` takes.
 * @param {Array<{id: string, fingerprint: string}>} options.changed The items to write.
 * @param {(report: object) => void} options.onProgress Called after each item.
 * @return {Promise<void>}
 */
async function writeChanged({ context, changed, onProgress }) {
	const { client, report } = context
	const ids = changed.map((entry) => entry.id)
	const fetched = changed.length > 0 ? await client.getItems(ids) : []
	for (const [index, entry] of changed.entries()) {
		if (await writeEntry({ context, entry, result: fetched[index] })) {
			onProgress({ ...report, failed: report.failed.slice() })
		}
	}
}

/**
 * Trash one secret whose Passwork item is gone and remember it as trashed.
 *
 * @param {object} options The row.
 * @param {object} options.context The sync context.
 * @param {string} options.id The Passwork item id.
 * @param {object} options.row The item map row.
 * @return {Promise<void>}
 */
async function trashRow({ context, id, row }) {
	const { vaultMap, writer, report } = context
	try {
		await writer.trashSecret(row.secretId)
		await writer.saveItemMap(id, {
			vaultMapId: vaultMap.id,
			secretId: row.secretId,
			fingerprint: TRASHED_FINGERPRINT,
			attachments: Array.isArray(row.attachments) ? row.attachments : [],
		})
		report.trashed += 1
	} catch (error) {
		recordFailure({ report, id, reason: reasonOf(error, 'trash') })
	}
}

/**
 * Trash the secrets whose Passwork item the vault no longer lists.
 *
 * @param {object} options The run.
 * @param {object} options.context The sync context.
 * @param {Set<string>} options.seen The ids the vault still lists.
 * @return {Promise<void>}
 */
async function trashVanished({ context, seen }) {
	for (const [id, row] of context.maps) {
		if (seen.has(id) || row.fingerprint === TRASHED_FINGERPRINT) {
			continue
		}
		await trashRow({ context, id, row })
	}
}

/**
 * Sync one mapped vault.
 *
 * @param {object} options The run.
 * @param {object} options.client An unlocked Passwork client (client.js).
 * @param {{pem: string, oaepKey: CryptoKey}|null} options.privateKey The private key from `client.unlock`.
 * @param {{id: string, passworkVaultId: string, teamFolderId: string}} options.vaultMap The vault map row.
 * @param {Array<object>} options.itemMaps The vault map's item rows.
 * @param {object} options.writer Keepiq writes: `createSecret(data)` → `{id}`, `updateSecret(id, data)`, `trashSecret(id)`, `uploadAttachment(secretId, {name, bytes})` → keepiq attachment id, `saveItemMap(passworkItemId, row)`, `resolveFolder(teamFolderId, folderPath)` → folder id.
 * @param {(report: object) => void} [options.onProgress] Called after each item.
 * @return {Promise<{created: number, updated: number, unchanged: number, trashed: number, attachments: number, failed: Array<{passworkItemId: string, reason: string}>}>} The run report (REQ-PWS-008).
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
 */
export async function runVaultSync({
	client,
	privateKey,
	vaultMap,
	itemMaps,
	writer,
	onProgress = () => {},
}) {
	const report = {
		created: 0,
		updated: 0,
		unchanged: 0,
		trashed: 0,
		attachments: 0,
		failed: [],
	}
	const vaultId = String(vaultMap.passworkVaultId)
	const maps = indexMaps(itemMaps)

	const folders = ofVault(await client.listFolders({ vaultId }), vaultId)
	const listed = ofVault(await client.searchItems({ vaultId }), vaultId)

	const { changed, seen } = await findChanged({ listed, maps, report })
	onProgress({ ...report, failed: report.failed.slice() })

	const context = { client, privateKey, vaultMap, folders, maps, writer, report }
	await writeChanged({ context, changed, onProgress })
	await trashVanished({ context, seen })
	onProgress({ ...report, failed: report.failed.slice() })

	return report
}
