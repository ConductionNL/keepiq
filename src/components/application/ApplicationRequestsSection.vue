<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  The secret requests one application has asked people to fill in. Shown to a
  holder of the Applications admin area only; the endpoint enforces the same
  rule, so this is about not showing anyone else a panel that could only
  render an error. Mounted as a body section of the ApplicationDetail page.

  @spec openspec/specs/application-mgmt/spec.md#requirement-outstanding-application-requests-visible-to-administrators
-->
<template>
	<section
		v-if="isAdmin"
		class="application-requests"
		data-testid="application-requests-section">
		<h3>{{ t('keepiq', 'Outstanding secret requests') }}</h3>
		<p>
			{{
				t(
					'keepiq',
					'Credentials this application has asked people to fill in. A pending link works for anyone who has it, so revoke any that should no longer be usable.',
				)
			}}
		</p>
		<SecretRequestList :applicationId="applicationId" />
	</section>
</template>

<script>
import SecretRequestList from '../secretRequest/SecretRequestList.vue'
import { useSettingsStore } from '../../store/modules/settings.js'

export default {
	name: 'ApplicationRequestsSection',

	components: { SecretRequestList },

	props: {
		/** The application whose requests are listed. */
		applicationId: {
			type: String,
			required: true,
		},
	},

	computed: {
		/**
		 * Whether the reader holds the Applications admin area.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-outstanding-application-requests-visible-to-administrators
		 */
		isAdmin() {
			return useSettingsStore().holdsArea('applications') === true
		},
	},
}
</script>
