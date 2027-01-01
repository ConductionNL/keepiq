<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Admin section for the Passwork sync (passwork-sync 4.2, board
  keepiq/KqAdminPasswork): who may run the sync (sync owners), where the link
  with Passwork is managed (Integriq), and the stop at cutover. The section
  never sees a Passwork token or master password: the link lives in Integriq
  and the master password stays an ordinary secret of the owner.

  The root id section-passwork-sync is the anchor lib/Settings/connections.json
  links the passwork connection to (REQ-PWS-001). Keep it stable.

  @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
-->
<template>
	<CnSettingsSection
		id="section-passwork-sync"
		:name="t('keepiq', 'Passwork sync')"
		:description="
			t(
				'keepiq',
				'Copies Passwork vaults into Keepiq team folders until cutover. The link itself lives in Integriq; Keepiq decides who may run the sync and when it stops.',
			)
		">
		<div class="passwork-admin" data-testid="passwork-sync-section">
			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>

			<NcNoteCard
				v-if="admin.stopped"
				type="info"
				data-testid="passwork-sync-stopped">
				<p>{{ stoppedText }}</p>
				<p>
					{{
						t(
							'keepiq',
							'The synced secrets stay in their team folder. Rotate the critical secrets now that they live only in Keepiq.',
						)
					}}
				</p>
			</NcNoteCard>

			<section class="passwork-admin__card">
				<h3>{{ t('keepiq', 'Connection with Passwork') }}</h3>
				<p>
					{{
						t(
							'keepiq',
							'Integriq keeps only the path and the status of each call to Passwork, never the body and never the headers.',
						)
					}}
				</p>
				<a
					class="passwork-admin__link"
					:href="integriqUrl"
					data-testid="passwork-sync-integriq-link">
					{{ t('keepiq', 'Manage connection in Integriq') }}
				</a>
			</section>

			<section class="passwork-admin__card">
				<h3>{{ t('keepiq', 'Sync owners') }}</h3>
				<p>
					{{
						t(
							'keepiq',
							'Only these users see Sync Passwork and may call Passwork through Keepiq.',
						)
					}}
				</p>
				<ul
					v-if="admin.owners.length"
					class="passwork-admin__owners"
					data-testid="passwork-sync-owners">
					<li
						v-for="owner in admin.owners"
						:key="owner"
						:data-testid="`passwork-sync-owner-${owner}`">
						<span>{{ owner }}</span>
						<NcButton
							variant="tertiary"
							:disabled="busy || admin.stopped"
							:aria-label="removeLabel(owner)"
							@click="removeOwner(owner)">
							{{ t('keepiq', 'Remove') }}
						</NcButton>
					</li>
				</ul>
				<p v-else class="passwork-admin__empty">
					{{ t('keepiq', 'No sync owners yet.') }}
				</p>
				<div v-if="!admin.stopped" class="passwork-admin__add">
					<NcSelect
						v-model="candidate"
						class="passwork-admin__picker"
						:options="userOptions"
						label="displayName"
						:filterable="false"
						:loading="searching"
						:inputLabel="t('keepiq', 'Add owner')"
						data-testid="passwork-sync-owner-picker"
						@search="onSearch" />
					<NcButton
						:disabled="busy || !candidate"
						data-testid="passwork-sync-owner-add"
						@click="addOwner">
						{{ t('keepiq', 'Add owner') }}
					</NcButton>
				</div>
				<p class="passwork-admin__hint">
					{{
						t(
							'keepiq',
							'Pick someone with a Passwork account that can open every vault. The sync only sees what that account sees.',
						)
					}}
				</p>
			</section>

			<section v-if="!admin.stopped" class="passwork-admin__card">
				<h3>{{ t('keepiq', 'Stop sync') }}</h3>
				<p>
					{{
						t(
							'keepiq',
							'For after cutover. The secrets stay in Keepiq, but nobody can call Passwork through Keepiq any more.',
						)
					}}
				</p>
				<NcButton
					variant="error"
					:disabled="busy"
					data-testid="passwork-sync-stop"
					@click="confirmOpen = true">
					{{ t('keepiq', 'Stop sync') }}
				</NcButton>
			</section>

			<PassworkStopConfirmDialog
				:open="confirmOpen"
				:busy="busy"
				@confirm="stop"
				@close="confirmOpen = false" />
		</div>
	</CnSettingsSection>
</template>

<script>
import { CnSettingsSection } from '@conduction/nextcloud-vue'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcNoteCard, NcSelect } from '@nextcloud/vue'
import PassworkStopConfirmDialog from '../../dialogs/PassworkStopConfirmDialog.vue'
import { INTEGRIQ_CONNECTIONS_PATH } from '../../services/connectionRegistry.js'
import { useMemberOverviewStore } from '../../store/modules/memberOverview.js'
import { usePassworkSyncStore } from '../../store/modules/passworkSync.js'

