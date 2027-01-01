<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Bulk trash and archive actions (vault-trash-and-archive): archive or
  unarchive a selection, restore it from the trash, or delete it for good.
  Same two phases as BulkDeleteDialog: it asks, then it reports with only a
  Close left. Deleting for good is the one step that cannot be undone, so it
  is the one that warns.

  @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
  @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-archiving-a-secret
-->
<template>
	<CnDialog
		:name="title"
		:open="open"
		size="normal"
		data-testid="bulk-state-dialog"
		@update:open="$emit('close')">
		<div class="bulk-state">
			<NcNoteCard
				v-if="!finished"
				:type="action === 'purge' ? 'warning' : 'info'"
				data-testid="bulk-state-note">
				{{ note }}
			</NcNoteCard>
			<NcNoteCard
				v-if="finished && federated.ended"
				type="warning"
				data-testid="bulk-state-federated-ended">
				{{
					t(
						'keepiq',
						'A restored copy came from a share that has ended. It stays read-only.',
					)
				}}
			</NcNoteCard>
			<NcNoteCard
				v-if="finished && federated.unreachable"
				type="warning"
				data-testid="bulk-state-federated-unreachable">
				{{
					t(
						'keepiq',
						'The organisation that shared a restored copy could not be reached. The copy stays read-only and does not follow their changes.',
					)
				}}
			</NcNoteCard>
			<BulkRunPanel v-if="ran || bulk.progress.running" @retry="onRetry" />
		</div>
		<template #actions>
			<NcButton
				:variant="finished ? 'primary' : 'tertiary'"
				data-testid="bulk-state-close"
				@click="$emit('close')">
				{{ t('keepiq', 'Close') }}
			</NcButton>
			<NcButton
				v-if="!finished"
				:variant="action === 'purge' ? 'error' : 'primary'"
				:disabled="bulk.progress.running"
				data-testid="bulk-state-run"
				@click="onRun">
				{{ command }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { NcButton, NcNoteCard } from '@nextcloud/vue'
import BulkRunPanel from '../components/BulkRunPanel.vue'
import bulkRunDialog, { skippingGone } from '../mixins/bulkRunDialog.js'
import { useSecretStore } from '../store/modules/secret.js'

export default {
	name: 'BulkStateDialog',
	components: {
		NcButton,
		CnDialog,
		NcNoteCard,
		BulkRunPanel,
	},

	mixins: [bulkRunDialog],

	props: {
		/** One of archive, unarchive, restore, purge. */
		action: {
			type: String,
			required: true,
			validator: (value) =>
				['archive', 'unarchive', 'restore', 'purge'].includes(value),
		},
	},

	emits: ['close', 'done'],
	data() {
		return {
			/**
			 * What restored copies from other organisations reported about
			 * their shares (sharing-federated-recipients).
			 */
			federated: { ended: false, unreachable: false },
		}
	},

	computed: {
		/**
		 * The button label: what happens to how many secrets.
		 *
		 * @return {string}
		 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
		 */
		command() {
			const count = this.bulk.selectionCount
			return {
				archive: this.n(
					'keepiq',
					'Archive {count} secret',
					'Archive {count} secrets',
					count,
					{ count },
				),

				unarchive: this.n(
					'keepiq',
					'Unarchive {count} secret',
					'Unarchive {count} secrets',
					count,
					{ count },
				),

				restore: this.n(
					'keepiq',
					'Restore {count} secret',
					'Restore {count} secrets',
					count,
					{ count },
				),

				purge: this.n(
					'keepiq',
					'Delete {count} secret for good',
					'Delete {count} secrets for good',
					count,
					{ count },
				),
			}[this.action]
		},

		/**
		 * The title: the command while asking, the outcome once done.
		 *
		 * @return {string}
		 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
		 */
		title() {
			if (this.finished) {
				return this.t(
					'keepiq',
					'Done for {ok} of {total} secrets',
					this.reportCounts,
				)
			}
			return this.command
		},

		/**
		 * What the action does, said before it runs.
		 *
		 * @return {string}
		 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-archiving-a-secret
		 */
		note() {
			return {
				archive: this.t(
					'keepiq',
					'Archived secrets leave the vault list, search, autofill and the health report. They keep their shares. You find them under Archive.',
				),

				unarchive: this.t(
					'keepiq',
					'These secrets come back to the vault list, search and autofill.',
				),

				restore: this.t(
					'keepiq',
					'These secrets come back to the vault list. Their old shares do not come back, so share them again where needed.',
				),

				purge: this.t(
					'keepiq',
					'This deletes the secrets with their attachments and version history. This cannot be undone.',
				),
			}[this.action]
		},
	},

	methods: {
		/**
		 * The per-item state change; a 404 (already gone) is skipped. A
		 * restored copy from another organisation whose share ended, or
		 * whose owner could not be reached, is remembered for the note.
		 *
		 * @param {string} secretId The secret id.
		 * @return {Promise<object>}
		 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
		 * @spec openspec/specs/federated-sharing/spec.md#scenario-the-owner-revoked-the-share-meanwhile
		 */
		async changeOne(secretId) {
			return skippingGone(async () => {
				const answer = await useSecretStore().changeSecretState(
					secretId,
					this.action,
				)
				this.noteFederatedShare(answer?.federatedShare)
			})
		},

		/**
		 * Remember a restored copy from another organisation whose share
		 * ended, or whose owner could not be reached, for the note.
		 *
		 * @param {string|undefined} share What the restored copy reported about its share.
		 * @return {void}
		 * @spec openspec/specs/federated-sharing/spec.md#scenario-the-owner-revoked-the-share-meanwhile
		 */
		noteFederatedShare(share) {
			if (share === 'ended' || share === 'unreachable') {
				this.federated = { ...this.federated, [share]: true }
			}
		},

		/**
		 * Run the action over the selection.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
		 */
		async onRun() {
			await this.runOverSelection((id) => this.changeOne(id), this.command)
		},

		/**
		 * Retry only the failed subset.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
		 */
		async onRetry() {
			await this.retryFailedWith((id) => this.changeOne(id), this.command)
		},
	},
}
</script>

<style scoped>
.bulk-state {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 4px 12px 12px;
}
</style>
