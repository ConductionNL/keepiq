<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  The secrets card of the application detail page: the secrets written for
  this application, and the "write secret" dialog that encrypts a new one
  against the application's certificate. The panel and the dialog are the
  existing components; this widget maps the detail page's record onto them.

  @spec openspec/changes/declarative-pages-g2-application-detail/tasks.md
-->
<template>
	<div class="application-secrets-widget" data-testid="application-secrets-widget">
		<ApplicationSecretsPanel
			ref="panel"
			:applicationId="applicationId"
			:applicationActive="applicationActive"
			@writeSecret="writeDialogOpen = true" />
		<WriteSecretForAppDialog
			v-if="writeDialogOpen"
			:open="writeDialogOpen"
			:applicationId="applicationId"
			:applicationName="applicationName"
			@close="writeDialogOpen = false"
			@written="onWritten" />
	</div>
</template>

<script>
import ApplicationSecretsPanel from '../../components/application/ApplicationSecretsPanel.vue'
import WriteSecretForAppDialog from '../../dialogs/WriteSecretForAppDialog.vue'

export default {
	name: 'ApplicationSecretsWidget',

	components: { ApplicationSecretsPanel, WriteSecretForAppDialog },

	inject: {
		// A body section on the detail page gets only its declared props; the
		// loaded record arrives through the section context the page provides.
		cnSectionContext: { default: null },
	},

	props: {
		/**
		 * The application's id, bound by the detail page from the route.
		 */
		objectId: {
			type: [String, Number],
			default: '',
		},

		/**
		 * The loaded application record, null while it is being fetched.
		 */
		object: {
			type: Object,
			default: null,
		},
	},

	data() {
		return {
			writeDialogOpen: false,
		}
	},

	computed: {
		/**
		 * The application record: the `object` prop on a grid widget, else the body section's context.
		 *
		 * @return {object|null}
		 * @spec exclude Trivial getter: picks whichever of two bindings carries the record.
		 */
		record() {
			return this.object ?? this.cnSectionContext?.value?.object ?? null
		},

		/**
		 * @spec exclude Trivial getter: the id as the string the panel expects.
		 */
		applicationId() {
			return this.objectId ? String(this.objectId) : ''
		},

		/**
		 * Only an active application can hold secrets; a pending one shows the panel's empty note.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-approval-queue
		 */
		applicationActive() {
			return this.record?.status === 'active'
		},

		/**
		 * @spec exclude Trivial getter: the record's name for the dialog title.
		 */
		applicationName() {
			return this.record?.name ?? ''
		},
	},

	methods: {
		/**
		 * Close the dialog and reload the panel so the new secret shows.
		 *
		 * @return {void}
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-register-application
		 */
		onWritten() {
			this.writeDialogOpen = false
			this.$refs.panel?.refresh?.()
		},
	},
}
</script>
