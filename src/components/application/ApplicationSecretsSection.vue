<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  The secrets attributed to one application, with the write-secret dialog the
  panel's button opens. Mounted as a body section of the ApplicationDetail
  manifest page.

  @spec openspec/specs/application-mgmt/spec.md#requirement-attribute-secrets-to-application
-->
<template>
	<div class="application-secrets-section">
		<ApplicationSecretsPanel
			ref="panel"
			:applicationId="applicationId"
			:applicationActive="status === 'active'"
			@writeSecret="writeDialogOpen = true" />

		<WriteSecretForAppDialog
			v-if="writeDialogOpen"
			:open="writeDialogOpen"
			:applicationId="applicationId"
			:applicationName="name"
			@close="writeDialogOpen = false"
			@written="onWritten" />
	</div>
</template>

<script>
import WriteSecretForAppDialog from '../../dialogs/WriteSecretForAppDialog.vue'
import ApplicationSecretsPanel from './ApplicationSecretsPanel.vue'

export default {
	name: 'ApplicationSecretsSection',

	components: { ApplicationSecretsPanel, WriteSecretForAppDialog },

	props: {
		/** The application the secrets belong to. */
		applicationId: {
			type: String,
			required: true,
		},

		/** The application's name, shown in the write-secret dialog. */
		name: {
			type: String,
			default: '',
		},

		/** The application's registration status; secrets are listed for an active one. */
		status: {
			type: String,
			default: '',
		},
	},

	data() {
		return { writeDialogOpen: false }
	},

	methods: {
		/**
		 * Close the dialog and reload the panel's list.
		 *
		 * @return {void}
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-attribute-secrets-to-application
		 */
		onWritten() {
			this.writeDialogOpen = false
			this.$refs.panel?.refresh?.()
		},
	},
}
</script>
