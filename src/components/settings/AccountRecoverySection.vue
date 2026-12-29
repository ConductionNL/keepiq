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
				<NcSelect
					v-model="officers"
					multiple
					label="displayName"
					trackBy="userId"
					:inputLabel="t('keepiq', 'Officers')"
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
		 */
		maxThreshold() {
			return Math.max(1, this.officerList.length)
		},

		/** @return {boolean} Whether the threshold is above the picks. */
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
		try {
			const response = await axios.get(generateUrl(API))
			this.apply(response.data)
			await this.resolveOfficers(response.data?.officers ?? [])
		} catch {
			// The section stays on its defaults.
		}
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
			const found = new Map()
			const missing = []
			for (const userId of userIds) {
				try {
					const rows = await this.fetchMembers(userId)
					const row = rows.find((candidate) => candidate.userId === userId)
					if (row) {
						found.set(userId, row)
					} else {
						missing.push(userId)
					}
				} catch {
					// Keep the id as its own label when the lookup fails.
				}
			}
			this.officers = userIds.map(
				(userId) =>
					found.get(userId) ?? {
						userId,
						displayName: userId,
						vaultStatus: 'active',
					},
			)
			this.missingOfficers = missing
		},

		/**
		 * @param {string} term The search term.
		 * @return {Promise<object[]>} The matching users.
		 */
		async fetchMembers(term) {
			const response = await axios.get(generateUrl(MEMBERS), {
				params: { search: term, limit: SEARCH_LIMIT },
			})
			return response.data?.results ?? []
		},

		/**
		 * Search users after a short pause in typing.
		 *
		 * @param {string} term What the administrator typed.
		 * @return {void}
		 */
		search(term) {
			clearTimeout(this.searchTimer)
			if (term.trim() === '') {
				this.options = []
				return
			}
			this.searchTimer = setTimeout(async () => {
				this.searching = true
				try {
					this.options = await this.fetchMembers(term.trim())
				} catch {
					this.options = []
				} finally {
					this.searching = false
				}
			}, SEARCH_DELAY_MS)
		},

		/**
		 * Only users with an active vault can be officers.
		 *
		 * @param {object} option The user row.
		 * @return {boolean}
		 */
		isSelectable(option) {
			return option.vaultStatus === 'active'
		},

		/**
		 * @param {object} option The user row.
		 * @return {string} Display name and user id.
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
			this.busy = true
			this.error = null
			try {
				await confirmPasswordFirst()
				const response = await axios.put(generateUrl(API), {
					policy: this.policy,
					officers: this.officerList,
					threshold: this.threshold,
				})
				this.removedOfficers = response.data?.removed ?? []
				this.apply(response.data)
				await this.resolveOfficers(response.data?.officers ?? [])
			} catch (e) {
				this.error = e?.response?.data?.message || e?.message
			} finally {
				this.busy = false
			}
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
