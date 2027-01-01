<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Import wizard, folder step, Passwork only (passwork-json-import 2b.6b):
  the table that opens when the wizard's destination choice is team folders
  (on by default for a Passwork export), with a member picker (users and groups) per vault. The members are added
  after the commit; nobody picked means a team folder with only its owner.
-->
<template>
	<div class="vault-team-folders" data-testid="import-vault-team-folders">
		<template v-if="sharing.enabled">
			<p
				v-for="group in collisions"
				:key="group.join('|')"
				class="vault-team-folders__collision"
				role="alert"
				data-testid="import-vault-collision">
				{{
					t(
						'keepiq',
						'These vaults land in one place: {vaults}. Change one, or go on to merge them.',
						{ vaults: group.join(', ') },
						undefined,
						{ escape: false },
					)
				}}
			</p>
			<NcCheckboxRadioSwitch
				v-if="collisions.length > 0"
				:modelValue="sharing.mergeConfirmed"
				type="switch"
				data-testid="import-vault-merge-confirm"
				@update:modelValue="sharing.mergeConfirmed = $event">
				{{ t('keepiq', 'Merge the vaults that land in one place') }}
			</NcCheckboxRadioSwitch>
			<table
				class="vault-team-folders__table"
				data-testid="import-vault-table">
				<thead>
					<tr>
						<th scope="col">
							{{ t('keepiq', 'Vault') }}
						</th>
						<th scope="col">
							{{ t('keepiq', 'Passwords') }}
						</th>
						<th scope="col">
							{{ t('keepiq', 'Destination') }}
						</th>
						<th scope="col">
							{{ t('keepiq', 'Members') }}
						</th>
					</tr>
				</thead>
				<tbody>
					<tr
						v-for="vault in store.teamFolderVaults"
						:key="vault"
						:data-testid="'import-vault-row-' + vault">
						<th scope="row">
							{{ vault }}
						</th>
						<td>{{ counts[vault] ?? 0 }}</td>
						<td>
							<NcSelect
								:modelValue="selectedOption(vault)"
								:options="optionsFor(vault)"
								:clearable="false"
								label="label"
								:inputLabel="
									t(
										'keepiq',
										'Destination of {vault}',
										{ vault },
										undefined,
										{ escape: false },
									)
								"
								:data-testid="'import-vault-destination-' + vault"
								@update:modelValue="onDestination(vault, $event)" />
							<NcTextField
								v-if="destinationOf(vault).kind === 'new'"
								:modelValue="destinationOf(vault).name"
								:label="
									t(
										'keepiq',
										'Name of the new team folder for {vault}',
										{ vault },
										undefined,
										{ escape: false },
									)
								"
								:data-testid="'import-vault-new-name-' + vault"
								@update:modelValue="onNewName(vault, $event)" />
						</td>
						<td>
							<NcSelect
								v-if="destinationOf(vault).kind === 'new'"
								class="vault-team-folders__members"
								:modelValue="sharing.members[vault] ?? []"
								:options="candidates"
								:multiple="true"
								label="label"
								:ariaLabelCombobox="
									t(
										'keepiq',
										'Members of {vault}',
										{ vault },
										undefined,
										{ escape: false },
									)
								"
								:loading="loading"
								:data-testid="'import-vault-members-' + vault"
								@update:modelValue="
									sharing.setMembers(vault, $event ?? [])
								"
								@search="onSearch" />
							<span
								v-else-if="destinationOf(vault).kind === 'existing'"
								:data-testid="
									'import-vault-existing-members-' + vault
								">
								{{
									existingMembers(
										destinationOf(vault).teamFolderId,
									)
								}}
							</span>
							<span v-else>{{ t('keepiq', 'Only you') }}</span>
						</td>
					</tr>
				</tbody>
			</table>
		</template>
	</div>
</template>

