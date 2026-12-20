<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Confirmation before an administrator stops the Passwork sync at cutover
  (board keepiq/KqAdminPasswork, "Stop sync?"). Stopping cannot be undone, so
  the dialog says what stays and what goes before it emits `confirm`.

  @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
-->
<template>
	<CnDialog
		:name="t('keepiq', 'Stop sync?')"
		:open="open"
		size="small"
		@update:open="onUpdateOpen">
		<div class="passwork-stop" data-testid="passwork-stop-dialog">
			<p>
				{{
					t(
						'keepiq',
						'This stops the sync from Passwork for the whole instance. The synced secrets stay in their team folder, and the sync owners can no longer run the sync.',
					)
				}}
			</p>
			<p>
				<strong>{{ t('keepiq', 'Stopping cannot be undone.') }}</strong>
			</p>
		</div>

		<template #actions>
			<CnDialogActions
				:saving="busy"
				variant="error"
				:confirmLabel="t('keepiq', 'Stop sync')"
				:cancelLabel="t('keepiq', 'Cancel')"
				@cancel="onUpdateOpen(false)"
				@submit="$emit('confirm')" />
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog, CnDialogActions } from '@conduction/nextcloud-vue'

/**
 * Ask an administrator to confirm stopping the Passwork sync. Emits `confirm`
 * on the confirm button and `close` on dismiss; the caller does the stop.
 */
export default {
	name: 'PassworkStopConfirmDialog',

	components: {
		CnDialog,
		CnDialogActions,
	},

	props: {
		/** Whether the dialog is open. */
		open: {
			type: Boolean,
			default: false,
		},

		/** Whether the stop request is in flight. */
		busy: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['confirm', 'close'],

	methods: {
		/**
		 * Emit `close` when the dialog is dismissed.
		 *
		 * @param {boolean} value The new open state.
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
		 */
		onUpdateOpen(value) {
			if (!value) {
				this.$emit('close')
			}
		},
	},
}
</script>

<style scoped>
.passwork-stop p {
	margin-bottom: 8px;
}
</style>
