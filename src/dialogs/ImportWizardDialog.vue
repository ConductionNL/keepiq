<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Import wizard dialog (secret-import D1/D4/D5/D6/D8, tasks §4). A stepper:

    pick → mapping preview → folder mapping → duplicates → commit → summary

  The file is read entirely in the browser (FileReader); plaintext rows never
  leave the page. KDBX binaries are detected on pick and rejected with guidance.
  Sensitive cells are masked with per-cell reveal. The vault must be unlocked
  (CryptoKey in session) to start — a locked vault shows a lock guard and the
  wizard reads nothing. Closing the wizard resets the store, releasing every
  plaintext row (encryption-suites Session Mechanism).

  @spec openspec/specs/secret-import/spec.md
-->
<template>
	<CnDialog
		:name="t('keepiq', 'Import secrets')"
		:open="open"
		size="large"
		@update:open="onUpdateOpen">
		<div class="import-wizard">
			<NcNoteCard v-if="locked" type="warning">
				{{ t('keepiq', 'Unlock the vault before importing secrets.') }}
			</NcNoteCard>

			<NcNoteCard v-else-if="store.error" type="error">
				{{ store.error }}
			</NcNoteCard>

			<!-- Step: file pick + format select -->
			<div v-if="!locked && store.step === 'pick'" class="import-wizard__pick">
				<NcSelect
					v-model="format"
					:inputLabel="t('keepiq', 'Source format')"
					:options="formatOptions"
					:reduce="(opt) => opt.value"
					:clearable="false">
					<!-- A plain label: the default option splits a name of ten or
					     more characters in two for ellipsising, which renders
					     "Generic CSV" as "Generi c CSV". -->
					<template #option="option">
						<span class="import-wizard__format">{{ option.label }}</span>
					</template>
					<template #selected-option="option">
						<span class="import-wizard__format">{{ option.label }}</span>
					</template>
				</NcSelect>

				<NcPasswordField
					v-if="requiresPassphrase"
					v-model="passphrase"
					:label="t('keepiq', 'Backup passphrase')" />

				<label class="import-wizard__file">
					<span>{{ t('keepiq', 'Choose a file to import') }}</span>
					<input
						ref="fileInput"
						type="file"
						data-testid="import-file"
						@change="onFilePicked" />
				</label>

				<NcNoteCard v-if="kdbxDetected" type="error">
					{{
						t(
							'keepiq',
							'KDBX files are not supported. In KeePass, choose File → Export → KeePass XML (2.x) and import the resulting XML file instead.',
						)
					}}
				</NcNoteCard>
			</div>

			<!-- Step: mapping preview -->
			<div v-else-if="store.step === 'mapping'" class="import-wizard__mapping">
				<p>
					{{
						n(
							'keepiq',
							'{count} row parsed. Review the field mapping before importing.',
							'{count} rows parsed. Review the field mapping before importing.',
							store.rows.length,
							{ count: store.rows.length },
						)
					}}
				</p>

				<ColumnMapping v-if="store.adjustableMapping" />

				<table class="import-wizard__preview">
					<thead>
						<tr>
							<th scope="col">
								{{ t('keepiq', 'Name') }}
							</th>
							<th scope="col">
								{{ t('keepiq', 'URL') }}
							</th>
							<th scope="col">
								{{ t('keepiq', 'Login') }}
							</th>
							<th scope="col">
								{{ t('keepiq', 'Password') }}
							</th>
							<th scope="col">
								{{ t('keepiq', 'Folder') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="row in previewRows" :key="row.sourceRow">
							<td>
								{{ row.name }}
								<LoginExtrasMarkers :secret="row" />
							</td>
							<td>{{ row.url }}</td>
							<td>
								{{ mask(row.login, row.sourceRow + '-login') }}
								<NcButton
									v-if="row.login"
									variant="tertiary"
									:aria-label="
										revealLabel(row.sourceRow + '-login')
									"
									:data-testid="`import-reveal-${row.sourceRow}-login`"
									@click="toggleReveal(row.sourceRow + '-login')">
									{{
										revealed[row.sourceRow + '-login']
											? t('keepiq', 'Hide')
											: t('keepiq', 'Show')
									}}
								</NcButton>
							</td>
							<td>
								{{ mask(row.password, row.sourceRow + '-pass') }}
								<NcButton
									v-if="row.password"
									variant="tertiary"
									:aria-label="
										revealLabel(row.sourceRow + '-pass')
									"
									:data-testid="`import-reveal-${row.sourceRow}-pass`"
									@click="toggleReveal(row.sourceRow + '-pass')">
									{{
										revealed[row.sourceRow + '-pass']
											? t('keepiq', 'Hide')
											: t('keepiq', 'Show')
									}}
								</NcButton>
							</td>
							<td>{{ row.folder }}</td>
						</tr>
					</tbody>
				</table>

				<NcNoteCard v-if="store.rejected.length" type="warning">
					{{
						n(
							'keepiq',
							'{count} row was rejected and will be listed in the summary.',
							'{count} rows were rejected and will be listed in the summary.',
							store.rejected.length,
							{ count: store.rejected.length },
						)
					}}
				</NcNoteCard>
			</div>

			<!-- Step: folder mapping -->
			<div v-else-if="store.step === 'folders'" class="import-wizard__folders">
				<fieldset
					class="import-wizard__destination"
					data-testid="import-destination">
					<legend>
						{{ t('keepiq', 'Where should the import land?') }}
					</legend>
					<NcCheckboxRadioSwitch
						:modelValue="destinationChoice"
						type="radio"
						name="import-destination"
						value="hierarchy"
						data-testid="import-destination-hierarchy"
						@update:modelValue="destinationChoice = $event">
						{{ t('keepiq', 'Keep the source folders in my own vault') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						:modelValue="destinationChoice"
						type="radio"
						name="import-destination"
						value="one-folder"
						data-testid="import-destination-one-folder"
						@update:modelValue="destinationChoice = $event">
						{{ t('keepiq', 'Import everything under one new folder') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						v-if="store.teamFolderVaults.length > 0"
						:modelValue="destinationChoice"
						type="radio"
						name="import-destination"
						value="team-folders"
						data-testid="import-destination-team-folders"
						@update:modelValue="destinationChoice = $event">
						{{
							t(
								'keepiq',
								'Import each Passwork vault as a team folder',
							)
						}}
					</NcCheckboxRadioSwitch>
				</fieldset>
				<p class="import-wizard__hint">
					{{
						t(
							'keepiq',
							'Source folders are created beneath your vault, preserving their hierarchy. Existing folders with the same name are reused.',
						)
					}}
				</p>
				<VaultTeamFolders
					v-if="
						store.teamFolderVaults.length > 0
						&& destinationChoice === 'team-folders'
					" />
			</div>

			<!-- Step: duplicates -->
			<div
				v-else-if="store.step === 'duplicates'"
				class="import-wizard__duplicates">
				<template v-if="store.duplicates.length">
					<p>
						{{
							n(
								'keepiq',
								'{count} row matches an existing secret.',
								'{count} rows match an existing secret.',
								store.duplicates.length,
								{
									count: store.duplicates.length,
								},
							)
						}}
					</p>
					<div class="import-wizard__bulk">
						<NcButton @click="store.resolveAllDuplicates('skip')">
							{{ t('keepiq', 'Skip all') }}
						</NcButton>
						<NcButton @click="store.resolveAllDuplicates('copy')">
							{{ t('keepiq', 'Import all as copies') }}
						</NcButton>
					</div>
					<table class="import-wizard__preview">
						<thead>
							<tr>
								<th scope="col">
									{{ t('keepiq', 'Name') }}
								</th>
								<th scope="col">
									{{ t('keepiq', 'URL') }}
								</th>
								<th scope="col">
									{{ t('keepiq', 'Resolution') }}
								</th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="dup in store.duplicates" :key="dup.sourceRow">
								<td>
									{{ dup.name }}
									<LoginExtrasMarkers :secret="dup" />
								</td>
								<td>{{ dup.url }}</td>
								<td>
									<NcSelect
										:modelValue="
											store.duplicateResolutions[dup.sourceRow]
										"
										:inputLabel="t('keepiq', 'Resolution')"
										:options="resolutionOptions"
										:reduce="(opt) => opt.value"
										:clearable="false"
										@update:modelValue="
											store.resolveDuplicate(
												dup.sourceRow,
												$event,
											)
										" />
								</td>
							</tr>
						</tbody>
					</table>
				</template>
				<NcEmptyContent v-else :name="t('keepiq', 'No duplicates found')" />
			</div>

			<!-- Step: commit progress -->
			<div v-else-if="store.step === 'commit'" class="import-wizard__commit">
				<NcLoadingIcon :size="32" />
				<p>
					{{
						t(
							'keepiq',
							'Encrypting and importing… {done} of {total} batches.',
							{
								done: store.committedChunks,
								total: store.totalChunks,
							},
						)
					}}
				</p>
			</div>

			<!-- Step: summary -->
			<div v-else-if="store.step === 'summary'" class="import-wizard__summary">
				<ul>
					<li>
						{{
							t('keepiq', 'Imported: {n}', {
								n: store.summary.imported,
							})
						}}
					</li>
					<li>
						{{
							t('keepiq', 'Skipped duplicates: {n}', {
								n: store.summary.skippedDuplicates,
							})
						}}
					</li>
					<li>
						{{
							t('keepiq', 'Rejected: {n}', {
								n: store.summary.rejected,
							})
						}}
					</li>
					<li>
						{{
							t('keepiq', 'Folders created: {n}', {
								n: store.summary.foldersCreated,
							})
						}}
					</li>
					<li v-if="store.summary.teamFolders">
						{{
							t('keepiq', 'Team folders shared: {n}', {
								n: store.summary.teamFolders,
							})
						}}
					</li>
					<li
						v-if="store.summary.teamFolderFailures?.length"
						data-testid="import-team-folder-failures">
						{{
							t(
								'keepiq',
								'Sharing as a team folder failed for: {names}',
								{
									names: store.summary.teamFolderFailures.join(
										', ',
									),
								},
							)
						}}
					</li>
					<li
						v-for="placed in store.summary.vaultPlacements || []"
						:key="'vault-' + placed.vault"
						data-testid="import-vault-placement">
						{{ placementText(placed) }}
					</li>
				</ul>
				<template v-if="store.summary.rejectedRows.length">
					<h4>{{ t('keepiq', 'Rejected rows') }}</h4>
					<table class="import-wizard__preview">
						<thead>
							<tr>
								<th scope="col">
									{{ t('keepiq', 'Row') }}
								</th>
								<th scope="col">
									{{ t('keepiq', 'Name') }}
								</th>
								<th scope="col">
									{{ t('keepiq', 'Reason') }}
								</th>
							</tr>
						</thead>
						<tbody>
							<tr
								v-for="r in store.summary.rejectedRows"
								:key="r.sourceRow + '-' + r.reason">
								<td>{{ r.sourceRow }}</td>
								<td>{{ r.name }}</td>
								<td>{{ r.reason }}</td>
							</tr>
						</tbody>
					</table>
					<NcButton @click="downloadRejected">
						{{ t('keepiq', 'Download rejected rows') }}
					</NcButton>
				</template>
			</div>
		</div>

		<template #actions>
			<NcButton @click="onUpdateOpen(false)">
				{{
					store.step === 'summary'
						? t('keepiq', 'Close')
						: t('keepiq', 'Cancel')
				}}
			</NcButton>
			<NcButton v-if="canGoBack" :disabled="store.loading" @click="back">
				{{ t('keepiq', 'Back') }}
			</NcButton>
			<NcButton
				v-if="store.step !== 'commit' && store.step !== 'summary'"
				variant="primary"
				:disabled="!canProceed || store.loading"
				@click="next">
				{{ nextLabel }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcEmptyContent,
	NcLoadingIcon,
	NcNoteCard,
	NcPasswordField,
	NcSelect,
} from '@nextcloud/vue'
import ColumnMapping from '../components/import/ColumnMapping.vue'
import VaultTeamFolders from '../components/import/VaultTeamFolders.vue'
import LoginExtrasMarkers from '../components/LoginExtrasMarkers.vue'
import { isKdbx } from '../import/model.js'
import { listParsers } from '../import/parserRegistry.js'
import {
	DESTINATION_EXISTING,
	DESTINATION_NONE,
} from '../import/vaultDestinations.js'
import { useVaultSharingStore } from '../import/vaultTeamFolders.js'
import { useImportStore } from '../store/modules/import.js'
import { useSessionStore } from '../store/modules/session.js'

import '../import/parsers/index.js'

/**
 * The import wizard: a six-step stepper over the client-side import pipeline.
 */
export default {
	name: 'ImportWizardDialog',

	components: {
		ColumnMapping,
		LoginExtrasMarkers,
		NcButton,
		NcCheckboxRadioSwitch,
		CnDialog,
		NcEmptyContent,
		NcLoadingIcon,
		NcNoteCard,
		NcPasswordField,
		NcSelect,
		VaultTeamFolders,
	},

	props: {
		/** Whether the dialog is open. */
		open: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['update:open', 'imported'],

	data() {
		return {
			store: useImportStore(),
			session: useSessionStore(),
			format: 'csv',
			passphrase: '',
			kdbxDetected: false,
			underOneFolder: false,
			/** The picked file's name, for the one-folder import (keepiq#749). */
			sourceName: '',
			revealed: {},
		}
	},

	computed: {
		/**
		 * Where the import lands: the source hierarchy in the user's vault, one
		 * new folder, or each Passwork vault as a team folder. One radio group
		 * over the existing underOneFolder and team-folder switches.
		 *
		 * @return {string}
		 * @spec openspec/specs/secret-import/spec.md
		 */
		destinationChoice: {
			/**
			 * The current choice, read from the two switches.
			 *
			 * @return {string} hierarchy, one-folder or team-folders.
			 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
			 */
			get() {
				if (
					this.store.teamFolderVaults.length > 0
					&& useVaultSharingStore().enabled
				) {
					return 'team-folders'
				}
				return this.underOneFolder ? 'one-folder' : 'hierarchy'
			},

			/**
			 * Set the two switches from the chosen radio.
			 *
			 * @param {string} choice hierarchy, one-folder or team-folders.
			 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
			 */
			set(choice) {
				this.underOneFolder = choice === 'one-folder'
				if (this.store.teamFolderVaults.length > 0) {
					useVaultSharingStore().enabled = choice === 'team-folders'
				}
			},
		},

		/**
		 * Whether the vault is locked (no CryptoKey in session). A locked vault
		 * blocks the wizard and reads no file (lock-screen guard, spec).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/secret-import/spec.md#requirement-client-side-parsing-and-e2e-guarantee
		 */
		locked() {
			return this.session.isLocked
		},

		/**
		 * The registered parser formats as select options.
		 *
		 * @return {Array<object>}
		 * @spec openspec/specs/secret-import/spec.md#requirement-supported-import-formats
		 */
		formatOptions() {
			return listParsers().map((p) => ({ value: p.id, label: p.label }))
		},

		/**
		 * Whether the selected format needs a passphrase (backup restore).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/secret-import/spec.md#requirement-supported-import-formats
		 */
		requiresPassphrase() {
			const parser = listParsers().find((p) => p.id === this.format)
			return !!(parser && parser.requiresPassphrase)
		},

		/**
		 * Duplicate-resolution select options.
		 *
		 * @return {Array<object>}
		 * @spec openspec/specs/secret-import/spec.md#requirement-duplicate-detection
		 */
		resolutionOptions() {
			return [
				{ value: 'skip', label: t('keepiq', 'Skip') },
				{ value: 'copy', label: t('keepiq', 'Import as copy') },
			]
		},

		/**
		 * The first five parsed rows, for the mapping preview.
		 *
		 * @return {Array<object>}
		 * @spec openspec/specs/secret-import/spec.md#requirement-field-mapping-preview
		 */
		previewRows() {
			return this.store.rows.slice(0, 5)
		},

		/**
		 * Whether a Back button is shown for the current step.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/secret-import/spec.md#requirement-field-mapping-preview
		 */
		canGoBack() {
			return ['mapping', 'folders', 'duplicates'].includes(this.store.step)
		},

		/**
		 * Whether the primary action can proceed from the current step.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/secret-import/spec.md#requirement-field-mapping-preview
		 */
		canProceed() {
			if (this.store.step === 'mapping') {
				return this.store.rows.length > 0 && this.store.mappingHasName
			}
			if (
				this.store.step === 'folders'
				&& this.store.teamFolderVaults.length > 0
			) {
				return useVaultSharingStore().mayGoOn
			}
			return true
		},

		/**
		 * The primary-button label for the current step.
		 *
		 * @return {string}
		 * @spec openspec/specs/secret-import/spec.md#requirement-field-mapping-preview
		 */
		nextLabel() {
			if (this.store.loading && this.store.step === 'folders') {
				return t('keepiq', 'Checking your vault…')
			}
			return this.store.step === 'duplicates'
				? t('keepiq', 'Import')
				: t('keepiq', 'Next')
		},
	},

	methods: {
		/**
		 * The summary line saying where one Passwork vault went (keepiq#2962).
		 *
		 * @param {{vault: string, kind: string, name: string}} placed The vault's placement.
		 * @return {string} The line.
		 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
		 */
		placementText(placed) {
			if (placed.kind === DESTINATION_NONE) {
				return t(
					'keepiq',
					'{vault}: kept in your own vault, not shared',
					{ vault: placed.vault },
					undefined,
					{ escape: false },
				)
			}
			if (placed.kind === DESTINATION_EXISTING) {
				return t(
					'keepiq',
					'{vault}: moved into the existing team folder {name}',
					{ vault: placed.vault, name: placed.name },
					undefined,
					{ escape: false },
				)
			}
			return t(
				'keepiq',
				'{vault}: shared as the new team folder {name}',
				{ vault: placed.vault, name: placed.name },
				undefined,
				{ escape: false },
			)
		},

		t,
		n,

		/**
		 * Mask a sensitive cell value unless it has been revealed.
		 *
		 * @param {string} value The cell value.
		 * @param {string} key The reveal key.
		 * @return {string} The masked or revealed value.
		 * @spec openspec/specs/secret-import/spec.md#requirement-field-mapping-preview
		 */
		mask(value, key) {
			if (value == null || value === '') {
				return ''
			}
			return this.revealed[key] ? value : '••••••••'
		},

		/**
		 * Reveal or hide one preview cell. Only that cell changes.
		 *
		 * @param {string} key The reveal key.
		 * @return {void}
		 * @spec openspec/specs/portability-import-mapping/spec.md#requirement-revealing-sensitive-preview-cells
		 */
		toggleReveal(key) {
			this.revealed = { ...this.revealed, [key]: !this.revealed[key] }
		},

		/**
		 * The accessible name of a cell's reveal button.
		 *
		 * @param {string} key The reveal key.
		 * @return {string}
		 * @spec openspec/specs/portability-import-mapping/spec.md#requirement-revealing-sensitive-preview-cells
		 */
		revealLabel(key) {
			return this.revealed[key]
				? t('keepiq', 'Hide this value')
				: t('keepiq', 'Show this value')
		},

		/**
		 * Read the picked file in the browser, detect KDBX, and parse it.
		 *
		 * @param {Event} event The file input change event.
		 * @return {Promise<void>}
		 * @spec openspec/specs/secret-import/spec.md#requirement-supported-import-formats
		 */
		async onFilePicked(event) {
			this.kdbxDetected = false
			const file = event.target.files && event.target.files[0]
			if (!file) {
				return
			}
			// Lock guard: never read the file when the vault is locked.
			if (this.locked) {
				return
			}
			// KDBX detection on the first bytes (magic 0x9AA2D903).
			const head = new Uint8Array(await file.slice(0, 4).arrayBuffer())
			if (isKdbx(head)) {
				this.kdbxDetected = true
				return
			}
			const text = await file.text()
			this.sourceName = file.name
			try {
				await this.store.parseFile(text, this.format, {
					passphrase: this.passphrase,
				})
				this.store.goToStep('mapping')
			} catch {
				// store.error is already populated; stay on the pick step.
			}
		},

		/**
		 * The name of the one new folder everything is imported under: the
		 * source file's name without its extension (or the format, for a
		 * transfer that had no file), and today's date (keepiq#749).
		 *
		 * @return {string}
		 * @spec openspec/specs/secret-import/spec.md#requirement-chunked-batch-commit
		 */
		oneFolderName() {
			const base =
				this.sourceName.replace(/\.[^.]+$/, '').trim()
				|| String(this.store.format || this.format || 'import')
			const today = new Date().toISOString().slice(0, 10)
			return `${base} ${today}`
		},

		/**
		 * Advance the wizard from the current step.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/secret-import/spec.md#requirement-chunked-batch-commit
		 */
		async next() {
			if (this.store.step === 'mapping') {
				this.store.goToStep('folders')
			} else if (this.store.step === 'folders') {
				await this.checkDuplicates()
			} else if (this.store.step === 'duplicates') {
				try {
					await this.store.commit({
						rootFolder: this.underOneFolder ? this.oneFolderName() : '',
					})
					this.$emit('imported')
				} catch {
					// store.error already surfaced.
				}
			}
		},

		/**
		 * Compare the rows with the vault, and move on unless the wizard was cancelled meanwhile.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/secret-import/spec.md#requirement-duplicate-detection
		 */
		async checkDuplicates() {
			if (await this.store.detectDuplicates()) {
				this.store.goToStep('duplicates')
			}
		},

		/**
		 * Step backwards in the wizard.
		 *
		 * @return {void}
		 * @spec openspec/specs/secret-import/spec.md#requirement-field-mapping-preview
		 */
		back() {
			const order = ['pick', 'mapping', 'folders', 'duplicates']
			const index = order.indexOf(this.store.step)
			if (index > 0) {
				this.store.goToStep(order[index - 1])
			}
		},

		/**
		 * Download the rejected rows as a client-side CSV (never uploaded).
		 *
		 * @return {void}
		 * @spec openspec/specs/secret-import/spec.md#requirement-malformed-row-rejection
		 */
		downloadRejected() {
			const csv = this.store.rejectedCsv()
			const blob = new Blob([csv], { type: 'text/csv' })
			const url = URL.createObjectURL(blob)
			const a = document.createElement('a')
			a.href = url
			a.download = 'keepiq-import-rejected.csv'
			document.body.appendChild(a)
			a.click()
			document.body.removeChild(a)
			URL.revokeObjectURL(url)
		},

		/**
		 * Close the wizard and reset the store (releases all plaintext rows).
		 *
		 * @param {boolean} value The open state.
		 * @return {void}
		 * @spec openspec/specs/secret-import/spec.md#requirement-client-side-parsing-and-e2e-guarantee
		 */
		onUpdateOpen(value) {
			if (!value) {
				this.store.reset()
				useVaultSharingStore().$reset()
				this.kdbxDetected = false
				this.passphrase = ''
				this.underOneFolder = false
				this.sourceName = ''
				this.revealed = {}
			}
			this.$emit('update:open', value)
		},
	},
}
</script>

<style scoped lang="scss">
.import-wizard {
	display: flex;
	flex-direction: column;
	gap: 12px;
	max-width: 100%;
	/* The dialog header insets its title 4px; the body takes the same 4px so both start on one edge. */
	padding: 4px 4px 12px;

	@media (min-width: 600px) {
		min-width: 480px;
	}

	&__destination {
		border: 0;
		margin: 0;
		padding: 0;

		legend {
			font-weight: bold;
			padding: 0 0 4px;
		}
	}

	&__format {
		white-space: nowrap;
		overflow: hidden;
		text-overflow: ellipsis;
	}

	&__file input {
		display: block;
		margin-top: 4px;
	}

	&__preview {
		width: 100%;
		border-collapse: collapse;

		th,
		td {
			text-align: start;
			padding: 4px 8px;
			border-bottom: 1px solid var(--color-border);
		}
	}

	&__bulk {
		display: flex;
		gap: 8px;
		margin-bottom: 8px;
	}

	&__commit {
		display: flex;
		flex-direction: column;
		align-items: center;
		gap: 8px;
	}
}
</style>
