<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Admin section for organisation account recovery (crypto-organisation-
  account-recovery D2, D5, D7): the policy, the officers, the threshold, and
  the active key's fingerprint to publish internally. Saving asks for the
  administrator's password again.

  @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
-->
<template>
	<CnSettingsSection
		:name="t('keepiq', 'Account recovery')"
		:description="
			t(
				'keepiq',
				'Let users who forgot their master password get their vault back, approved by recovery officers you name.',
			)
		">
		<div class="account-recovery" data-testid="account-recovery-section">
			<label class="account-recovery__field">
				<span>{{ t('keepiq', 'Policy') }}</span>
				<select v-model="policy" data-testid="account-recovery-policy">
					<option value="off">{{ t('keepiq', 'Off') }}</option>
					<option value="optional">
						{{ t('keepiq', 'Users may enrol') }}
					</option>
					<option value="required">
						{{ t('keepiq', 'Every user is enrolled') }}
					</option>
				</select>
			</label>
			<div class="account-recovery__field">
				<span>{{ t('keepiq', 'Officers') }}</span>
				<NcSelect
					v-model="officers"
					multiple
					label="displayName"
					trackBy="userId"
					:ariaLabelCombobox="t('keepiq', 'Officers')"
					:options="options"
					:loading="searching"
					:filterable="false"
					:selectable="isSelectable"
					:placeholder="t('keepiq', 'Search users by name')"
					data-testid="account-recovery-officers"
					@search="search">
					<template #option="option">
						<span class="account-recovery__option">
							{{ optionLabel(option) }}
						</span>
						<span
							v-if="option.vaultStatus !== 'active'"
							class="account-recovery__hint"
							data-testid="account-recovery-unavailable">
							{{
								t(
									'keepiq',
									'Not available: has not set up a vault yet',
								)
							}}
						</span>
					</template>
					<template #selected-option="option">
						{{ optionLabel(option) }}
					</template>
				</NcSelect>
				<p
					v-if="missingOfficers.length > 0"
					class="account-recovery__hint"
					data-testid="account-recovery-missing">
					{{
						t('keepiq', 'These accounts no longer exist: {ids}', {
							ids: missingOfficers.join(', '),
						})
					}}
				</p>
			</div>
			<label class="account-recovery__field">
				<span>{{ t('keepiq', 'Approvals needed') }}</span>
				<input
					v-model.number="threshold"
					type="number"
					min="1"
					:max="maxThreshold"
					data-testid="account-recovery-threshold" />
				<span
					class="account-recovery__hint"
					data-testid="account-recovery-threshold-hint">
					{{
						t('keepiq', 'Enter a number from 1 to {max}.', {
							max: maxThreshold,
						})
					}}
				</span>
			</label>
			<NcButton
				variant="primary"
				:disabled="busy || thresholdTooHigh"
				data-testid="account-recovery-save"
				@click="save">
				{{ t('keepiq', 'Save') }}
			</NcButton>
			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>

			<template v-if="activeKey">
				<p data-testid="account-recovery-fingerprint">
					{{
						t('keepiq', 'Recovery key fingerprint: {fingerprint}', {
							fingerprint: activeKey.fingerprint,
						})
					}}
				</p>
				<p class="account-recovery__hint">
					{{
						t(
							'keepiq',
							'Publish this fingerprint internally, so users can check it before they enrol.',
						)
					}}
				</p>
				<NcButton
					variant="secondary"
					:disabled="busy"
					data-testid="account-recovery-retire"
					@click="retire">
					{{ t('keepiq', 'Retire this recovery key') }}
				</NcButton>
			</template>
			<p v-else-if="policy !== 'off'" class="account-recovery__hint">
				{{
					t(
						'keepiq',
						'No recovery key yet. One of the officers creates it in their Keepiq settings.',
					)
				}}
			</p>
			<NcNoteCard
				v-if="removedOfficers.length > 0"
				type="warning"
				data-testid="account-recovery-removed">
				{{
					t(
						'keepiq',
						'Removed officers lose their copy now, but may have opened it before. Have an officer create a new recovery key.',
					)
				}}
			</NcNoteCard>
		</div>
	</CnSettingsSection>
</template>

<script>
import { CnSettingsSection } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcNoteCard, NcSelect } from '@nextcloud/vue'
import { confirmPasswordFirst } from '../../utils/passwordConfirmation.js'

const API = '/apps/keepiq/api/v1/recovery/admin'
const MEMBERS = '/apps/keepiq/api/v1/admin/members'
const SEARCH_LIMIT = 20
const SEARCH_DELAY_MS = 250

