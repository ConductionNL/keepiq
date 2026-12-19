<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  The Sync Passwork dialog of a sync owner (passwork-sync 4.2, board
  keepiq/KqPassworkSync). The owner picks the Keepiq secret that holds the
  Passwork master password, opens Passwork in the browser, maps each vault to
  one of their team folders, and runs the sync. Passwork values are decrypted
  and encrypted again in this browser only; the master password never leaves it.

  States: loading, not linked (no source in Integriq, or no Integriq), not an
  owner, stopped (after cutover), set up, running and the report.

  @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
-->
<template>
	<CnDialog
		:name="t('keepiq', 'Sync Passwork')"
		:open="open"
		size="normal"
		@update:open="onUpdateOpen">
		<div class="passwork-sync" data-testid="passwork-sync-dialog">
			<NcNoteCard
				v-if="problemText"
				:type="phase === 'setup' ? 'error' : 'warning'"
				data-testid="passwork-sync-problem">
				<p>{{ problemText }}</p>
				<a
					v-if="problem === 'not-linked'"
					:href="integriqUrl"
					data-testid="passwork-sync-link-integriq">
					{{ t('keepiq', 'Link Passwork in Integriq') }}
				</a>
			</NcNoteCard>

			<p v-if="phase === 'loading'">
				{{ t('keepiq', 'Loading…') }}
			</p>

			<template v-if="phase === 'setup'">
				<div v-if="!unlocked" class="passwork-sync__unlock">
					<NcSelect
						v-model="masterSecret"
						:options="secretOptions"
						label="name"
						:inputLabel="
							t(
								'keepiq',
								'Secret that holds the Passwork master password',
							)
						"
						data-testid="passwork-sync-master-secret" />
					<NcButton
						:disabled="busy || !masterSecret"
						data-testid="passwork-sync-open"
						@click="unlock">
						{{ t('keepiq', 'Open Passwork') }}
					</NcButton>
				</div>

				<table
					v-else
					class="passwork-sync__vaults"
					data-testid="passwork-sync-vaults">
					<thead>
						<tr>
							<th scope="col">
								{{ t('keepiq', 'Passwork vault') }}
							</th>
							<th scope="col">
								{{ t('keepiq', 'Team folder') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr
							v-for="vault in vaults"
							:key="vault.id"
							:data-testid="`passwork-sync-vault-${vault.id}`">
							<td>{{ vault.name }}</td>
							<td>
								<NcSelect
									:modelValue="targetOf(vault.id)"
									:options="folderOptions"
									label="label"
									:inputLabel="
										t('keepiq', 'Team folder for {vault}', {
											vault: vault.name,
										})
									"
									@update:modelValue="
										setTarget(vault.id, $event)
									" />
							</td>
						</tr>
					</tbody>
				</table>
			</template>

			<p v-if="phase === 'running'" data-testid="passwork-sync-progress">
				{{ progressText }}
			</p>

			<div v-if="report" data-testid="passwork-sync-report">
				<h3>{{ t('keepiq', 'Last run') }}</h3>
				<ul class="passwork-sync__counts">
					<li v-for="row in reportRows" :key="row.key">
						{{ row.label }}: <strong>{{ row.value }}</strong>
					</li>
				</ul>
				<template v-if="report.failed.length">
					<h4>{{ t('keepiq', 'Failed items') }}</h4>
					<ul data-testid="passwork-sync-failed">
						<li
							v-for="row in report.failed"
							:key="row.vault + row.passworkItemId">
							{{ row.vault }} · {{ row.passworkItemId }}:
							{{ row.reason }}
						</li>
					</ul>
					<p>
						{{
							t(
								'keepiq',
								'Run the sync again to retry the failed items. Items that were written stay as they are.',
							)
						}}
					</p>
				</template>
			</div>
		</div>

		<template #actions>
			<NcButton data-testid="passwork-sync-close" @click="onUpdateOpen(false)">
				{{ t('keepiq', 'Close') }}
			</NcButton>
			<NcButton
				v-if="phase === 'setup' && unlocked"
				variant="primary"
				:disabled="busy || !mappedCount"
				data-testid="passwork-sync-run"
				@click="runSync">
				{{ t('keepiq', 'Sync now') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcNoteCard, NcSelect } from '@nextcloud/vue'
import { INTEGRIQ_CONNECTIONS_PATH } from '../services/connectionRegistry.js'
import { useFolderStore } from '../store/modules/folder.js'
import { usePassworkSyncStore } from '../store/modules/passworkSync.js'
import { useSecretStore } from '../store/modules/secret.js'
import { useTeamFolderStore } from '../store/modules/teamFolder.js'
import { createPassworkClient } from '../sync/passwork/client.js'
import { addReport, PROBLEM, syncProblem } from '../sync/passwork/syncProblem.js'

/**
 * Sync Passwork vaults into the owner's team folders. Emits `update:open`.
 */
export default {
	name: 'PassworkSyncDialog',

	components: {
		CnDialog,
		NcButton,
		NcNoteCard,
		NcSelect,
	},

	props: {
		/** Whether the dialog is open. */
		open: {
			type: Boolean,
			default: false,
		},

		/** The vault's secrets (`id`, `name`), to pick the master password secret from. */
		secrets: {
			type: Array,
			default: () => [],
		},

		/** Builds a Passwork client; tests pass a stub. */
		clientFactory: {
			type: Function,
			default: () => createPassworkClient(),
		},
	},

	emits: ['update:open'],

	data() {
		return {
			phase: 'loading',
			problem: null,
			busy: false,
			masterSecret: null,
			client: null,
			privateKey: null,
			unlocked: false,
			vaults: [],
			targets: {},
			report: null,
		}
	},

	computed: {
		/**
		 * The sync store.
		 *
		 * @return {object}
		 */
		store() {
			return usePassworkSyncStore()
		},

		/**
		 * Integriq's connections overview for Keepiq.
		 *
		 * @return {string}
		 */
		integriqUrl() {
			return generateUrl(INTEGRIQ_CONNECTIONS_PATH)
		},

		/**
		 * Secrets to pick the master password from.
		 *
		 * @return {Array<{id: string, name: string}>}
		 */
		secretOptions() {
			return this.secrets.filter((row) => row && row.id && row.name)
		},

		/**
		 * The owner's team folders, by team folder id, plus "Do not sync".
		 *
		 * @return {Array<{teamFolderId: string, label: string}>}
		 */
		folderOptions() {
			const names = Object.fromEntries(
				useFolderStore().folders.map((folder) => [folder.id, folder.name]),
			)
			return [
				{ teamFolderId: '', label: this.t('keepiq', 'Do not sync') },
				...useTeamFolderStore().owned.map((row) => ({
					teamFolderId: String(row.id),
					label: names[row.folderId] || row.folderId,
				})),
			]
		},

		/**
		 * How many vaults go to a team folder.
		 *
		 * @return {number}
		 */
		mappedCount() {
			return Object.values(this.targets).filter(Boolean).length
		},

		/**
		 * The message for the current problem, '' when there is none.
		 *
		 * @return {string}
		 */
		problemText() {
			const messages = {
				[PROBLEM.STOPPED]: this.t(
					'keepiq',
					'An administrator stopped the sync from Passwork. The synced secrets stay in their team folder.',
				),

				[PROBLEM.NOT_OWNER]: this.t(
					'keepiq',
					'Only a sync owner can sync Passwork. Ask an administrator to add you.',
				),

				[PROBLEM.NO_INTEGRIQ]: this.t(
					'keepiq',
					'Integriq is not available, so Keepiq cannot reach Passwork. As a fallback, import a Passwork JSON export with Import.',
				),

				[PROBLEM.NOT_LINKED]: this.t(
					'keepiq',
					'Passwork is not linked yet. Link your Passwork server and its API token to the passwork connection in Integriq. Without API access, import a Passwork JSON export with Import.',
				),

				[PROBLEM.WRONG_MASTER_PASSWORD]: this.t(
					'keepiq',
					'The master password does not open Passwork. Check the secret you picked. Nothing was read or written.',
				),

				[PROBLEM.SESSION_EXPIRED]: this.t(
					'keepiq',
					'The Passwork session expired and could not be renewed. Renew the API token in Integriq, then run the sync again: it resumes where it stopped.',
				),

				[PROBLEM.OTHER]: this.t(
					'keepiq',
					'Passwork could not be read. Run the sync again: it resumes where it stopped.',
				),
			}
			return this.problem ? messages[this.problem] || '' : ''
		},

		/**
		 * The running count.
		 *
		 * @return {string}
		 */
		progressText() {
			const progress = this.store.progress
			const done = progress
				? progress.created + progress.updated + progress.unchanged
				: 0
			return this.t('keepiq', 'Syncing. Items done so far: {count}', {
				count: done,
			})
		},

		/**
		 * The report counts as labelled rows.
		 *
		 * @return {Array<{key: string, label: string, value: number}>}
		 */
		reportRows() {
			if (!this.report) {
				return []
			}
			return [
				{ key: 'created', label: this.t('keepiq', 'Created') },
				{ key: 'updated', label: this.t('keepiq', 'Updated') },
				{ key: 'unchanged', label: this.t('keepiq', 'Unchanged') },
				{ key: 'trashed', label: this.t('keepiq', 'Moved to the trash') },
				{ key: 'attachments', label: this.t('keepiq', 'Attachments moved') },
			].map((row) => ({ ...row, value: this.report[row.key] }))
		},
	},

	watch: {
		open: {
			immediate: true,
			handler(value) {
				if (value) {
					this.load()
				}
			},
		},
	},

	methods: {
		/**
		 * Load the vault maps; a refusal tells which state to show.
		 *
		 * @return {Promise<void>}
		 */
		async load() {
			this.phase = 'loading'
			this.problem = null
			try {
				await this.store.fetchVaultMaps()
				this.phase = 'setup'
			} catch (error) {
				this.fail(error)
			}
		},

		/**
		 * Show a failed step. Stopped and not-an-owner end the dialog's work.
		 *
		 * @param {unknown} error What the step threw.
		 */
		fail(error) {
			this.problem = syncProblem(error)
			this.phase = [PROBLEM.STOPPED, PROBLEM.NOT_OWNER].includes(this.problem)
				? 'blocked'
				: 'setup'
		},

		/**
		 * Read the master password from its secret, open Passwork, list its vaults.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-browser-opens-passworks-keys-and-re-encrypts-for-keepiq-req-pws-004
		 * @return {Promise<void>}
		 */
		async unlock() {
			this.busy = true
			this.problem = null
			try {
				const secret = await useSecretStore().fetchSecret(
					this.masterSecret.id,
				)
				const client = this.clientFactory()
				const opened = await client.unlock(String(secret?.key ?? ''))
				this.vaults = await client.listVaults()
				this.client = client
				this.privateKey = opened.privateKey
				this.unlocked = true
				this.targets = Object.fromEntries(
					this.store.vaultMaps
						.filter((row) => row.enabled !== false)
						.map((row) => [
							String(row.passworkVaultId),
							row.teamFolderId,
						]),
				)
			} catch (error) {
				this.fail(error)
			} finally {
				this.busy = false
			}
		},

		/**
		 * The picked option of one vault.
		 *
		 * @param {string} vaultId The Passwork vault id.
		 * @return {object} The folder option.
		 */
		targetOf(vaultId) {
			const teamFolderId = this.targets[String(vaultId)] || ''
			return (
				this.folderOptions.find((row) => row.teamFolderId === teamFolderId)
				?? this.folderOptions[0]
			)
		},

		/**
		 * Pick the team folder of one vault.
		 *
		 * @param {string} vaultId The Passwork vault id.
		 * @param {{teamFolderId: string}|null} option The picked option.
		 */
		setTarget(vaultId, option) {
			this.targets = {
				...this.targets,
				[String(vaultId)]: option?.teamFolderId || '',
			}
		},

		/**
		 * Save the vault maps, then sync each mapped vault in turn.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
		 * @return {Promise<void>}
		 */
		async runSync() {
			this.busy = true
			this.problem = null
			this.phase = 'running'
			let total = null
			try {
				for (const vault of this.vaults) {
					const teamFolderId = this.targets[String(vault.id)] || ''
					if (teamFolderId === '') {
						await this.switchOff(String(vault.id))
						continue
					}
					const map = await this.store.saveVaultMap(String(vault.id), {
						teamFolderId,
						enabled: true,
					})
					const report = await this.store.run(map, {
						client: this.client,
						privateKey: this.privateKey,
					})
					total = addReport(total, report, vault.name)
					this.report = total
				}
				this.phase = 'setup'
			} catch (error) {
				this.report = total
				this.fail(error)
			} finally {
				this.busy = false
			}
		},

		/**
		 * Leave a vault out: a saved map is switched off under its folder,
		 * because the server needs a team folder on every map; an unsaved vault
		 * needs no write.
		 *
		 * @param {string} vaultId The Passwork vault id.
		 * @return {Promise<void>}
		 */
		async switchOff(vaultId) {
			const saved = this.store.vaultMaps.find(
				(row) => String(row.passworkVaultId) === vaultId,
			)
			if (!saved || saved.enabled === false) {
				return
			}
			await this.store.saveVaultMap(vaultId, {
				teamFolderId: saved.teamFolderId,
				enabled: false,
			})
		},

		/**
		 * Close the dialog. The opened Passwork session is dropped.
		 *
		 * @param {boolean} value The new open state.
		 */
		onUpdateOpen(value) {
			if (!value) {
				this.client = null
				this.privateKey = null
				this.unlocked = false
				this.$emit('update:open', false)
			}
		},
	},
}
</script>

<style scoped>
.passwork-sync {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.passwork-sync__unlock {
	display: flex;
	align-items: flex-end;
	gap: 8px;
}

.passwork-sync__vaults {
	width: 100%;
}

.passwork-sync__vaults th {
	text-align: start;
	color: var(--color-text-maxcontrast);
}

.passwork-sync__counts {
	display: flex;
	flex-wrap: wrap;
	gap: 16px;
}
</style>
