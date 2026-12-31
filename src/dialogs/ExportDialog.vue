<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Export dialog (secret-export-gdpr D1/D2, tasks §6.2). Two modes, with the
  encrypted backup visually primary:

  - Encrypted backup (.doriath-backup): a backup passphrase with a zxcvbn ≥ 3
    strength floor (submit disabled below it). Generated fully client-side
    (Argon2id + AES-256-GCM); the passphrase never reaches the server.
  - Plaintext CSV: gated by an explicit unencrypted-file warning that must be
    acknowledged, THEN fresh master-password re-entry (client-side proof of
    knowledge — verified by decrypting the private-key blob, never sent to the
    server), THEN download.

  Both modes support scope selection (whole vault or a folder subtree). The
  caller passes already-decrypted secrets + the folder list.

  @spec openspec/specs/secret-export/spec.md
-->
<template>
	<CnDialog
		:name="t('keepiq', 'Export vault')"
		:open="open"
		size="normal"
		@update:open="onUpdateOpen">
		<div class="export-dialog">
			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>

			<!-- Secrets that could not be decrypted are not in the file: say
			     how many before anything is written, and let the user choose
			     to continue or cancel (keepiq#794). -->
			<SkippedSecretsNotice
				v-if="skipped > 0"
				v-model:acknowledged="skippedAcknowledged"
				class="export-dialog__skipped"
				name="export"
				:skipped="skipped" />

			<!-- The export ban (admin-vault-policies §2.2): every file mode is
			     hidden; the personal data package stays available. -->
			<NcNoteCard
				v-if="exportBlocked"
				type="info"
				data-testid="export-blocked-by-policy">
				{{
					t(
						'keepiq',
						'Your organisation does not allow exporting your personal vault. Your personal data package in your settings stays available.',
					)
				}}
			</NcNoteCard>

			<template v-if="!exportBlocked">
				<fieldset class="export-dialog__modes">
					<legend>{{ t('keepiq', 'Export format') }}</legend>
					<NcCheckboxRadioSwitch
						:modelValue="mode"
						value="encrypted-backup"
						name="export-mode"
						type="radio"
						@update:modelValue="mode = $event">
						{{ t('keepiq', 'Encrypted backup (recommended)') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						:modelValue="mode"
						value="plaintext-csv"
						name="export-mode"
						type="radio"
						@update:modelValue="mode = $event">
						{{ t('keepiq', 'Plaintext CSV (unencrypted)') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						:modelValue="mode"
						value="cxf"
						name="export-mode"
						type="radio"
						data-testid="export-mode-cxf"
						@update:modelValue="mode = $event">
						{{
							t(
								'keepiq',
								'FIDO Credential Exchange (CXF, unencrypted)',
							)
						}}
					</NcCheckboxRadioSwitch>
				</fieldset>

				<!-- CXF unmapped-item report: shown BEFORE the download so the
			     user knows exactly what will not survive the round-trip
			     (cxf-import-export D4). -->
				<NcNoteCard
					v-if="mode === 'cxf' && cxfReport && cxfReport.unmapped.length"
					type="warning"
					data-testid="cxf-unmapped-report">
					<p>
						{{
							t(
								'keepiq',
								'The following will not survive a CXF export:',
							)
						}}
					</p>
					<ul>
						<li v-for="(entry, idx) in cxfReport.unmapped" :key="idx">
							{{ entry }}
						</li>
					</ul>
					<p>{{ t('keepiq', 'Export again to proceed anyway.') }}</p>
				</NcNoteCard>

				<NcSelect
					v-model="scopeKind"
					data-testid="export-scope-kind"
					:inputLabel="t('keepiq', 'Scope')"
					:options="scopeOptions"
					:reduce="(opt) => opt.value"
					:clearable="false">
					<!-- Plain labels in all three selects: the default option
					     splits a name of ten or more characters in two for
					     ellipsising, which also splits its accessible name. -->
					<template #option="option">
						<span class="export-dialog__option">{{ option.label }}</span>
					</template>
					<template #selected-option="option">
						<span class="export-dialog__option">{{ option.label }}</span>
					</template>
				</NcSelect>
				<NcSelect
					v-if="scopeKind === 'folders'"
					v-model="scopeFolderIds"
					data-testid="export-scope-folders"
					multiple
					:inputLabel="t('keepiq', 'Folders')"
					:options="folderOptions"
					:reduce="(opt) => opt.value">
					<template #option="option">
						<span class="export-dialog__option">{{ option.label }}</span>
					</template>
					<template #selected-option="option">
						<span class="export-dialog__option">{{ option.label }}</span>
					</template>
				</NcSelect>
				<NcSelect
					v-if="scopeKind === 'types' || scopeKind === 'folders'"
					v-model="scopeTypeIds"
					data-testid="export-scope-types"
					multiple
					:inputLabel="t('keepiq', 'Types')"
					:options="typeOptions"
					:reduce="(opt) => opt.value">
					<template #option="option">
						<span class="export-dialog__option">{{ option.label }}</span>
					</template>
					<template #selected-option="option">
						<span class="export-dialog__option">{{ option.label }}</span>
					</template>
				</NcSelect>
				<fieldset
					class="export-dialog__omit"
					data-testid="export-omit-fields">
					<legend>{{ t('keepiq', 'Leave out') }}</legend>
					<NcCheckboxRadioSwitch
						v-for="field in omitChoices"
						:key="field.value"
						v-model="omitFields"
						type="checkbox"
						:value="field.value"
						:data-testid="'export-omit-' + field.value">
						{{ field.label }}
					</NcCheckboxRadioSwitch>
				</fieldset>

				<!-- Encrypted backup path -->
				<div
					v-if="mode === 'encrypted-backup'"
					class="export-dialog__backup">
					<NcPasswordField
						v-model="passphrase"
						:label="t('keepiq', 'Backup passphrase')"
						@update:modelValue="onPassphraseInput" />
					<p class="export-dialog__hint">
						{{
							t(
								'keepiq',
								'Choose a strong passphrase and write it down. A backup is the one thing that survives a lost master password, but only if you remember its passphrase.',
							)
						}}
					</p>
					<p
						v-if="passphrase"
						class="export-dialog__strength"
						:class="'export-dialog__strength--' + passphraseScore">
						{{ strengthLabel }}
					</p>
					<!-- crypto-recovery-kit 2.2: the kit sits beside the backup -->
					<RecoveryKitPanel class="export-dialog__recovery-kit" />
				</div>

				<!-- Plaintext CSV or CXF path: warning -> ack -> re-auth. Each
			     names its own format (keepiq#749). -->
				<div v-else class="export-dialog__csv">
					<NcNoteCard
						type="warning"
						data-testid="export-plaintext-warning">
						{{
							mode === 'cxf'
								? t(
										'keepiq',
										'A CXF export is UNENCRYPTED. Every password and login will be readable as plain text in the downloaded file. Store it securely and delete it immediately after use.',
									)
								: t(
										'keepiq',
										'A CSV export is UNENCRYPTED. Every password and login will be readable as plain text in the downloaded file. Store it securely and delete it immediately after use.',
									)
						}}
					</NcNoteCard>
					<NcCheckboxRadioSwitch
						:modelValue="warningAcknowledged"
						@update:modelValue="warningAcknowledged = $event">
						{{
							t(
								'keepiq',
								'I understand the file is unencrypted and will delete it after use',
							)
						}}
					</NcCheckboxRadioSwitch>
					<NcPasswordField
						v-if="warningAcknowledged"
						v-model="masterPassword"
						:label="t('keepiq', 'Re-enter your master password')" />
				</div>
			</template>
		</div>

		<template #actions>
			<NcButton @click="onUpdateOpen(false)">
				{{ t('keepiq', 'Cancel') }}
			</NcButton>
			<NcButton
				variant="primary"
				:disabled="!canSubmit || loading"
				@click="onExport">
				{{ t('keepiq', 'Export') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcNoteCard,
	NcPasswordField,
	NcSelect,
} from '@nextcloud/vue'
import zxcvbn from 'zxcvbn'
import RecoveryKitPanel from '../components/RecoveryKitPanel.vue'
import SkippedSecretsNotice from '../components/SkippedSecretsNotice.vue'
import { buildScope, serializerOptions } from '../export/exportScope.js'
import exportSourceProps from '../mixins/exportSourceProps.js'
import exportStoreDialog from '../mixins/exportStoreDialog.js'
import masterPasswordCheck from '../mixins/masterPasswordCheck.js'
import { fetchPolicy, resetPolicyCache } from '../policy/policy.js'
import { useSecretTypeStore } from '../store/modules/secretType.js'

/** The zxcvbn score floor for a backup passphrase (D1). */
const PASSPHRASE_FLOOR = 3

export default {
	name: 'ExportDialog',
	components: {
		RecoveryKitPanel,
		SkippedSecretsNotice,
		CnDialog,
		NcButton,
		NcNoteCard,
		NcSelect,
		NcPasswordField,
		NcCheckboxRadioSwitch,
	},

	mixins: [exportSourceProps, exportStoreDialog, masterPasswordCheck],

	props: {
		/** The items selected on the list, for an export of just those. */
		selectedIds: {
			type: Array,
			default: () => [],
		},

		/** The scope the dialog opens on: `vault`, or `selection` from the bulk strip. */
		initialScope: {
			type: String,
			default: 'vault',
		},
	},

	emits: ['update:open'],
	data() {
		return {
			mode: 'encrypted-backup',
			passphrase: '',
			passphraseScore: 0,
			masterPassword: '',
			warningAcknowledged: false,
			/** Whether the user chose to export without the skipped secrets. */
			skippedAcknowledged: false,
			/** What the export covers: vault, folders, types or selection. */
			scopeKind: 'vault',
			/** The folders chosen when scopeKind is folders. */
			scopeFolderIds: [],
			/** The types chosen when scopeKind is types, or to narrow chosen folders. */
			scopeTypeIds: [],
			/** The fields to leave out (OMITTABLE_FIELDS). */
			omitFields: [],
			error: null,
			/** CXF pre-download unmapped-item report (null = not built yet). */
			cxfReport: null,
			/** Whether the export ban applies to this user (admin-vault-policies). */
			exportBlocked: false,
		}
	},

	computed: {
		/**
		 * typeId → type-name map for the CXF export mapping.
		 *
		 * @spec openspec/specs/cxf-import-export/spec.md#requirement-cxf-entity-to-keepiq-type-mapping
		 */
		typeNamesById() {
			return Object.fromEntries(
				useSecretTypeStore().types.map((type) => [type.id, type.name]),
			)
		},

		/**
		 * The scope selector options: the whole vault plus each folder.
		 *
		 * @return {Array<object>}
		 * @spec openspec/specs/secret-export/spec.md
		 */
		scopeOptions() {
			const opts = [
				{ label: this.t('keepiq', 'Entire vault'), value: 'vault' },
				{ label: this.t('keepiq', 'Chosen folders'), value: 'folders' },
				{ label: this.t('keepiq', 'Chosen types'), value: 'types' },
			]
			if (this.selectedIds.length > 0) {
				opts.push({
					label: this.t('keepiq', 'Selected items ({count})', {
						count: this.selectedIds.length,
					}),
					value: 'selection',
				})
			}
			return opts
		},

		/**
		 * The folders to choose from.
		 *
		 * @return {Array<object>}
		 * @spec openspec/specs/export-selection-and-restore/spec.md#requirement-choose-what-an-export-contains
		 */
		folderOptions() {
			return this.folders.map((folder) => ({
				label: folder.name,
				value: folder.id,
			}))
		},

		/**
		 * The types to choose from.
		 *
		 * @return {Array<object>}
		 * @spec openspec/specs/export-selection-and-restore/spec.md#requirement-choose-what-an-export-contains
		 */
		typeOptions() {
			return useSecretTypeStore().types.map((type) => ({
				label: type.label || type.name,
				value: type.id,
			}))
		},

		/**
		 * The fields a user can leave out.
		 *
		 * @return {Array<object>}
		 * @spec openspec/specs/export-selection-and-restore/spec.md#requirement-choose-what-an-export-contains
		 */
		omitChoices() {
			return [
				{ label: this.t('keepiq', 'Usernames'), value: 'login' },
				{
					label: this.t('keepiq', 'Additional fields'),
					value: 'additionalFields',
				},
				{ label: this.t('keepiq', 'Authenticator seeds'), value: 'totp' },
			]
		},

		/**
		 * The serializer options: the types, so the file names them, and the fields left out.
		 *
		 * @return {object}
		 * @spec openspec/specs/export-selection-and-restore/spec.md#requirement-a-restored-backup-keeps-types-and-row-positions
		 */
		exportOptions() {
			return serializerOptions(useSecretTypeStore().types, this.omitFields)
		},

		/**
		 * The live passphrase-strength feedback label.
		 *
		 * @return {string}
		 * @spec openspec/specs/secret-export/spec.md
		 */
		strengthLabel() {
			if (this.passphraseScore >= PASSPHRASE_FLOOR) {
				return this.t('keepiq', 'Passphrase strength: strong enough')
			}
			return this.t(
				'keepiq',
				'Passphrase too weak. Choose a longer, less predictable passphrase',
			)
		},

		/**
		 * Whether the export may be submitted: when secrets could not be
		 * decrypted the user must first choose to continue without them; backup
		 * needs a passphrase at/above the strength floor; plaintext CSV needs the
		 * warning acknowledged and a master password entered.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/secret-export/spec.md
		 * @spec openspec/specs/export-selection-and-restore/spec.md#requirement-nothing-is-left-out-of-an-export-in-silence
		 */
		canSubmit() {
			if (this.exportBlocked) {
				return false
			}
			if (this.skipped > 0 && !this.skippedAcknowledged) {
				return false
			}
			if (this.mode === 'encrypted-backup') {
				return (
					this.passphrase.length > 0
					&& this.passphraseScore >= PASSPHRASE_FLOOR
				)
			}
			// Plaintext CSV: warning acknowledged + a master password entered.
			return this.warningAcknowledged && this.masterPassword.length > 0
		},
	},

	watch: {
		/**
		 * @spec openspec/specs/cxf-import-export/spec.md#requirement-unmapped-item-report
		 */
		mode() {
			// A mode switch invalidates the CXF pre-download report.
			this.cxfReport = null
		},

		/**
		 * Read the export ban again each time the dialog opens. The dialog is
		 * mounted with the vault page, and the page's cached policy can predate
		 * a ban an administrator switched on during this session.
		 *
		 * @param {boolean} open Whether the dialog is open now.
		 * @return {Promise<void>}
		 * @spec openspec/specs/vault-policies/spec.md#requirement-personal-vault-export-can-be-blocked
		 * @spec openspec/specs/export-selection-and-restore/spec.md#requirement-choose-what-an-export-contains
		 */
		async open(open) {
			if (open !== true) {
				return
			}
			// Opened from the bulk strip, the export starts on the selection.
			this.scopeKind =
				this.initialScope === 'selection' && this.selectedIds.length > 0
					? 'selection'
					: 'vault'
			resetPolicyCache()
			this.exportBlocked =
				(await fetchPolicy())?.vault_export_disabled === true
		},
	},

	/**
	 * Read whether the export ban applies, so the blocked modes are hidden
	 * before anything is decrypted.
	 *
	 * @return {Promise<void>}
	 * @spec openspec/specs/vault-policies/spec.md#requirement-personal-vault-export-can-be-blocked
	 */
	async created() {
		this.exportBlocked = (await fetchPolicy())?.vault_export_disabled === true
	},

	methods: {
		/**
		 * Recompute the live zxcvbn passphrase score on each keystroke.
		 *
		 * @return {void}
		 * @spec openspec/specs/secret-export/spec.md
		 */
		onPassphraseInput() {
			this.passphraseScore = this.passphrase
				? zxcvbn(this.passphrase).score
				: 0
		},

		/**
		 * Build the scope selector for the store action.
		 *
		 * @return {object}
		 * @spec openspec/specs/secret-export/spec.md
		 */
		buildScope() {
			return buildScope({
				kind: this.scopeKind,
				folderIds: this.scopeFolderIds,
				typeIds: this.scopeTypeIds,
				secretIds: this.selectedIds,
			})
		},

		/**
		 * Run the chosen export. Plaintext CSV is gated by a client-side
		 * master-password re-auth before the store action runs.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/secret-export/spec.md
		 * @spec openspec/specs/export-selection-and-restore/spec.md#requirement-nothing-is-left-out-of-an-export-in-silence
		 */
		async onExport() {
			this.error = null
			// Nothing is written until the user chose to continue without the
			// secrets that could not be decrypted (keepiq#794).
			if (this.skipped > 0 && !this.skippedAcknowledged) {
				return
			}
			try {
				if (await this.runExport(this.buildScope())) {
					this.reset()
					this.$emit('update:open', false)
				}
			} catch (e) {
				this.showExportFailure(e)
			}
		},

		/**
		 * Write the chosen export. A plaintext one first takes a fresh
		 * master-password re-auth.
		 *
		 * @param {object} scope The scope selector.
		 * @return {Promise<boolean>} Whether the file was written; false when
		 *   the re-auth failed or the CXF report is shown first.
		 * @spec openspec/specs/secret-export/spec.md
		 */
		async runExport(scope) {
			if (this.mode === 'encrypted-backup') {
				await this.exportStore.exportBackup({
					secrets: this.secrets,
					folders: this.folders,
					passphrase: this.passphrase,
					scope,
					options: this.exportOptions,
				})
				return true
			}
			if (!(await this.masterPasswordVerified())) {
				return false
			}
			if (this.mode === 'cxf') {
				return this.exportCxf(scope)
			}
			await this.exportStore.exportCsv(
				this.secrets,
				this.folders,
				scope,
				this.exportOptions,
			)
			return true
		},

		/**
		 * Write a CXF export. The first pass builds and shows the
		 * unmapped-item report BEFORE any download (cxf-import-export D4); the
		 * second pass (or a clean report) proceeds to the download.
		 *
		 * @param {object} scope The scope selector.
		 * @return {Promise<boolean>} Whether the file was written.
		 * @spec openspec/specs/cxf-import-export/spec.md#requirement-cxf-entity-to-keepiq-type-mapping
		 */
		async exportCxf(scope) {
			if (this.cxfReport === null && (await this.showCxfReport(scope))) {
				return false
			}
			await this.exportStore.exportCxf(this.secrets, this.folders, scope, {
				...this.exportOptions,
				typeNamesById: this.typeNamesById,
			})
			return true
		},

		/**
		 * Build the CXF report without downloading, and keep it to show when
		 * it lists items it cannot map.
		 *
		 * @param {object} scope The scope selector.
		 * @return {Promise<boolean>} Whether the report is shown.
		 * @spec openspec/specs/cxf-import-export/spec.md#requirement-cxf-entity-to-keepiq-type-mapping
		 */
		async showCxfReport(scope) {
			const report = await this.exportStore.exportCxf(
				this.secrets,
				this.folders,
				scope,
				{ typeNamesById: this.typeNamesById, dryRun: true },
			)
			if (report.unmapped.length > 0) {
				this.cxfReport = report
				return true
			}
			return false
		},

		/**
		 * Show why the export failed. The server refuses the report under the
		 * export ban, which aborts the download; show the policy instead of a
		 * raw error.
		 *
		 * @param {Error|object} e The failure.
		 * @return {void}
		 * @spec openspec/specs/vault-policies/spec.md#requirement-personal-vault-export-can-be-blocked
		 */
		showExportFailure(e) {
			if (e?.response?.data?.code === 'export_disabled_by_policy') {
				this.exportBlocked = true
				return
			}
			this.error =
				this.exportStore.error
				|| (e && e.message)
				|| this.t('keepiq', 'Export failed')
		},

		/**
		 * Reset the dialog to its initial state (no plaintext retained).
		 *
		 * @return {void}
		 * @spec openspec/specs/secret-export/spec.md
		 */
		reset() {
			this.mode = 'encrypted-backup'
			this.passphrase = ''
			this.passphraseScore = 0
			this.masterPassword = ''
			this.warningAcknowledged = false
			this.skippedAcknowledged = false
			this.scopeKind = 'vault'
			this.scopeFolderIds = []
			this.scopeTypeIds = []
			this.omitFields = []
			this.error = null
			this.cxfReport = null
		},
	},
}
</script>

<style scoped>
.export-dialog__recovery-kit {
	margin-block-start: calc(var(--default-grid-baseline) * 4);
}

.export-dialog {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 8px 4px;
	min-width: 320px;
}

.export-dialog__option {
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.export-dialog__skipped {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.export-dialog__modes {
	border: none;
	margin: 0;
	padding: 0;
}

.export-dialog__hint {
	color: var(--color-text-maxcontrast);
	font-size: 0.85em;
}

.export-dialog__strength--0,
.export-dialog__strength--1,
.export-dialog__strength--2 {
	color: var(--color-error-text);
}

.export-dialog__strength--3,
.export-dialog__strength--4 {
	color: var(--color-success-text);
}
</style>