export default {
	name: 'AccountRecoverySection',
	components: { CnSettingsSection, NcButton, NcNoteCard, NcSelect },

	data() {
		return {
			policy: 'off',
			officers: [],
			missingOfficers: [],
			options: [],
			searching: false,
			searchTimer: null,
			threshold: 1,
			activeKey: null,
			removedOfficers: [],
			busy: false,
			error: null,
		}
	},

	computed: {
		/**
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		officerList() {
			return this.officers.map((officer) => officer.userId)
		},

		/**
		 * The highest threshold the picks allow.
		 *
		 * @return {number}
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		maxThreshold() {
			return Math.max(1, this.officerList.length)
		},

		/**
		 * @return {boolean} Whether the threshold is above the picks.
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		thresholdTooHigh() {
			return this.threshold > this.maxThreshold
		},
	},

	/**
	 * Load the current settings.
	 *
	 * @return {Promise<void>}
	 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
	 */
	async created() {
		// Counts the searches, so an older answer never replaces a newer one.
		this.searchRun = 0
		try {
			const response = await axios.get(generateUrl(API))
			this.apply(response.data)
			await this.resolveOfficers(response.data?.officers ?? [])
		} catch {
			// The section stays on its defaults.
		}
		this.runSearch('')
	},

	beforeUnmount() {
		clearTimeout(this.searchTimer)
	},

	methods: {
		/**
		 * @param {object} data The settings from the server.
		 * @return {void}
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		apply(data) {
			this.policy = data?.policy ?? 'off'
			this.officers = (data?.officers ?? []).map((userId) => ({
				userId,
				displayName: userId,
				vaultStatus: 'active',
			}))
			this.missingOfficers = []
			this.threshold = data?.threshold ?? 1
			if ('activeKey' in (data ?? {})) {
				this.activeKey = data.activeKey
			}
		},

		/**
		 * Look up the stored officers' display names; mark the ones whose account is gone.
		 *
		 * @param {string[]} userIds The stored officer ids.
		 * @return {Promise<void>}
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		async resolveOfficers(userIds) {
			const rows = await Promise.all(
				userIds.map((id) => this.lookupOfficer(id)),
			)
			this.officers = userIds.map(
				(userId, i) =>
					rows[i] ?? {
						userId,
						displayName: userId,
						vaultStatus: 'active',
					},
			)
			this.missingOfficers = userIds.filter((_, i) => rows[i] === null)
		},

		/**
		 * @param {string} userId The stored officer id.
		 * @return {Promise<object|null|undefined>} The user row, null when the account is gone, undefined when the lookup failed.
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		async lookupOfficer(userId) {
			try {
				const rows = await this.fetchMembers(userId)
				return rows.find((row) => row.userId === userId) ?? null
			} catch {
				return undefined
			}
		},

		/**
		 * @param {string} term The search term.
		 * @param {string} [status] Vault status filter, '' for all.
		 * @return {Promise<object[]>} The matching users.
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		async fetchMembers(term, status = '') {
			const response = await axios.get(generateUrl(MEMBERS), {
				params: { search: term, status, limit: SEARCH_LIMIT },
			})
			return response.data?.results ?? []
		},

		/**
		 * Search users after a short pause in typing; without a term the
		 * list holds the users who can be picked.
		 *
		 * @param {string} term What the administrator typed.
		 * @return {void}
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		search(term) {
			clearTimeout(this.searchTimer)
			const trimmed = term.trim()
			if (trimmed === '') {
				this.runSearch('')
				return
			}
			this.searchTimer = setTimeout(
				() => this.runSearch(trimmed),
				SEARCH_DELAY_MS,
			)
		},

		/**
		 * @param {string} term The trimmed search term; '' lists the users with a vault.
		 * @return {Promise<void>}
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		async runSearch(term) {
			const run = ++this.searchRun
			this.searching = true
			let rows
			try {
				rows = await this.fetchMembers(term, term === '' ? 'active' : '')
			} catch {
				rows = []
			}
			if (run === this.searchRun) {
				this.options = rows
				this.searching = false
			}
		},

		/**
		 * Only users with an active vault can be officers.
		 *
		 * @param {object} option The user row.
		 * @return {boolean}
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		isSelectable(option) {
			return option.vaultStatus === 'active'
		},

		/**
		 * @param {object} option The user row.
		 * @return {string} Display name and user id.
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		optionLabel(option) {
			return option.displayName && option.displayName !== option.userId
				? `${option.displayName} (${option.userId})`
				: option.userId
		},

		/**
		 * Save after a password confirmation.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		async save() {
			if (this.thresholdTooHigh) {
				return
			}
			await this.guarded(async () => {
				await confirmPasswordFirst()
				await this.store(await axios.put(generateUrl(API), this.payload()))
			})
		},

		/**
		 * Run a request with the busy flag and the error note around it.
		 *
		 * @param {() => Promise<void>} request The async work.
		 * @return {Promise<void>}
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		async guarded(request) {
			this.busy = true
			this.error = null
			try {
				await request()
			} catch (e) {
				this.error = e?.response?.data?.message || e?.message
			} finally {
				this.busy = false
			}
		},

		/**
		 * @return {object} The settings the form holds.
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		payload() {
			return {
				policy: this.policy,
				officers: this.officerList,
				threshold: this.threshold,
			}
		},

		/**
		 * @param {object} response The saved settings.
		 * @return {Promise<void>}
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-administrators-name-recovery-officers-a-threshold-and-a-policy
		 */
		async store(response) {
			this.removedOfficers = response.data?.removed ?? []
			this.apply(response.data)
			await this.resolveOfficers(response.data?.officers ?? [])
		},

		/**
		 * Retire the active key after a password confirmation.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-enrolments-and-officer-copies-follow-the-suite
		 */
		async retire() {
			this.busy = true
			this.error = null
			try {
				await confirmPasswordFirst()
				await axios.post(
					generateUrl(`${API}/keys/${this.activeKey.id}/retire`),
				)
				this.activeKey = null
			} catch (e) {
				this.error = e?.response?.data?.message || e?.message
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.account-recovery {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.account-recovery__field {
	display: flex;
	flex-direction: column;
	gap: 4px;
	max-width: 400px;
}

.account-recovery__option {
	display: block;
}

.account-recovery__hint {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}
</style>
