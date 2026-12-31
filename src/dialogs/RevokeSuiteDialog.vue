<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Revoke-a-suite dialog of the admin Members table. Hosts the force-revoke and
  reinstate form of the encryption suite section, opened from a member row (suite
  id filled in) or from the "by suite id" action above the table (empty id). It
  names the member when the row handed one over. A clean revoke closes the dialog
  and refreshes the table; a revoke with warnings stays open so they are read.

  Lives in its own file per ADR-004 (and hydra gate-13).

  @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-acts-on-a-member-row
-->
<template>
	<CnDialog
		:name="t('keepiq', 'Revoke suite')"
		:open="open"
		size="large"
		data-testid="revoke-suite-dialog"
		@update:open="$emit('close')">
		<p v-if="member" data-testid="revoke-suite-names">
			<strong>{{ member.displayName || member.userId }}</strong>
			({{ member.userId }})<template v-if="suiteId">
				, {{ t('keepiq', 'Suite ID') }}: {{ suiteId }}</template
			>
		</p>
		<AdminSuiteSection bare :initialSuiteId="suiteId" @revoked="onRevoked" />
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import AdminSuiteSection from '../components/settings/AdminSuiteSection.vue'

export default {
	name: 'RevokeSuiteDialog',

	components: { AdminSuiteSection, CnDialog },

	props: {
		/** Whether the dialog is visible. */
		open: { type: Boolean, default: false },
		/** The member row the action started on; null for the by-suite-id action. */
		member: { type: Object, default: null },
		/** The suite id to fill in; '' leaves the field empty. */
		suiteId: { type: String, default: '' },
	},

	emits: ['close', 'revoked'],

	methods: {
		/**
		 * A revoke went through: refresh the row, and close when nothing needs reading.
		 *
		 * @param {{clean: boolean}} outcome Whether the revoke left no warning.
		 * @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-acts-on-a-member-row
		 */
		onRevoked(outcome) {
			this.$emit('revoked')
			if (outcome?.clean) {
				this.$emit('close')
			}
		},
	},
}
</script>
