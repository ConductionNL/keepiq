<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  The outstanding-requests card of the application detail page: credentials
  this application asked people to fill in. Those requests carry
  `created_by = application:<id>`, so no user listing shows them; this card is
  the only place they are visible.

  Shown only to a holder of the Applications admin area. That is presentation
  only: the endpoint refuses anyone else, and the authority stays there.

  @spec openspec/changes/declarative-pages-g2-application-detail/tasks.md
-->
<template>
	<section
		v-if="visible"
		class="application-requests-widget"
		data-testid="application-requests-section">
		<p class="application-requests-widget__hint">
			{{ t('keepiq', 'Credentials this application has asked people to fill in. A pending link works for anyone who has it, so revoke any that should no longer be usable.') }}
		</p>
		<SecretRequestList :applicationId="applicationId" />
	</section>
</template>

<script>
import SecretRequestList from '../../components/secretRequest/SecretRequestList.vue'
import { useSettingsStore } from '../../store/modules/settings.js'

export default {
	name: 'ApplicationRequestsWidget',

	components: { SecretRequestList },

	props: {
		/**
		 * The application's id, bound by the detail page from the route.
		 */
		objectId: {
			type: [String, Number],
			default: '',
		},
	},

	computed: {
		/**
		 * @spec exclude Trivial getter: the id as the string the list expects.
		 */
		applicationId() {
			return this.objectId ? String(this.objectId) : ''
		},

		/**
		 * Whether to render the card: an id is known and the reader holds the Applications area.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-outstanding-application-requests-visible-to-administrators
		 */
		visible() {
			return this.applicationId !== '' && useSettingsStore().holdsArea('applications') === true
		},
	},
}
</script>
