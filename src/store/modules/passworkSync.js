/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Passwork sync runs in the browser (passwork-sync D7, task 4.1).
 *
 * The store wires the stateless runner (`src/sync/passwork/runner.js`) to
 * Keepiq: secrets through `secret.createSecret`, `secret.updateSecret` and
 * `secret.deleteSecret` (which moves to the trash, never purges), files
 * through `attachment.uploadFile`, folders below the vault's team folder
 * through `folder.createFolder`, and the vault and item maps through the
 * passwork-sync endpoints. It keeps the last run's report for the dialog.
 */

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { defineStore } from 'pinia'
import { runVaultSync } from '../../sync/passwork/runner.js'
import { useAttachmentStore } from './attachment.js'
import { useFolderStore } from './folder.js'
import { useSecretStore } from './secret.js'
import { useTeamFolderStore } from './teamFolder.js'

const BASE = '/apps/keepiq/api/v1/passwork-sync'
const ADMIN_BASE = '/apps/keepiq/api/admin/passwork-sync'
export const SYNC_HEADER = 'X-Keepiq-Sync'
const KEEPIQ_API = '/apps/keepiq/api/v1/'

/**
 * Mark the run's own writes to Keepiq with the sync header, so the server
 * records them in the audit trail without the item's name (REQ-PWS-003).
 * Reads are left alone. The server honours the mark for sync owners only.
 *
 * @param {object} client The axios instance.
 * @return {() => void} Removes the mark again.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-nothing-from-passwork-is-written-outside-keepiqs-mapping-req-pws-003
 */
export function markSyncWrites(client) {
	const request = client?.interceptors?.request
	if (!request) {
		return () => {}
	}
	const id = request.use(withSyncHeader)
	return () => request.eject(id)
}

/**
 * Whether a request is one of the run's writes to Keepiq.
 *
 * @param {object} config The axios request config.
 * @return {boolean} True for a non-GET request to the Keepiq API.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-nothing-from-passwork-is-written-outside-keepiqs-mapping-req-pws-003
 */
function isSyncWrite(config) {
	const method = (config.method ?? 'get').toLowerCase()
	return method !== 'get' && String(config.url ?? '').includes(KEEPIQ_API)
}

/**
 * Put the sync header on one of the run's writes; leave any other request alone.
 *
 * @param {object} config The axios request config.
 * @return {object} The config.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-nothing-from-passwork-is-written-outside-keepiqs-mapping-req-pws-003
 */
export function withSyncHeader(config) {
	if (!isSyncWrite(config)) {
		return config
	}
	config.headers = config.headers ?? {}
	if (typeof config.headers.set === 'function') {
		config.headers.set(SYNC_HEADER, 'passwork')
		return config
	}
	config.headers[SYNC_HEADER] = 'passwork'
	return config
}

/**
 * The error code a failed run leaves in the store.
 *
 * @param {unknown} error What the run threw.
 * @return {string} Its code, `run-failed` when it has none.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
 */
function runErrorCode(error) {
	return error && typeof error.code === 'string' ? error.code : 'run-failed'
}

/**
 * The rows of a list answer. The passwork-sync routes answer `{results: [...]}`.
 *
 * @param {unknown} data The response body.
 * @return {Array<object>} The rows, none for any other shape.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
 */
export function listRows(data) {
	if (Array.isArray(data)) {
		return data
	}
	return Array.isArray(data?.results) ? data.results : []
}

/**
 * Find or create the folder path below a team folder.
 *
 * @param {object} folderStore The folder store.
 * @param {string} teamFolderId The vault's team folder id.
 * @param {string} path The folder path below it, `''` for the team folder itself.
 * @return {Promise<string>} The folder id.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
 */
export async function resolveFolderPath(folderStore, teamFolderId, path) {
	let parentId = teamFolderId
	for (const name of String(path || '')
		.split('/')
		.filter((segment) => segment !== '')) {
		const existing = (folderStore.folders || []).find(
			(folder) =>
				String(folder.parentId ?? '') === String(parentId)
				&& folder.name === name,
		)
		parentId = existing
			? existing.id
			: (await folderStore.createFolder(name, parentId)).id
	}
	return parentId
}

/**
 * The folder at the root of a team folder. A vault map names the team folder
 * (that is what the server checks the owner may fill); secrets go into its folder.
 *
 * @param {object} teamFolderStore The team folder store.
 * @param {string} teamFolderId The vault map's team folder id.
 * @return {string} The folder id, the team folder id itself when it is not listed.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
 */
export function teamFolderRoot(teamFolderStore, teamFolderId) {
	const rows = [
		...(teamFolderStore.owned || []),
		...(teamFolderStore.memberOf || []),
	]
	const row = rows.find((entry) => String(entry.id) === String(teamFolderId))
	return row?.folderId ? String(row.folderId) : String(teamFolderId)
}

/**
 * Upload one attachment and return the id Keepiq gave it.
 *
 * @param {object} attachmentStore The attachment store.
 * @param {string} secretId The owning secret.
 * @param {{name: string, bytes: Uint8Array}} file The decrypted attachment.
 * @return {Promise<string>} The Keepiq attachment id.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-fields-totp-and-attachments-map-without-loss-req-pws-006
 */
export async function uploadAndIdentify(attachmentStore, secretId, file) {
	await attachmentStore.fetchAttachments(secretId)
	const before = new Set((attachmentStore.attachments || []).map((row) => row.id))
	await attachmentStore.uploadFile(secretId, new File([file.bytes], file.name))
	await attachmentStore.fetchAttachments(secretId)
	const added = (attachmentStore.attachments || []).find(
		(row) => !before.has(row.id),
	)
	if (!added) {
		throw Object.assign(new Error('Uploaded attachment not listed'), {
			code: 'attachment-upload',
		})
	}
	return added.id
}

