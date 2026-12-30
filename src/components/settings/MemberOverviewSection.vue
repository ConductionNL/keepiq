<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Admin "Members" section (admin-member-overview-and-offboarding §3.1).
  Lists every Nextcloud user with their vault status, filtered by status and
  searched by user id or display name. A row action opens a dialog: the team
  offboarding form with the user filled in, or the suite revocation form with the
  user's active suite id filled in. Metadata only: no certificate,
  key or ciphertext ever reaches this component.

  @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-lists-vault-status-per-user
-->
<template>
	<CnSettingsSection
		wide
		:name="t('keepiq', 'Members')"
		:description="
			t(
				'keepiq',
				'See which users have set up a vault. Start offboarding or revoke a suite from a row.',
			)
		">
		<div class="member-overview" data-testid="member-overview-section">
			<div class="member-overview__filters">
				<NcSelect
					v-model="statusOption"
					class="member-overview__filter"
					:options="statusOptions"
					label="label"
					:clearable="false"
					:inputLabel="t('keepiq', 'Vault status')"
					data-testid="member-overview-status"
					@update:modelValue="reload" />
				<NcTextField
					v-model="search"
					class="member-overview__filter"
					:label="t('keepiq', 'Search users')"
					data-testid="member-overview-search"
					@update:modelValue="reload" />
				<NcButton
					variant="secondary"
					data-testid="member-revoke-by-id"
					@click="openRevoke(null, $event)">
					{{ t('keepiq', 'Revoke or reinstate a suite by ID') }}
				</NcButton>
			</div>

			<NcNoteCard
				v-if="store.error"
				type="error"
				data-testid="member-overview-error">
				{{ t('keepiq', 'Could not load the members.') }}
			</NcNoteCard>

			<CnDataTable
				:columns="columns"
				:rows="store.members"
				:loading="store.loading"
				rowKey="userId"
				:emptyText="t('keepiq', 'No users match this filter.')"
				data-testid="member-overview-table">
				<template #column-vaultStatus="{ row }">
					<span :data-testid="'member-status-' + row.userId">{{
						statusLabel(row.vaultStatus)
					}}</span>
				</template>
				<template #column-hasEmergencyContact="{ row }">
					{{
						row.hasEmergencyContact
							? t('keepiq', 'Yes')
							: t('keepiq', 'No')
					}}
				</template>
				<template #row-actions="{ row }">
					<div class="member-overview__actions">
						<NcButton
							variant="tertiary"
							:data-testid="'member-offboard-' + row.userId"
							@click="openOffboard(row, $event)">
							{{ t('keepiq', 'Offboard') }}
						</NcButton>
						<NcButton
							v-if="row.activeSuiteId"
							variant="tertiary"
							:data-testid="'member-revoke-' + row.userId"
							@click="openRevoke(row, $event)">
							{{ t('keepiq', 'Revoke suite') }}
						</NcButton>
					</div>
				</template>
			</CnDataTable>

			<div class="member-overview__paging">
				<NcButton
					:disabled="offset === 0 || store.loading"
					data-testid="member-overview-previous"
					@click="page(-1)">
					{{ t('keepiq', 'Previous') }}
				</NcButton>
				<NcButton
					:disabled="!store.hasMore || store.loading"
					data-testid="member-overview-next"
					@click="page(1)">
					{{ t('keepiq', 'Next') }}
				</NcButton>
			</div>

			<RevokeSuiteDialog
				v-if="dialog === 'revoke'"
				:open="true"
				:member="dialogRow"
				:suiteId="dialogRow?.activeSuiteId || ''"
				@revoked="load"
				@close="closeDialog" />
			<OffboardUserDialog
				v-if="dialog === 'offboard'"
				:open="true"
				:leavingUser="
					dialogRow
						? {
								userId: dialogRow.userId,
								displayName:
									dialogRow.displayName || dialogRow.userId,
							}
						: null
				"
				@close="closeDialog" />
		</div>
	</CnSettingsSection>
</template>

<script>
import { CnDataTable, CnSettingsSection } from '@conduction/nextcloud-vue'
import { NcButton, NcNoteCard, NcSelect, NcTextField } from '@nextcloud/vue'
import OffboardUserDialog from '../../dialogs/OffboardUserDialog.vue'
import RevokeSuiteDialog from '../../dialogs/RevokeSuiteDialog.vue'
import {
	MEMBER_PAGE_SIZE,
	useMemberOverviewStore,
} from '../../store/modules/memberOverview.js'