export default {
	name: 'PassworkSyncSection',

	components: {
		CnSettingsSection,
		NcButton,
		NcNoteCard,
		NcSelect,
		PassworkStopConfirmDialog,
	},

	data() {
		return {
			candidate: null,
			userOptions: [],
			searching: false,
			busy: false,
			confirmOpen: false,
			error: null,
		}
	},

	computed: {
		/**
		 * @spec exclude Store-ref passthrough: returns the Pinia sync store.
		 */
		store() {
			return usePassworkSyncStore()
		},

		/**
		 * The admin state: owners and the stop.
		 *
		 * @return {{owners: string[], stopped: boolean, stoppedAt: ?string, stoppedBy: ?string}}
		 * @spec exclude Store-state passthrough: returns the admin state of the sync store.
		 */
		admin() {
			return this.store.admin
		},

		/**
		 * @spec exclude URL passthrough: Integriq's connections overview for Keepiq.
		 */
		integriqUrl() {
			return generateUrl(INTEGRIQ_CONNECTIONS_PATH)
		},

		/**
		 * When and by whom the sync was stopped.
		 *
		 * @return {string}
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
		 */
		stoppedText() {
			return this.t('keepiq', 'The sync was stopped on {date} by {user}.', {
				date: this.admin.stoppedAt || '',
				user: this.admin.stoppedBy || '',
			})
		},
	},

	async mounted() {
		await this.request(() => this.store.fetchAdmin())
	},

	methods: {
		/**
		 * The accessible label of an owner's remove button.
		 *
		 * @param {string} owner The user id.
		 * @return {string}
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
		 */
		removeLabel(owner) {
			return this.t('keepiq', 'Remove {user} as owner', { user: owner })
		},

		/**
		 * Run one request with the busy flag and a readable error.
		 *
		 * @param {function(): Promise} call The request.
		 * @return {Promise<void>}
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
		 */
		async request(call) {
			this.busy = true
			this.error = null
			try {
				await call()
			} catch (error) {
				this.error = this.refusal(error)
			} finally {
				this.busy = false
			}
		},

		/**
		 * The message of a refused request.
		 *
		 * @param {unknown} error What the request threw.
		 * @return {string}
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
		 */
		refusal(error) {
			const fallback = this.t(
				'keepiq',
				'The Passwork sync settings could not be saved.',
			)
			return error?.response?.data?.message || fallback
		},

		/**
		 * Fill the user picker from the admin member endpoint.
		 *
		 * @param {string} query The typed search.
		 * @return {Promise<void>}
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
		 */
		async onSearch(query) {
			this.searching = true
			try {
				this.userOptions = await useMemberOverviewStore().searchUsers(
					query ?? '',
				)
			} catch {
				this.userOptions = []
			} finally {
				this.searching = false
			}
		},

		/**
		 * Add the picked user as a sync owner.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
		 * @return {Promise<void>}
		 */
		async addOwner() {
			const userId = this.candidate?.userId
			if (!userId || this.admin.owners.includes(userId)) {
				this.candidate = null
				return
			}
			await this.request(() =>
				this.store.saveOwners([...this.admin.owners, userId]),
			)
			this.candidate = null
		},

		/**
		 * Remove one sync owner.
		 *
		 * @param {string} owner The user id.
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
		 * @return {Promise<void>}
		 */
		async removeOwner(owner) {
			await this.request(() =>
				this.store.saveOwners(
					this.admin.owners.filter((row) => row !== owner),
				),
			)
		},

		/**
		 * Stop the sync after the confirmation.
		 *
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
		 * @return {Promise<void>}
		 */
		async stop() {
			await this.request(() => this.store.stopSync())
			this.confirmOpen = false
		},
	},
}
</script>

<style scoped>
.passwork-admin {
	display: flex;
	flex-direction: column;
	gap: 16px;
}

.passwork-admin__card h3 {
	margin: 0 0 4px;
	font-weight: bold;
}

.passwork-admin__owners {
	margin: 8px 0;
}

.passwork-admin__owners li {
	display: flex;
	align-items: center;
	justify-content: space-between;
	max-width: 480px;
}

.passwork-admin__add {
	display: flex;
	align-items: flex-end;
	gap: 8px;
}

.passwork-admin__picker {
	min-width: 280px;
}

.passwork-admin__link {
	color: var(--color-primary-element);
	text-decoration: underline;
}

.passwork-admin__hint,
.passwork-admin__empty {
	color: var(--color-text-maxcontrast);
}
</style>