export const usePassworkSyncStore = defineStore('passworkSync', {
	state: () => ({
		vaultMaps: [],
		running: false,
		progress: null,
		report: null,
		error: null,
		admin: { owners: [], stopped: false, stoppedAt: null, stoppedBy: null },
	}),

	actions: {
		/**
		 * Load the admin settings: the sync owners and whether the sync stopped.
		 *
		 * @return {Promise<object>} The admin state.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
		 */
		async fetchAdmin() {
			const response = await axios.get(generateUrl(ADMIN_BASE))
			this.admin = { ...this.admin, ...(response.data || {}) }
			return this.admin
		},

		/**
		 * Replace the sync owners.
		 *
		 * @param {string[]} owners The user ids.
		 * @return {Promise<object>} The admin state.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
		 */
		async saveOwners(owners) {
			const response = await axios.put(generateUrl(ADMIN_BASE), { owners })
			this.admin = { ...this.admin, ...(response.data || {}) }
			return this.admin
		},

		/**
		 * Stop the sync for the whole instance. It cannot be undone.
		 *
		 * @return {Promise<object>} The admin state.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
		 */
		async stopSync() {
			const response = await axios.post(generateUrl(`${ADMIN_BASE}/stop`))
			this.admin = { ...this.admin, ...(response.data || {}) }
			return this.admin
		},

		/**
		 * Load the caller's vault maps.
		 *
		 * @return {Promise<Array<object>>} The vault maps.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
		 */
		async fetchVaultMaps() {
			const response = await axios.get(generateUrl(`${BASE}/vaults`))
			this.vaultMaps = listRows(response.data)
			return this.vaultMaps
		},

		/**
		 * Map a Passwork vault to a team folder, or leave it out of the sync.
		 *
		 * @param {string} passworkVaultId The Passwork vault id.
		 * @param {{teamFolderId: string, enabled: boolean}} map The team folder and whether the vault syncs.
		 * @return {Promise<object>} The saved vault map.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
		 */
		async saveVaultMap(passworkVaultId, { teamFolderId, enabled }) {
			const response = await axios.put(
				generateUrl(`${BASE}/vaults/${encodeURIComponent(passworkVaultId)}`),
				{ teamFolderId, enabled },
			)
			const saved = response.data
			this.vaultMaps = [
				...this.vaultMaps.filter(
					(row) => String(row.passworkVaultId) !== String(passworkVaultId),
				),
				saved,
			]
			return saved
		},

		/**
		 * Load one vault map's item rows.
		 *
		 * @param {string} vaultMapId The vault map id.
		 * @return {Promise<Array<object>>} The item rows.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
		 */
		async fetchItemMaps(vaultMapId) {
			const response = await axios.get(
				generateUrl(
					`${BASE}/vault-maps/${encodeURIComponent(vaultMapId)}/items`,
				),
			)
			return listRows(response.data)
		},

		/**
		 * Write one item map row.
		 *
		 * @param {string} passworkItemId The Passwork item id.
		 * @param {object} row `vaultMapId`, `secretId`, `fingerprint`, `attachments`.
		 * @return {Promise<object>} The saved row.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
		 */
		async saveItemMap(passworkItemId, row) {
			const response = await axios.put(
				generateUrl(`${BASE}/items/${encodeURIComponent(passworkItemId)}`),
				row,
			)
			return response.data
		},

		/**
		 * The writer the runner uses, bound to Keepiq's stores and this store.
		 *
		 * @return {object} The writer.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
		 */
		writer() {
			const secrets = useSecretStore()
			const attachments = useAttachmentStore()
			const folders = useFolderStore()
			return {
				createSecret: (data) => secrets.createSecret(data),
				updateSecret: (id, data) => secrets.updateSecret(id, data),
				trashSecret: (id) => secrets.deleteSecret(id),
				uploadAttachment: (secretId, file) =>
					uploadAndIdentify(attachments, secretId, file),
				saveItemMap: (passworkItemId, row) =>
					this.saveItemMap(passworkItemId, row),
				resolveFolder: (teamFolderId, path) =>
					resolveFolderPath(
						folders,
						teamFolderRoot(useTeamFolderStore(), teamFolderId),
						path,
					),
			}
		},

		/**
		 * Sync one vault map now. A second call while a run is going is refused.
		 *
		 * @param {object} vaultMap The vault map row.
		 * @param {object} unlocked The run's Passwork access.
		 * @param {object} unlocked.client An unlocked Passwork client.
		 * @param {object} unlocked.privateKey The private key from `client.unlock`.
		 * @param {object} [unlocked.writer] A writer to use instead of the stores (tests).
		 * @return {Promise<object>} The run report.
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
		 */
		async run(vaultMap, { client, privateKey, writer = null }) {
			this.startRun()
			const unmark = markSyncWrites(axios)
			try {
				const itemMaps = await this.fetchItemMaps(vaultMap.id)
				this.report = await runVaultSync({
					client,
					privateKey,
					vaultMap,
					itemMaps,
					writer: writer ?? this.writer(),
					onProgress: (progress) => {
						this.progress = progress
					},
				})
				return this.report
			} catch (error) {
				this.error = runErrorCode(error)
				throw error
			} finally {
				unmark()
				this.running = false
			}
		},

		/**
		 * Claim the store for a run; a second run while one is going is refused.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
		 */
		startRun() {
			if (this.running) {
				throw Object.assign(new Error('A sync is already running'), {
					code: 'running',
				})
			}
			this.running = true
			this.error = null
			this.progress = null
		},
	},
})
