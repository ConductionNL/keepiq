<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Bulk-share dialog (bulk-actions §6.1): share the selected secrets
  with one recipient via the per-secret RSA fan-out — decrypt with the
  owner's in-session CryptoKey, re-encrypt under the recipient's
  certificate (WebCrypto, ADR-003), and register through the idempotent
  batch endpoint. No plaintext ever leaves the browser; a recipient
  without an active suite fails fast before any work runs.

  Two phases in one dialog (see BulkDeleteDialog for the report that started
  this): it ASKS until the run finishes, then it REPORTS. The host reloads
  the list on `done`, which empties the reconciled selection, so a recipient
  field and a live Share button left on screen would offer to share nothing —
  and pressing Share again would replace the report with an empty one.

  @spec openspec/changes/bulk-actions/specs/bulk-actions/spec.md#requirement-bulk-share
-->
<template>
	<CnDialog
		:name="title"
		:open="open"
		size="normal"
		data-testid="bulk-share-dialog"
		@update:open="$emit('close')">
		<div class="bulk-share">
			<div
				v-if="!finished"
				class="bulk-share__field"
				data-testid="bulk-share-recipient">
				<RecipientPicker
					v-model="targetUserId"
					:disabled="bulk.progress.running" />
			</div>
			<ShareRestrictionFields v-if="!finished" v-model="restriction" />
			<p v-if="error" class="bulk-share__error" data-testid="bulk-share-error">
				{{ error }}
			</p>
			<!-- Gated on THIS dialog's run: the store's report outlives the
			     dialog, so an ungated panel showed the previous run's table on
			     a fresh open. -->
			<BulkRunPanel v-if="ran || bulk.progress.running" @retry="onRetry" />
		</div>
		<template #actions>
			<NcButton
				:variant="finished ? 'primary' : 'tertiary'"
				data-testid="bulk-share-close"
				@click="$emit('close')">
				{{ t('keepiq', 'Close') }}
			</NcButton>
			<NcButton
				v-if="!finished"
				variant="primary"
				:disabled="targetUserId === '' || bulk.progress.running"
				data-testid="bulk-share-run"
				@click="onRun">
				{{ t('keepiq', 'Share') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { NcButton } from '@nextcloud/vue'
import BulkRunPanel from '../components/BulkRunPanel.vue'
import RecipientPicker from '../components/share/RecipientPicker.vue'
import ShareRestrictionFields from '../components/share/ShareRestrictionFields.vue'
import bulkRunDialog from '../mixins/bulkRunDialog.js'
import {
	copyCiphertext,
	recipientFields,
	sourceVersion,
} from '../services/recipientCopy.js'
import { useKeyProofPromptStore } from '../store/modules/keyProofPrompt.js'
import { useSecretStore } from '../store/modules/secret.js'
import { useShareStore } from '../store/modules/share.js'
import { isUseOnly, restrictionPayload } from '../utils/shareRestriction.js'

export default {
	name: 'BulkShareDialog',
	components: {
		NcButton,
		CnDialog,
		BulkRunPanel,
		RecipientPicker,
		ShareRestrictionFields,
	},

	mixins: [bulkRunDialog],

	emits: ['close', 'done'],
	data() {
		return {
			targetUserId: '',
			certificate: '',
			/** Use-only and end date for every share of this run. */
			restriction: { useOnly: false, endDate: '' },
			error: null,
			/**
			 * The master password for this run's vault-key proofs (keepiq#818):
			 * asked once before the fan-out, cleared when the run ends.
			 */
			runPassword: '',
		}
	},

	computed: {
		/**
		 * The dialog title: a command while it asks, an outcome once it
		 * reports — counted off the report, never off the selection, which
		 * the host's post-run reload empties.
		 *
		 * @return {string}
		 * @spec openspec/specs/bulk-actions/spec.md#requirement-chunked-execution-with-a-per-item-report
		 */
		title() {
			if (this.finished) {
				return this.t(
					'keepiq',
					'Shared {ok} of {total} secrets',
					this.reportCounts,
				)
			}
			return this.n(
				'keepiq',
				'Share {count} secret',
				'Share {count} secrets',
				this.bulk.selectionCount,
				{
					count: this.bulk.selectionCount,
				},
			)
		},
	},

	methods: {
		/**
		 * The per-item fan-out: decrypt the owner's copy in-browser,
		 * re-encrypt for the recipient, register idempotently.
		 *
		 * @param {string} secretId The secret id.
		 * @return {Promise<object>}
		 * @spec openspec/specs/bulk-actions/spec.md#requirement-ownership-and-authorization-preserved
		 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
		 */
		async shareOne(secretId) {
			// fetchSecret decrypts with the session CryptoKey and returns
			// the PLAINTEXT secret — plaintext stays in this browser tab.
			const plain = await useSecretStore().fetchSecret(secretId)
			if (isUseOnly(plain) || plain?.accessExpiresAt) {
				// A use-only or time-limited copy is never shared onward; the
				// server refuses it too (sharing-use-only-and-expiring-shares D4).
				return { status: 'skipped', reason: 'restricted' }
			}
			return this.shareOutcome(await this.registerCopy(secretId, plain))
		},

		/**
		 * Encrypt the plaintext for the recipient and register the copy.
		 * register-batch needs a vault-key proof per request (keepiq#818): the
		 * password is asked once for the run and kept only for it.
		 *
		 * @param {string} secretId The secret id.
		 * @param {object} plain The decrypted secret.
		 * @return {Promise<object|undefined>} The registration's item.
		 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
		 */
		async registerCopy(secretId, plain) {
			const { items, masterPassword } = await useShareStore().registerBatch(
				[await this.copyRow(secretId, plain)],
				{
					masterPassword: this.runPassword,
					// A save replaced the value meanwhile: share the new one (#1255).
					rebuild: async () => [
						await this.copyRow(
							secretId,
							await useSecretStore().fetchSecret(secretId),
						),
					],
				},
			)
			this.runPassword = masterPassword
			return items[0]
		},

		/**
		 * The register-batch row of the recipient's copy, encrypted from the
		 * given decrypted source and naming the version it came from.
		 *
		 * @param {string} secretId The secret id.
		 * @param {object} source The decrypted secret.
		 * @return {Promise<object>}
		 * @spec openspec/specs/user-sharing/spec.md#requirement-a-share-is-made-from-the-current-version
		 */
		async copyRow(secretId, source) {
			const blob = await useShareStore().encryptForRecipient(
				recipientFields(source),
				this.certificate,
			)
			return {
				sourceSecretId: secretId,
				targetUserId: this.targetUserId,
				...copyCiphertext(blob),
				...restrictionPayload(this.restriction),
				...sourceVersion(source),
			}
		},

		/**
		 * The report entry for a registration: created or existing is done,
		 * a copy without the source's one-time code or passkeys is skipped
		 * with the reason in words, anything else is skipped with its status.
		 *
		 * @param {object|undefined} item The registration's item.
		 * @return {object} The per-item outcome.
		 * @spec openspec/specs/bulk-actions/spec.md#requirement-chunked-execution-with-a-per-item-report
		 */
		shareOutcome(item) {
			if (item?.status === 'created' || item?.status === 'exists') {
				return {
					status: 'ok',
					reason: item.status === 'exists' ? 'already shared' : undefined,
				}
			}
			if (item?.status === 'copy_fields_mismatch') {
				return {
					status: 'skipped',
					reason: this.t(
						'keepiq',
						'This login holds a one-time code or passkeys that this version of Keepiq cannot share yet, so it was not shared.',
					),
				}
			}
			return { status: 'skipped', reason: item?.status || 'not registered' }
		},

		/**
		 * Resolve the recipient certificate once, then run the fan-out.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/bulk-actions/spec.md#requirement-the-four-bulk-operations
		 * @spec openspec/specs/bulk-actions/spec.md#requirement-chunked-execution-with-a-per-item-report
		 */
		async onRun() {
			this.error = null
			if (!(await this.resolveCertificate())) {
				return
			}

			if (!(await this.askRunPassword())) {
				return
			}

			// Set only once the certificate resolved: a recipient without an
			// active suite returns above, and that is a dialog that never ran
			// — it must keep asking, with the reason on screen.
			this.ran = true
			try {
				await this.bulk.run(
					this.bulk.selectedIds,
					(id) => this.shareOne(id),
					this.t('keepiq', 'Sharing secrets'),
				)
			} finally {
				this.runPassword = ''
			}
			this.$emit('done')
		},

		/**
		 * Fetch the recipient's certificate; on failure show why.
		 *
		 * @return {Promise<boolean>} Whether the certificate resolved.
		 * @spec openspec/specs/bulk-actions/spec.md#requirement-the-four-bulk-operations
		 */
		async resolveCertificate() {
			try {
				const response = await axios.get(
					generateUrl('/apps/keepiq/api/v1/shares/recipient-certificate'),
					{ params: { userId: this.targetUserId } },
				)
				this.certificate = response.data?.certificate ?? ''
				return true
			} catch (e) {
				this.error =
					e?.response?.status === 404
						? this.t(
								'keepiq',
								'Recipient has no active encryption suite',
							)
						: e?.response?.data?.message || e?.message
				return false
			}
		},

		/**
		 * Ask once for the master password the run's proofs need (keepiq#818).
		 * A cancelled prompt starts nothing.
		 *
		 * @return {Promise<boolean>} Whether a password was given.
		 * @spec openspec/specs/user-sharing/spec.md#requirement-sharing-with-a-new-party-requires-a-verified-key-proof
		 */
		async askRunPassword() {
			try {
				this.runPassword = await useKeyProofPromptStore().ask(
					this.t(
						'keepiq',
						'Enter your master password to confirm this share.',
					),
				)
				return true
			} catch {
				return false
			}
		},

		/**
		 * Retry only the failed subset (idempotent server writes).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/bulk-actions/spec.md#requirement-chunked-execution-with-a-per-item-report
		 */
		async onRetry() {
			if (!(await this.askRunPassword())) {
				return
			}
			try {
				await this.bulk.retryFailed(
					(id) => this.shareOne(id),
					this.t('keepiq', 'Retrying share'),
				)
			} finally {
				this.runPassword = ''
			}
			this.$emit('done')
		},
	},
}
</script>

<style scoped>
.bulk-share {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 4px 12px 12px;
}

.bulk-share__field {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.bulk-share__error {
	color: var(--color-error-text);
	font-size: 13px;
}
</style>
