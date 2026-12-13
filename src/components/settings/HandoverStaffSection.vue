<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->
<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!--
  - HandoverStaffSection: the People and offboarding area's choice of the
  - Nextcloud groups whose members may hand a secret over to a client through
  - the portal (client-organisation-scope REQ-COS-006). Nobody may until a
  - group is chosen. The server checks every group and the area guard.
  -
  - @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
  -->
<template>
	<CnSettingsSection
		:name="t('keepiq', 'Handover to clients')"
		:description="
			t(
				'keepiq',
				'Members of these groups may hand a secret over to a client through the portal, when they may also share it by link. Nobody may until you choose a group.',
			)
		"
		data-testid="handover-staff">
		<NcSelect
			:modelValue="selected"
			:options="options"
			:multiple="true"
			:loading="groupStore.loading"
			:disabled="saving"
			label="label"
			:inputLabel="t('keepiq', 'Handover staff groups')"
			:placeholder="t('keepiq', 'Choose groups')"
			data-testid="handover-staff-groups"
			@search="search"
			@update:modelValue="save" />
		<p
			v-if="error"
			class="handover-staff__error"
			role="alert"
			data-testid="handover-staff-error">
			{{ error }}
		</p>
	</CnSettingsSection>
</template>

<script>
import { CnSettingsSection } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { NcSelect } from '@nextcloud/vue'
import { useGroupStore } from '../../store/modules/group.js'
import { areaSettingsPath } from '../../views/settings/adminAreas.js'

const PEOPLE_SETTINGS = areaSettingsPath('people')

/**
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
 */
export default {
	name: 'HandoverStaffSection',

	components: { CnSettingsSection, NcSelect },

	data() {
		return {
			groupStore: useGroupStore(),
			stored: [],
			saving: false,
			error: '',
		}
	},

	computed: {
		/**
		 * @return {Array<{id: string, label: string}>} The stored groups as options.
		 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
		 */
		selected() {
			return this.stored.map((id) => ({ id, label: id }))
		},

		/**
		 * @return {Array<{id: string, label: string}>} The search answer, without the stored groups.
		 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
		 */
		options() {
			return this.groupStore.groups.filter((group) => !this.stored.includes(group.id))
		},
	},

	async created() {
		await this.load()
		this.search('')
	},

	methods: {
		/**
		 * Read the stored groups.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
		 */
		async load() {
			try {
				const response = await axios.get(generateUrl(PEOPLE_SETTINGS))
				const stored = response.data?.handover_staff_groups
				this.stored = Array.isArray(stored) ? stored : []
			} catch {
				this.stored = []
				this.error = t('keepiq', 'The handover groups could not be loaded.')
			}
		},

		/**
		 * Search the server's groups; a failed search leaves the picker empty.
		 *
		 * @param {string} term The typed text.
		 * @return {void}
		 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
		 */
		search(term) {
			this.groupStore.fetchGroups(term).catch(() => {})
		},

		/**
		 * Store the chosen groups; on a refusal keep what was stored and say why.
		 *
		 * @param {Array<{id: string}>} chosen The chosen options.
		 * @return {Promise<void>}
		 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
		 */
		async save(chosen) {
			const next = (chosen || []).map((group) => group.id)
			this.saving = true
			this.error = ''
			try {
				const response = await axios.put(generateUrl(PEOPLE_SETTINGS), {
					handover_staff_groups: next,
				})
				const saved = response.data?.handover_staff_groups
				this.stored = Array.isArray(saved) ? saved : next
			} catch {
				this.error = t('keepiq', 'The handover groups could not be saved.')
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.handover-staff__error {
	color: var(--color-error-text);
}
</style>
