<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Share-secret dialog. Creates a password-protected PUBLIC link share: the
  secret is decrypted client-side, a one-time password is generated, an
  AES-256 key is derived via Argon2id, and only the encrypted snapshot blob is
  POSTed (the link password never reaches the server). The generated link URL
  and password are revealed exactly once. Lists + revokes existing shares.

  User-to-user sharing is shown as a DISABLED "coming soon" affordance — the
  implement-user-sharing backend is unbuilt, so there is nothing to drive yet.
-->
<template>
	<CnDialog
		:name="t('keepiq', 'Share secret')"
		:open="open"
		size="normal"
		@update:open="onUpdateOpen">
		<div class="share-dialog">
			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>

			<!-- One-time reveal of the freshly created link. -->
			<div v-if="createdUrl" class="share-dialog__reveal">
				<NcNoteCard type="success">
					{{
						t(
							'keepiq',
							'Link created. Copy the link and password now: the password is shown only once.',
						)
					}}
				</NcNoteCard>
				<!-- The one-time credentials as a highlighted panel, so they read
				     as THE thing to take away from this dialog. -->
				<div class="share-dialog__credentials">
					<div class="share-dialog__row">
						<span class="share-dialog__label">{{
							t('keepiq', 'Link')
						}}</span>
						<span class="share-dialog__value">{{ createdUrl }}</span>
						<CopyButton
							:value="createdUrl"
							:label="t('keepiq', 'Copy link')" />
					</div>
					<div class="share-dialog__row">
						<span class="share-dialog__label">{{
							t('keepiq', 'Password')
						}}</span>
						<span
							class="share-dialog__value share-dialog__value--mono"
							>{{ createdPassword }}</span
						>
						<CopyButton
							:value="createdPassword"
							:label="t('keepiq', 'Copy password')" />
					</div>
				</div>
			</div>

			<!-- Create form. -->
			<div v-else class="share-dialog__create">
				<p class="share-dialog__intro">
					{{
						t(
							'keepiq',
							'Create a password-protected link. Anyone with the link and password can view the secret until the usage limit is reached.',
						)
					}}
				</p>
				<NcSelect
					v-model="usageLimit"
					:options="usageOptions"
					:reduce="(opt) => opt.value"
					:inputLabel="t('keepiq', 'Usage limit')"
					:clearable="false" />
				<label class="share-dialog__expiry">
					<span>{{ t('keepiq', 'Expires on (optional)') }}</span>
					<input
						v-model="expiryDate"
						type="date"
						:min="minExpiryDate"
						data-testid="link-share-expiry" />
				</label>
			</div>

			<!-- Existing link shares. -->
			<div class="share-dialog__existing">
				<h4>{{ t('keepiq', 'Active link shares') }}</h4>
				<NcLoadingIcon v-if="loadingShares" :size="24" />
				<p v-else-if="linkShares.length === 0" class="share-dialog__empty">
					{{ t('keepiq', 'No active link shares.') }}
				</p>
				<div
					v-for="share in linkShares"
					:key="share.id"
					class="share-dialog__share-row">
					<span class="share-dialog__value">
						{{
							t('keepiq', 'Used {used} of {limit}', {
								used: share.usageCount || 0,
								limit: share.usageLimit,
							})
						}}
						<template v-if="share.expiresAt">
							{{
								t('keepiq', 'Expires {date}', {
									date: formatDate(share.expiresAt),
								})
							}}
						</template>
					</span>
					<NcButton
						variant="tertiary"
						:aria-label="t('keepiq', 'Revoke')"
						@click="revoke(share.id)">
						<template #icon>
							<Delete :size="20" />
						</template>
					</NcButton>
				</div>
			</div>

			<!-- Deferred: user-to-user share. -->
			<div class="share-dialog__user">
				<NcButton variant="secondary" :disabled="true">
					<template #icon>
						<AccountPlus :size="20" />
					</template>
					{{ t('keepiq', 'Share with a Nextcloud user (coming soon)') }}
				</NcButton>
			</div>

			<!-- Another organisation (sharing-federated-recipients 2.3): only
			     while this instance has an outbound partner. -->
			<FederatedShareForm v-if="federationAvailable" :secretId="secretId" />
		</div>

		<template #actions>
			<NcButton variant="tertiary" @click="onUpdateOpen(false)">
				{{ createdUrl ? t('keepiq', 'Done') : t('keepiq', 'Cancel') }}
			</NcButton>
			<NcButton
				v-if="!createdUrl"
				variant="primary"
				:disabled="creating"
				@click="createLink">
				<template #icon>
					<NcLoadingIcon v-if="creating" :size="20" />
					<ShareVariant v-else :size="20" />
				</template>
				{{ t('keepiq', 'Create link') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { NcButton, NcLoadingIcon, NcNoteCard, NcSelect } from '@nextcloud/vue'
import AccountPlus from 'vue-material-design-icons/AccountPlus.vue'
import Delete from 'vue-material-design-icons/Delete.vue'
import ShareVariant from 'vue-material-design-icons/ShareVariant.vue'
import CopyButton from '../components/CopyButton.vue'
import FederatedShareForm from '../components/share/FederatedShareForm.vue'
import { useFederatedShareStore } from '../store/modules/federatedShare.js'
import { useLinkShareStore } from '../store/modules/linkShare.js'
import { useSecretStore } from '../store/modules/secret.js'

/**
 * Create + manage password-protected public link shares for a secret. Emits
 * `close` on dismiss. The link password is generated and AES-encrypted in the
 * browser and is never transmitted to the server.
 */
/**
 * The server timestamp for an expiry date: the end of that day, local time,
 * so the link works for the whole of the day the owner picked.
 *
 * @param {string} date YYYY-MM-DD, or '' for no expiry.
 * @return {string|null} ISO-8601, or null.
 * @spec openspec/specs/link-sharing/spec.md#requirement-create-link-share
 */
export function expiryTimestamp(date) {
	if (typeof date !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(date)) {
		return null
	}
	const end = new Date(`${date}T23:59:59`)
	return Number.isNaN(end.getTime()) ? null : end.toISOString()
}

/**
 * The part of a decrypted secret a link share carries: never a login's
 * one-time-code seed or passkeys, which anyone with the link could open.
 *
 * @param {object} secret The decrypted secret.
 * @return {{name: string, url: (string|null), login: (string|null), key: string, additionalFields: (object|null)}}
 * @spec openspec/specs/link-sharing/spec.md#requirement-create-link-share
 */
function linkSnapshot(secret) {
	return {
		name: secret.name,
		url: secret.url || null,
		login: secret.login || null,
		key: secret.key || '',
		additionalFields: secret.additionalFields || null,
	}
}

export default {
	name: 'SecretShareDialog',

	components: {
		NcButton,
		CnDialog,
		NcLoadingIcon,
		NcNoteCard,
		NcSelect,
		ShareVariant,
		AccountPlus,
		Delete,
		CopyButton,
		FederatedShareForm,
	},

	props: {
		/** The ID of the secret to share. */
		secretId: {
			type: String,
			required: true,
		},
	},

	data() {
		return {
			open: true,
			usageLimit: 1,
			// YYYY-MM-DD from the date input, or '' for a link that never expires.
			expiryDate: '',
			creating: false,
			loadingShares: true,
			error: '',
			createdUrl: null,
			createdPassword: null,
			// Whether an outbound partner exists; no partner, no federation.
			federationAvailable: false,
		}
	},

	computed: {
		/**
		 * @spec exclude Store-ref passthrough: returns the link-share list from the store with no domain logic.
		 */
		linkShares() {
			return useLinkShareStore().linkShares
		},

		/**
		 * The earliest date the picker offers: tomorrow, so a link cannot be
		 * born expired.
		 *
		 * @return {string} YYYY-MM-DD in local time.
		 * @spec openspec/specs/link-sharing/spec.md#requirement-create-link-share
		 */
		minExpiryDate() {
			const tomorrow = new Date()
			tomorrow.setDate(tomorrow.getDate() + 1)
			const pad = (n) => String(n).padStart(2, '0')
			return `${tomorrow.getFullYear()}-${pad(tomorrow.getMonth() + 1)}-${pad(tomorrow.getDate())}`
		},

		/**
		 * @spec openspec/specs/link-sharing/spec.md#scenario-create-link-share
		 */
		usageOptions() {
			return Array.from({ length: 10 }, (_, i) => ({
				value: i + 1,
				label: String(i + 1),
			}))
		},
	},

	/**
	 * Load the link shares, and ask whether another organisation may be
	 * offered (no outbound partner, no federated recipient).
	 *
	 * @spec openspec/specs/link-sharing/spec.md#requirement-multiple-concurrent-link-shares
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-no-partner-no-federation
	 */
	async mounted() {
		await Promise.all([
			this.loadShares(),
			useFederatedShareStore()
				.checkAvailable()
				.then((available) => {
					this.federationAvailable = available
				}),
		])
	},

	beforeUnmount() {
		useLinkShareStore().clearCreatedPassword()
	},

	methods: {
		t,

		/**
		 * Load the existing link shares for this secret.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-multiple-concurrent-link-shares
		 */
		async loadShares() {
			this.loadingShares = true
			try {
				await useLinkShareStore().fetchLinkShares(this.secretId)
			} catch (e) {
				this.error =
					e?.response?.data?.message
					|| e?.message
					|| t('keepiq', 'Failed to load link shares')
			} finally {
				this.loadingShares = false
			}
		},

		/**
		 * Forward the open-state change; clear the transient password and emit
		 * `close` when dismissed.
		 *
		 * @param {boolean} value The new open state.
		 * @return {void}
		 *
		 * @spec openspec/specs/link-sharing/spec.md#requirement-create-link-share
		 */
		onUpdateOpen(value) {
			this.open = value
			if (!value) {
				useLinkShareStore().clearCreatedPassword()
				this.$emit('close')
			}
		},

		/**
		 * Decrypt the secret, build a snapshot, and create the link share. The
		 * store generates the password, derives the Argon2id AES key, encrypts
		 * the snapshot, and POSTs only the blob.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/secrets-write-ui/spec.md#requirement-share-a-secret-via-a-public-link
		 * @spec openspec/specs/link-sharing/spec.md#requirement-create-link-share
		 * @spec openspec/changes/archive/2026-11-17-capability-requirements-from-the-matrix/tasks.md#task-2.2
		 */
		async createLink() {
			this.error = ''
			// The date input's `min` is only a hint: a typed or pasted date can
			// still lie before it, so the dialog refuses it before anything is
			// decrypted or sent (the server refuses it too).
			if (this.expiryDate !== '' && this.expiryDate < this.minExpiryDate) {
				this.error = t('keepiq', 'The end date must lie in the future.')
				return
			}
			this.creating = true
			try {
				const secret = await useSecretStore().fetchSecret(this.secretId)
				const linkStore = useLinkShareStore()
				await linkStore.createLinkShare({
					secretId: this.secretId,
					snapshot: linkSnapshot(secret),
					usageLimit: this.usageLimit,
					expiresAt: expiryTimestamp(this.expiryDate),
				})
				this.createdUrl = linkStore.createdLinkUrl
				this.createdPassword = linkStore.createdPassword
				this.$emit('saved')
			} catch (e) {
				this.error =
					e?.response?.data?.message
					|| e?.message
					|| t('keepiq', 'Failed to create link share')
			} finally {
				this.creating = false
			}
		},

		/**
		 * A link share's expiry as a local date.
		 *
		 * @param {string} iso The ISO-8601 timestamp.
		 * @return {string}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-create-link-share
		 */
		formatDate(iso) {
			const date = new Date(iso)
			return Number.isNaN(date.getTime())
				? String(iso)
				: date.toLocaleDateString()
		},

		/**
		 * Revoke (delete) a link share.
		 *
		 * @param {string} id The link share ID.
		 * @return {Promise<void>}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-manual-revocation
		 */
		async revoke(id) {
			this.error = ''
			try {
				await useLinkShareStore().deleteLinkShare(id)
			} catch (e) {
				this.error =
					e?.response?.data?.message
					|| e?.message
					|| t('keepiq', 'Failed to revoke link share')
			}
		},
	},
}
</script>

<style scoped>
.share-dialog {
	display: flex;
	flex-direction: column;
	gap: 24px;
	padding: 8px 12px 16px;
}

.share-dialog__reveal {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

/* The one-time link + password as a highlighted panel: these two values
   are the whole point of the dialog once created, and they cannot be
   retrieved again. */
.share-dialog__credentials {
	padding: 8px 16px;
	background: var(--color-background-hover, #f5f5f5);
	border-radius: var(--border-radius-large, 12px);
}

.share-dialog__row,
.share-dialog__share-row {
	display: flex;
	align-items: center;
	gap: 12px;
	padding: 10px 0;
}

.share-dialog__row + .share-dialog__row,
.share-dialog__share-row + .share-dialog__share-row {
	border-top: 1px solid var(--color-border);
}

.share-dialog__label {
	width: 100px;
	flex: 0 0 auto;
	color: var(--color-text-maxcontrast);
}

.share-dialog__value {
	flex: 1 1 auto;
	min-width: 0;
	overflow-wrap: anywhere;
}

.share-dialog__value--mono {
	font-family: var(--font-face-mono, monospace);
	font-size: 14px;
}

.share-dialog__intro {
	margin: 0 0 12px 0;
	color: var(--color-text-maxcontrast);
}

.share-dialog__expiry {
	display: flex;
	flex-direction: column;
	gap: 4px;
	margin-top: 12px;
}

.share-dialog__existing h4 {
	margin: 0 0 4px 0;
	font-size: 15px;
	font-weight: 600;
}

.share-dialog__share-row {
	padding: 6px 0;
}

.share-dialog__empty {
	margin: 4px 0;
	color: var(--color-text-maxcontrast);
}

/* Deferred affordance, visually separated from the working controls. */
.share-dialog__user {
	padding-top: 16px;
	border-top: 1px solid var(--color-border);
}
</style>
