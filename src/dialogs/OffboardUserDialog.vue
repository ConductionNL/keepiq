<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Offboard-a-user dialog of the admin Members table. Hosts the team offboarding
  form with the member of the chosen row filled in as the leaving user.

  Lives in its own file per ADR-004 (and hydra gate-13).

  @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-acts-on-a-member-row
-->
<template>
	<CnDialog
		:name="t('keepiq', 'Team offboarding')"
		:open="open"
		size="large"
		data-testid="offboard-user-dialog"
		@update:open="$emit('close')">
		<OffboardingSection bare :initialLeavingUser="leavingUser" />
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import OffboardingSection from '../components/settings/OffboardingSection.vue'

export default {
	name: 'OffboardUserDialog',

	components: { CnDialog, OffboardingSection },

	props: {
		/** Whether the dialog is visible. */
		open: { type: Boolean, default: false },
		/** The leaving user, `{userId, displayName}`. */
		leavingUser: { type: Object, default: null },
	},

	emits: ['close'],
}
</script>