<script>
import { NcCheckboxRadioSwitch, NcSelect, NcTextField } from '@nextcloud/vue'
import {
	DESTINATION_NEW,
	destinationCollisions,
	destinationKey,
	destinationOptions,
	vaultPasswordCounts,
	writableTeamFolders,
} from '../../import/vaultDestinations.js'
import { useVaultSharingStore } from '../../import/vaultTeamFolders.js'
import { useGroupStore } from '../../store/modules/group.js'
import { useImportStore } from '../../store/modules/import.js'
import { useShareStore } from '../../store/modules/share.js'
import { useTeamFolderStore } from '../../store/modules/teamFolder.js'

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

	components: { NcCheckboxRadioSwitch, NcSelect, NcTextField },

	data() {
		return {
			store: useImportStore(),
			sharing: useVaultSharingStore(),
			searchTimer: null,
		}
	},

	computed: {
		/**
		 * The team folders the importer can write into.
		 *
		 * @return {Array<object>}
		 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
		 */
		teamFolders() {
			const teamFolderStore = useTeamFolderStore()
			return writableTeamFolders(
				teamFolderStore.owned,
				teamFolderStore.memberOf,
			)
		},

		/**
		 * The number of passwords per vault.
		 *
		 * @return {{[vault: string]: number}}
		 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
		 */
		counts() {
			return vaultPasswordCounts(this.store.rows)
		},

		/**
		 * The groups of vaults that would land in one place.
		 *
		 * @return {Array<Array<string>>}
		 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
		 */
		collisions() {
			return destinationCollisions(this.sharing.destinations)
		},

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

	/**
	 * Read the team folders and propose a destination per vault when the step opens.
	 *
	 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
	 */
	async mounted() {
		try {
			await useTeamFolderStore().fetchTeamFolders()
		} catch {
			// Without the list every vault proposes a new team folder.
		}
		this.sharing.proposeDestinations(
			this.store.teamFolderVaults,
			this.teamFolders,
		)
	},

	beforeUnmount() {
		clearTimeout(this.searchTimer)
	},

	methods: {
		/**
		 * Where a vault lands; a new team folder named after it until proposed.
		 *
		 * @param {string} vault The vault name.
		 * @return {{kind: string, teamFolderId?: string, name: string}}
		 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
		 */
		destinationOf(vault) {
			return (
				this.sharing.destinations[vault] ?? {
					kind: DESTINATION_NEW,
					name: vault,
				}
			)
		},

		/**
		 * The destination choices of a vault.
		 *
		 * @param {string} vault The vault name.
		 * @return {Array<object>}
		 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
		 */
		optionsFor(vault) {
			return destinationOptions(vault, {
				teamFolders: this.teamFolders,
				translate: t,
			})
		},

		/**
		 * The option that shows a vault's current destination.
		 *
		 * @param {string} vault The vault name.
		 * @return {object|undefined}
		 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
		 */
		selectedOption(vault) {
			const key = destinationKey(this.destinationOf(vault))
			return this.optionsFor(vault).find((option) => option.key === key)
		},

		/**
		 * Take the picked destination; a new team folder keeps a name already typed.
		 *
		 * @param {string} vault The vault name.
		 * @param {object|null} option The picked option.
		 * @return {void}
		 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
		 */
		onDestination(vault, option) {
			if (!option) {
				return
			}
			const current = this.destinationOf(vault)
			const destination =
				option.destination.kind === DESTINATION_NEW
				&& current.kind === DESTINATION_NEW
					? current
					: option.destination
			this.sharing.setDestination(vault, destination)
		},

		/**
		 * Rename the new team folder of a vault.
		 *
		 * @param {string} vault The vault name.
		 * @param {string} name The typed name.
		 * @return {void}
		 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
		 */
		onNewName(vault, name) {
			this.sharing.setDestination(vault, { kind: DESTINATION_NEW, name })
		},

		/**
		 * The current members of an existing team folder, as one read-only line.
		 *
		 * @param {string} teamFolderId The team folder id.
		 * @return {string}
		 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
		 */
		existingMembers(teamFolderId) {
			const teamFolder = this.teamFolders.find(
				(tf) => String(tf.id) === teamFolderId,
			)
			const members = (teamFolder?.members ?? []).map(
				(m) => m.displayName ?? m.label ?? m.memberId ?? m.userId ?? m.id,
			)
			return members.length > 0
				? members.join(', ')
				: t('keepiq', 'Only the owner')
		},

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
.vault-team-folders__table {
	width: 100%;
	border-collapse: collapse;
}

.vault-team-folders__table th,
.vault-team-folders__table td {
	padding: 4px 8px;
	text-align: start;
	vertical-align: top;
}

.vault-team-folders__collision {
	color: var(--color-warning-text);
}

.vault-team-folders__members {
	width: 100%;
}
</style>
