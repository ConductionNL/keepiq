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
		:open="visible"
		size="normal"
		@update:open="onUpdateOpen">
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
						:filterable="false"
						label="name"
						:inputLabel="
							t(
								'keepiq',
								'Secret that holds the Passwork master password',
							)
						"
						data-testid="passwork-sync-master-secret"
						@search="searchSecrets" />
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
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcNoteCard, NcSelect } from '@nextcloud/vue'
import { INTEGRIQ_CONNECTIONS_PATH } from '../services/connectionRegistry.js'
import { useFolderStore } from '../store/modules/folder.js'
import { usePassworkSyncStore } from '../store/modules/passworkSync.js'
import { useSecretStore } from '../store/modules/secret.js'
import { useTeamFolderStore } from '../store/modules/teamFolder.js'
import { createPassworkClient } from '../sync/passwork/client.js'
import {
	addReport,
	PROBLEM,
	PROBLEM_MESSAGES,
	syncProblem,
} from '../sync/passwork/syncProblem.js'

/** The problems after which the dialog has nothing left to offer. */
const BLOCKING = [PROBLEM.STOPPED, PROBLEM.NOT_OWNER]

/**
 * Sync Passwork vaults into the owner's team folders. Opens from the `open`
 * prop or from `show()`; emits `update:open` when it closes.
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
		/** Whether the dialog is open; `show()` opens it too. */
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
			visible: this.open,
			phase: 'loading',
			problem: null,
			busy: false,
			masterSecret: null,
			found: null,
			searchSeq: 0,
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
		 * @spec exclude Store-ref passthrough: returns the Pinia sync store.
		 */
		store() {
			return usePassworkSyncStore()
		},

		/**
		 * @spec exclude URL passthrough: Integriq's connections overview for Keepiq.
		 */
		integriqUrl() {
			return generateUrl(INTEGRIQ_CONNECTIONS_PATH)
		},

		/**
		 * Secrets to pick the master password from: the vault's search answer
		 * once the owner types, else the secrets the vault list shows.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-browser-opens-passworks-keys-and-re-encrypts-for-keepiq-req-pws-004
		 */
		secretOptions() {
			return (this.found ?? this.secrets).filter(
				(row) => row && row.id && row.name,
			)
		},

		/**
		 * The owner's team folders, by team folder id, plus "Do not sync".
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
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
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
		 */
		mappedCount() {
			return Object.values(this.targets).filter(Boolean).length
		},

		/**
		 * The message for the current problem, '' when there is none.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
		 */
		problemText() {
			const message = this.problem ? PROBLEM_MESSAGES[this.problem] : null
			return message ? message(this.t) : ''
		},

		/**
		 * The running count.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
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
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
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
		/**
		 * Follow the `open` prop.
		 *
		 * @param {boolean} value Whether the dialog is open.
		 * @spec exclude Prop passthrough: copies the open prop into local state.
		 */
		open(value) {
			this.visible = value
		},

		visible: {
			immediate: true,
			/**
			 * Load the vault maps each time the dialog opens.
			 *
			 * @param {boolean} value Whether the dialog is open.
			 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
			 */
			handler(value) {
				if (value) {
					this.load()
				}
			},
		},
	},

	methods: {
		/**
		 * Open the dialog (from the vault list toolbar).
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
		 */
		show() {
			this.visible = true
		},

		/**
		 * Load the vault maps; a refusal tells which state to show.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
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
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
		 */
		fail(error) {
			this.problem = syncProblem(error)
			this.phase = BLOCKING.includes(this.problem) ? 'blocked' : 'setup'
		},

		/**
		 * Run one step with the busy flag; a failure shows its problem.
		 *
		 * @param {function(): Promise<void>} step The step.
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
		 * @return {Promise<void>}
		 */
		async busyStep(step) {
			this.busy = true
			this.problem = null
			try {
				await step()
			} catch (error) {
				this.fail(error)
			} finally {
				this.busy = false
			}
		},

		/**
		 * Search the whole vault for the master password secret. The list
		 * the dialog is given holds one page only, so a secret on another
		 * page could not be picked otherwise. Until the server answers, the
		 * given list is narrowed by name, so no unrelated secret is offered;
		 * an answer that arrives after a newer search is dropped.
		 *
		 * @param {string} term What the owner typed.
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-browser-opens-passworks-keys-and-re-encrypts-for-keepiq-req-pws-004
		 * @return {Promise<void>}
		 */
		async searchSecrets(term) {
			const seq = ++this.searchSeq
			const search = String(term ?? '').trim()
			if (search === '') {
				this.found = null
				return
			}
			const needle = search.toLowerCase()
			this.found = this.secrets.filter((row) =>
				String(row?.name ?? '')
					.toLowerCase()
					.includes(needle),
			)
			try {
				const response = await axios.get(
					generateUrl('/apps/keepiq/api/v1/secrets'),
					{ params: { search, limit: 20 } },
				)
				if (seq === this.searchSeq) {
					this.found = response.data?.items ?? []
				}
			} catch {
				// The narrowed list stays: it is all the dialog can offer.
			}
		},

		/**
		 * Read the master password from its secret, open Passwork, list its vaults.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-browser-opens-passworks-keys-and-re-encrypts-for-keepiq-req-pws-004
		 * @return {Promise<void>}
		 */
		async unlock() {
			await this.busyStep(async () => {
				const secret = await useSecretStore().fetchSecret(
					this.masterSecret.id,
				)
				const client = this.clientFactory()
				const opened = await client.unlock(String(secret?.key ?? ''))
				this.vaults = await client.listVaults()
				this.client = client
				this.privateKey = opened.privateKey
				this.unlocked = true
				this.prefillTargets()
			})
		},

		/**
		 * Start from the team folders the saved vault maps name.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
		 */
		prefillTargets() {
			this.targets = Object.fromEntries(
				this.store.vaultMaps
					.filter((row) => row.enabled !== false)
					.map((row) => [String(row.passworkVaultId), row.teamFolderId]),
			)
		},

		/**
		 * The picked option of one vault.
		 *
		 * @param {string} vaultId The Passwork vault id.
		 * @return {object} The folder option.
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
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
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
		 */
		setTarget(vaultId, option) {
			this.targets = {
				...this.targets,
				[String(vaultId)]: option?.teamFolderId || '',
			}
		},

		/**
		 * Save the vault maps, then sync each mapped vault in turn. A run that
		 * breaks off keeps the report of the vaults it finished.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
		 * @return {Promise<void>}
		 */
		async runSync() {
			this.phase = 'running'
			this.report = null
			await this.busyStep(async () => {
				for (const vault of this.vaults) {
					await this.syncVault(vault)
				}
				this.phase = 'setup'
			})
		},

		/**
		 * Sync one vault, or leave it out when it has no team folder.
		 *
		 * @param {{id: string, name: string}} vault The Passwork vault.
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
		 * @return {Promise<void>}
		 */
		async syncVault(vault) {
			const vaultId = String(vault.id)
			const teamFolderId = this.targets[vaultId] || ''
			if (teamFolderId === '') {
				await this.switchOff(vaultId)
				return
			}
			const report = await this.runMapped(vaultId, teamFolderId)
			this.report = addReport(this.report, { report, vault: vault.name })
		},

		/**
		 * Save the vault's map to its team folder and sync it.
		 *
		 * @param {string} vaultId The Passwork vault id.
		 * @param {string} teamFolderId The team folder it lands in.
		 * @return {Promise<object>} The vault's run report.
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
		 */
		async runMapped(vaultId, teamFolderId) {
			const map = await this.store.saveVaultMap(vaultId, {
				teamFolderId,
				enabled: true,
			})
			return this.store.run(map, {
				client: this.client,
				privateKey: this.privateKey,
			})
		},

		/**
		 * Leave a vault out: a saved map is switched off under its folder,
		 * because the server needs a team folder on every map; an unsaved vault
		 * needs no write.
		 *
		 * @param {string} vaultId The Passwork vault id.
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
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
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-browser-opens-passworks-keys-and-re-encrypts-for-keepiq-req-pws-004
		 */
		onUpdateOpen(value) {
			if (!value) {
				this.client = null
				this.privateKey = null
				this.unlocked = false
				this.visible = false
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
