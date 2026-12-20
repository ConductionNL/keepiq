<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Import wizard, folder step, Passwork only (passwork-json-import 2b.6b):
  the option to import each Passwork vault as a team folder, on by default,
  and a member picker (users and groups) per vault. The members are added
  after the commit; nobody picked means a team folder with only its owner.
-->
<template>
	<div class="vault-team-folders" data-testid="import-vault-team-folders">
		<NcCheckboxRadioSwitch
			:modelValue="sharing.enabled"
			data-testid="import-vault-team-folders-toggle"
			@update:modelValue="sharing.enabled = $event">
			{{ t('keepiq', 'Import each Passwork vault as a team folder') }}
		</NcCheckboxRadioSwitch>
		<template v-if="sharing.enabled">
			<NcSelect
				v-for="vault in store.teamFolderVaults"
				:key="vault"
				class="vault-team-folders__members"
				:modelValue="sharing.members[vault] ?? []"
				:options="candidates"
				:multiple="true"
				label="label"
				:inputLabel="t('keepiq', 'Members of {vault}', { vault })"
				:loading="loading"
				:data-testid="'import-vault-members-' + vault"
				@update:modelValue="sharing.setMembers(vault, $event ?? [])"
				@search="onSearch" />
		</template>
	</div>
</template>

<script>
import { NcCheckboxRadioSwitch, NcSelect } from '@nextcloud/vue'
import { useVaultSharingStore } from '../../import/vaultTeamFolders.js'
import { useGroupStore } from '../../store/modules/group.js'
import { useImportStore } from '../../store/modules/import.js'
import { useShareStore } from '../../store/modules/share.js'

/** Wait this long after the last keystroke before asking the server. */
const SEARCH_DEBOUNCE_MS = 300

/**
 * Picker options for a kind of member, keyed so a user and a group with the
 * same id stay two options, the label naming the kind.
 *
 * @param {string} type `user` or `group`.
 * @param {Array<{id: string, label: string}>} list The directory answer.
 * @return {Array<{key: string, type: string, id: string, label: string}>}
 */
function asMembers(type, list) {
	const kind = type === 'group' ? t('keepiq', 'Group') : t('keepiq', 'User')
	return list.map((entry) => ({
		key: `${type}:${entry.id}`,
		type,
		id: entry.id,
		label: `${entry.label} (${kind})`,
	}))
}

export default {
	name: 'VaultTeamFolders',

	components: { NcCheckboxRadioSwitch, NcSelect },

	data() {
		return {
			store: useImportStore(),
			sharing: useVaultSharingStore(),
			searchTimer: null,
		}
	},

	computed: {
		/**
		 * Users that can receive a copy (the sharee search narrowed by
		 * keepiq's shareability probe) and the server's groups.
		 *
		 * @return {Array<object>} The member options.
		 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
		 */
		candidates() {
			return [
				...asMembers('user', useShareStore().shareableRecipients),
				...asMembers('group', useGroupStore().groups),
			]
		},

		/**
		 * Whether either lookup is in flight.
		 *
		 * @return {boolean}
		 * @spec exclude Presentation — a spinner flag read off the stores.
		 */
		loading() {
			return useShareStore().candidatesLoading || useGroupStore().loading
		},
	},

	beforeUnmount() {
		clearTimeout(this.searchTimer)
	},

	methods: {
		/**
		 * Search users and groups as the user types.
		 *
		 * @param {string} term The search term.
		 * @return {void}
		 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
		 */
		onSearch(term) {
			clearTimeout(this.searchTimer)
			if (term === '') {
				return
			}
			this.searchTimer = setTimeout(() => {
				useShareStore()
					.searchShareableRecipients(term)
					.catch(() => {})
				useGroupStore()
					.fetchGroups(term)
					.catch(() => {})
			}, SEARCH_DEBOUNCE_MS)
		},
	},
}
</script>

<style scoped>
.vault-team-folders__members {
	width: 100%;
}
</style>
