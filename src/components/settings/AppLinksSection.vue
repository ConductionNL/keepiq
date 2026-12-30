<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Admin section for the Apple Team ID that lets an iPhone open a Keepiq Send link
  in the Keepiq app. Empty by default: while it is empty the server publishes no
  association file and iOS keeps opening Send links in the browser. The server
  checks the Team ID is 10 letters and digits; this form checks the same first.

  @spec openspec/changes/archive/2026-12-30-clients-mobile-apps/tasks.md#3.6
-->
<template>
	<CnSettingsSection
		id="section-app-links"
		:name="t('keepiq', 'Open Send links in the iOS app')"
		:description="
			t(
				'keepiq',
				'Fill in the Apple Team ID so an iPhone opens a Send link in the Keepiq app. Leave it empty to keep opening Send links in the browser.',
			)
		">
		<div class="app-links" data-testid="app-links-section">
			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>
			<NcTextField
				v-model="teamId"
				:label="t('keepiq', 'Apple Team ID')"
				:helperText="
					t(
						'keepiq',
						'The 10 letters and digits of the Apple developer team that signs the app.',
					)
				"
				data-testid="app-links-team-id"
				@blur="save" />
		</div>
	</CnSettingsSection>
</template>

<script>
// Admin section for the Apple Team ID behind the iOS universal links.
import { CnSettingsSection } from '@conduction/nextcloud-vue'
import { NcNoteCard, NcTextField } from '@nextcloud/vue'
import { adminSettingsForm } from '../../mixins/adminSettingsForm.js'

const SETTINGS_URL = '/apps/keepiq/api/settings/admin/general'

export default {
	name: 'AppLinksSection',
	components: { CnSettingsSection, NcNoteCard, NcTextField },
	mixins: [adminSettingsForm(SETTINGS_URL)],

	data() {
		return {
			teamId: '',
		}
	},

	methods: {
		/**
		 * Take the stored Team ID into the form.
		 *
		 * @param {object} data The stored settings.
		 * @return {void}
		 *
		 * @spec openspec/specs/admin-settings/spec.md#requirement-the-apple-team-id-lets-an-iphone-open-send-links-in-the-app
		 */
		readSettings(data) {
			this.teamId = data.ios_team_id ?? ''
		},

		/**
		 * Why the form cannot be saved, or null.
		 *
		 * @return {string|null}
		 *
		 * @spec openspec/specs/admin-settings/spec.md#requirement-the-apple-team-id-lets-an-iphone-open-send-links-in-the-app
		 */
		validateSettings() {
			const value = this.teamId.trim()
			if (value !== '' && /^[A-Za-z0-9]{10}$/.test(value) === false) {
				return t(
					'keepiq',
					'An Apple Team ID is 10 letters and digits.',
				)
			}
			return null
		},

		/**
		 * The Team ID to store, trimmed; empty switches the app links off.
		 *
		 * @return {object}
		 *
		 * @spec openspec/specs/admin-settings/spec.md#requirement-the-apple-team-id-lets-an-iphone-open-send-links-in-the-app
		 */
		settingsPayload() {
			return { ios_team_id: this.teamId.trim() }
		},
	},
}
</script>

<style scoped>
.app-links {
	display: flex;
	flex-direction: column;
	gap: 8px;
	max-width: 600px;
}
</style>
