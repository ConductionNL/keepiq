<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Revoke a handover item with a reason, before the client reveals it.
  The handovers view owns the row, the reason and the error; this dialog
  only draws them. Lives in its own file per ADR-004 (hydra gate-13).

  @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-revoke-before-the-reveal-and-only-then-req-pho-007
-->
<template>
	<CnDialog
		:open="row !== null"
		:name="t('keepiq', 'Revoke handover item')"
		data-testid="handovers-revoke-dialog"
		@update:open="(open) => !open && $emit('close')">
		<p v-if="row">
			{{
				t(
					'keepiq',
					'Revoke {label} for {client}? The client can no longer show it.',
					{
						label: row.label,
						client: row.clientOrganisationName,
					},
				)
			}}
		</p>
		<label class="kq-handover-revoke__label">
			{{ t('keepiq', 'Reason') }}
			<textarea
				:value="reason"
				rows="3"
				maxlength="1000"
				data-testid="handovers-revoke-reason"
				@input="$emit('update:reason', $event.target.value)" />
		</label>
		<NcNoteCard v-if="error" type="error" data-testid="handovers-revoke-error">
			{{ error }}
		</NcNoteCard>
		<template #actions>
			<NcButton variant="tertiary" @click="$emit('close')">
				{{ t('keepiq', 'Cancel') }}
			</NcButton>
			<NcButton
				variant="error"
				:disabled="reason.trim() === '' || busy"
				data-testid="handovers-revoke-confirm"
				@click="$emit('confirm')">
				{{ t('keepiq', 'Revoke') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'
import { NcButton, NcNoteCard } from '@nextcloud/vue'

export default {
	name: 'HandoverRevokeDialog',

	components: {
		NcButton,
		CnDialog,
		NcNoteCard,
	},

	props: {
		/** The item to revoke; null keeps the dialog closed. */
		row: { type: Object, default: null },
		/** The reason typed so far. */
		reason: { type: String, default: '' },
		/** The server's refusal of the last try, '' for none. */
		error: { type: String, default: '' },
		/** Whether a request is running, which disables the confirm button. */
		busy: { type: Boolean, default: false },
	},

	emits: ['close', 'confirm', 'update:reason'],

	methods: {
		t,
	},
}
</script>

<style scoped lang="scss">
.kq-handover-revoke__label {
	display: flex;
	flex-direction: column;
	gap: 6px;

	textarea {
		width: 100%;
	}
}
</style>