export default {
	name: 'MemberOverviewSection',

	components: {
		CnDataTable,
		CnSettingsSection,
		NcButton,
		NcNoteCard,
		NcSelect,
		NcTextField,
		OffboardUserDialog,
		RevokeSuiteDialog,
	},

	/**
	 * The form and dialog state.
	 *
	 * @return {object}
	 * @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-acts-on-a-member-row
	 */
	data() {
		return {
			statusOption: null,
			search: '',
			offset: 0,
			/** Which action dialog is open: '', 'revoke' or 'offboard'. */
			dialog: '',
			/** The member row the open dialog started on, null for by suite id. */
			dialogRow: null,
			/** The button that opened the dialog, focused again on close. */
			opener: null,
		}
	},

	computed: {
		/**
		 * The member overview store.
		 *
		 * @return {object}
		 * @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-lists-vault-status-per-user
		 */
		store() {
			return useMemberOverviewStore()
		},

		/**
		 * Status filter choices; the first means every status.
		 *
		 * @return {Array<{id: string, label: string}>}
		 * @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-lists-vault-status-per-user
		 */
		statusOptions() {
			return [
				{ id: '', label: this.t('keepiq', 'All statuses') },
				{ id: 'none', label: this.statusLabel('none') },
				{ id: 'active', label: this.statusLabel('active') },
				{ id: 'revoked', label: this.statusLabel('revoked') },
				{ id: 'compromised', label: this.statusLabel('compromised') },
			]
		},

		/**
		 * Table columns.
		 *
		 * @return {Array<{key: string, label: string}>}
		 * @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-lists-vault-status-per-user
		 */
		columns() {
			return [
				{ key: 'displayName', label: this.t('keepiq', 'User') },
				{ key: 'userId', label: this.t('keepiq', 'User ID') },
				{ key: 'vaultStatus', label: this.t('keepiq', 'Vault') },
				{ key: 'secretCount', label: this.t('keepiq', 'Secrets') },
				{
					key: 'teamFolderMemberships',
					label: this.t('keepiq', 'Team folders'),
				},
				{
					key: 'hasEmergencyContact',
					label: this.t('keepiq', 'Emergency contact'),
				},
			]
		},
	},

	/**
	 * @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-lists-vault-status-per-user
	 */
	created() {
		this.statusOption = this.statusOptions[0]
		this.store.fetchMembers({ status: '', search: '', offset: 0 })
	},

	methods: {
		/**
		 * The translated label for a vault status.
		 *
		 * @param {string} status One of none, active, revoked, compromised.
		 * @return {string}
		 * @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-lists-vault-status-per-user
		 */
		statusLabel(status) {
			return (
				{
					none: this.t('keepiq', 'Not set up'),
					active: this.t('keepiq', 'Active'),
					revoked: this.t('keepiq', 'Revoked'),
					compromised: this.t('keepiq', 'Compromised'),
				}[status] ?? status
			)
		},

		/**
		 * Open the revoke suite dialog for a row, or for a suite by id.
		 *
		 * @param {object|null} row The member row, null for the by suite id action.
		 * @param {Event} event The click, whose button gets focus back on close.
		 * @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-acts-on-a-member-row
		 */
		openRevoke(row, event) {
			this.opener = event?.currentTarget ?? null
			this.dialogRow = row
			this.dialog = 'revoke'
		},

		/**
		 * Open the offboarding dialog with the row's user as the leaving user.
		 *
		 * @param {object} row The member row.
		 * @param {Event} event The click, whose button gets focus back on close.
		 * @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-acts-on-a-member-row
		 */
		openOffboard(row, event) {
			this.opener = event?.currentTarget ?? null
			this.dialogRow = row
			this.dialog = 'offboard'
		},

		/**
		 * Close the open dialog and give focus back to the action that opened it.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-acts-on-a-member-row
		 */
		async closeDialog() {
			this.dialog = ''
			this.dialogRow = null
			await this.$nextTick()
			this.opener?.focus?.()
			this.opener = null
		},

		/**
		 * Load the first page again after the filter or search changed.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-lists-vault-status-per-user
		 */
		reload() {
			this.offset = 0
			return this.load()
		},

		/**
		 * Move one page forward or back.
		 *
		 * @param {number} direction 1 for next, -1 for previous.
		 * @return {Promise<void>}
		 * @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-lists-vault-status-per-user
		 */
		page(direction) {
			this.offset = Math.max(0, this.offset + direction * MEMBER_PAGE_SIZE)
			return this.load()
		},

		/**
		 * Fetch the current page with the current filter.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/admin-member-overview/spec.md#requirement-administrator-lists-vault-status-per-user
		 */
		load() {
			return this.store.fetchMembers({
				status: this.statusOption?.id ?? '',
				search: this.search,
				offset: this.offset,
			})
		},
	},
}
</script>

<style scoped>
.member-overview {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.member-overview__filters {
	display: flex;
	gap: 12px;
	flex-wrap: wrap;
	align-items: flex-end;
}

.member-overview__filter {
	min-width: 220px;
}

.member-overview__actions,
.member-overview__paging {
	display: flex;
	gap: 8px;
}
</style>
