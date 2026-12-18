<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Admin section "Deposit folders": the team folder where each client's
  environment login requests are filed (REQ-ELH-004). One row per client with
  a folder, and a form to set or change one. A client without a folder cannot
  be asked for a login, so an empty folder id clears the row. The ids are typed
  as text: the client list needs handover staff and team folders are listed per
  user, so neither can fill a picker for an administrator.

  @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
-->
<template>
	<CnSettingsSection
		:name="t('keepiq', 'Deposit folders')"
		:description="
			t(
				'keepiq',
				'The team folder where the login requests of a client are filed. A client without a folder cannot be asked for a login.',
			)
		">
		<div class="kq-deposit" data-testid="deposit-folders">
			<NcLoadingIcon v-if="loading" :size="24" />
			<p
				v-if="error"
				role="alert"
				class="kq-deposit__error"
				data-testid="deposit-folders-error">
				{{ error }}
			</p>

			<table
				v-if="!loading && clientIds.length"
				class="kq-deposit__table"
				data-testid="deposit-folders-list">
				<thead>
					<tr>
						<th scope="col">
							{{ t('keepiq', 'Client') }}
						</th>
						<th scope="col">
							{{ t('keepiq', 'Team folder') }}
						</th>
						<th scope="col" />
					</tr>
				</thead>
				<tbody>
					<tr
						v-for="id in clientIds"
						:key="id"
						:data-testid="'deposit-folders-row-' + id">
						<td>{{ id }}</td>
						<td>{{ folders[id] }}</td>
						<td class="kq-deposit__actions">
							<NcButton
								variant="tertiary"
								:disabled="busy"
								:data-testid="'deposit-folders-clear-' + id"
								@click="store(id, '')">
								{{ t('keepiq', 'Clear') }}
							</NcButton>
						</td>
					</tr>
				</tbody>
			</table>

			<div class="kq-deposit__row">
				<label class="kq-deposit__label">
					{{ t('keepiq', 'Client') }}
					<input
						v-model="clientId"
						type="text"
						maxlength="255"
						data-testid="deposit-folders-client" />
				</label>
				<label class="kq-deposit__label">
					{{ t('keepiq', 'Team folder') }}
					<input
						v-model="folderId"
						type="text"
						maxlength="255"
						data-testid="deposit-folders-folder" />
				</label>
			</div>
			<NcButton
				variant="secondary"
				:disabled="busy || clientId.trim() === ''"
				data-testid="deposit-folders-save"
				@click="save">
				{{ t('keepiq', 'Save') }}
			</NcButton>
		</div>
	</CnSettingsSection>
</template>

<script>
import { CnSettingsSection } from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'
import { NcButton, NcLoadingIcon } from '@nextcloud/vue'
import { depositFoldersApi, errorMessage } from '../../handover/api.js'

export default {
	name: 'DepositFoldersSection',

	components: {
		CnSettingsSection,
		NcButton,
		NcLoadingIcon,
	},

	data() {
		return {
			loading: true,
			busy: false,
			error: '',
			folders: {},
			clientId: '',
			folderId: '',
		}
	},

	computed: {
		/**
		 * The clients that have a deposit folder, in id order.
		 *
		 * @return {string[]}
		 * @spec exclude Presentation only.
		 */
		clientIds() {
			return Object.keys(this.folders).sort()
		},
	},

	/**
	 * Load the folders.
	 *
	 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
	 */
	async created() {
		await this.run(() => depositFoldersApi.get())
		this.loading = false
	},

	methods: {
		t,

		/**
		 * Run a call that answers the folders, and show its refusal.
		 *
		 * @param {function(): Promise<object>} call The call.
		 * @return {Promise<boolean>} Whether it succeeded.
		 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
		 */
		async run(call) {
			this.busy = true
			this.error = ''
			try {
				const answer = await call()
				this.folders = { ...(answer?.folders ?? {}) }
				return true
			} catch (e) {
				this.fail(e)
				return false
			} finally {
				this.busy = false
			}
		},

		/**
		 * Show the refusal of a failed call.
		 *
		 * @param {Error} e The axios error.
		 * @return {void}
		 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
		 */
		fail(e) {
			const fallback = t('keepiq', 'The deposit folders could not be saved.')
			this.error = errorMessage(e, fallback)
		},

		/**
		 * Set the folder of a client; an empty id clears it.
		 *
		 * @param {string} clientId The client organisation id.
		 * @param {string} folderId The team folder id.
		 * @return {Promise<boolean>}
		 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
		 */
		store(clientId, folderId) {
			return this.run(() => depositFoldersApi.set(clientId, folderId))
		},

		/**
		 * Save the typed client and folder, and empty the form on success.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
		 */
		async save() {
			const ok = await this.store(this.clientId.trim(), this.folderId.trim())
			if (ok) {
				this.clientId = ''
				this.folderId = ''
			}
		},
	},
}
</script>

<style scoped lang="scss">
.kq-deposit {
	max-width: 1000px;

	&__row {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
		gap: 12px;
		margin: 8px 0 12px;
	}

	&__label {
		display: flex;
		flex-direction: column;
		gap: 6px;

		input {
			width: 100%;
		}
	}

	&__error {
		color: var(--color-error-text);
	}

	&__table {
		width: 100%;
		border-collapse: collapse;
		margin-bottom: 12px;

		th,
		td {
			text-align: start;
			padding: 6px 8px;
			border-bottom: 1px solid var(--color-border);
			vertical-align: top;
			overflow-wrap: anywhere;
		}
	}

	&__actions {
		display: flex;
		gap: 4px;
	}
}
</style>
