<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Share via link with a client (keepiq-share-sender, board CnKqShareCreate).
  The recipient gets a mail with the link; the passphrase is ALWAYS required
  and never goes in the mail: the sender reads it out by phone, or the
  recipient already knows it. The snapshot is encrypted in the browser with
  that passphrase (Argon2id + AES-GCM, see the linkShare store); the
  passphrase itself never reaches the server.
-->
<template>
	<CnDialog
		:name="t('keepiq', 'Share via link with a client')"
		:open="open"
		size="normal"
		@update:open="onUpdateOpen">
		<div class="share-link-dialog">
			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>

			<NcNoteCard v-if="sent" type="success">
				{{ t('keepiq', 'The link is on its way.') }}
			</NcNoteCard>

			<template v-else>
				<fieldset class="share-link-dialog__section">
					<legend>{{ t('keepiq', 'Recipient') }}</legend>
					<NcTextField
						v-model="recipientName"
						:label="t('keepiq', 'Name')" />
					<NcTextField
						v-model="recipientEmail"
						type="email"
						:label="t('keepiq', 'Email')" />
					<NcTextField
						v-model="environment"
						:label="t('keepiq', 'Environment')" />
				</fieldset>

				<fieldset class="share-link-dialog__section">
					<legend>{{ t('keepiq', 'Expires if not viewed after') }}</legend>
					<NcCheckboxRadioSwitch
						v-for="choice in expiryChoices"
						:key="choice"
						v-model="expiry"
						:value="choice"
						name="share-link-expiry"
						type="radio">
						{{ expiryLabel(choice) }}
					</NcCheckboxRadioSwitch>
				</fieldset>

				<fieldset class="share-link-dialog__section">
					<legend>{{ t('keepiq', 'Passphrase') }}</legend>
					<NcCheckboxRadioSwitch
						v-model="passphraseDelivery"
						value="phone"
						name="share-link-delivery"
						type="radio">
						{{ phoneLabel }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						v-model="passphraseDelivery"
						value="known"
						name="share-link-delivery"
						type="radio">
						{{ knownLabel }}
					</NcCheckboxRadioSwitch>
					<p class="share-link-dialog__passphrase" data-test="passphrase">
						{{ passphrase }}
					</p>
					<p class="share-link-dialog__hint">
						{{
							t(
								'keepiq',
								'The passphrase is never in the mail, and Keepiq does not keep it.',
							)
						}}
					</p>
					<NcButton variant="tertiary" @click="newPassphrase">
						{{ t('keepiq', 'Another passphrase') }}
					</NcButton>
				</fieldset>

				<fieldset class="share-link-dialog__section">
					<legend>{{ t('keepiq', 'Note') }}</legend>
					<NcTextArea v-model="note" :label="t('keepiq', 'Note')" />
					<p class="share-link-dialog__hint">
						{{
							t(
								'keepiq',
								'Never put a secret, part of one or the passphrase in the note.',
							)
						}}
					</p>
				</fieldset>
			</template>
		</div>

		<template #actions>
			<NcButton @click="close">
				{{ t('keepiq', 'Cancel') }}
			</NcButton>
			<NcButton
				v-if="!sent"
				variant="primary"
				:disabled="!canSend"
				@click="send">
				<template #icon>
					<NcLoadingIcon v-if="sending" :size="20" />
				</template>
				{{ t('keepiq', 'Send the link') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcLoadingIcon,
	NcNoteCard,
	NcTextArea,
	NcTextField,
} from '@nextcloud/vue'
import { generateSharePassphrase } from '../generator/sharePassphrase.js'
import { useLinkShareStore } from '../store/modules/linkShare.js'
import { useSecretStore } from '../store/modules/secret.js'

/**
 * The words for an expiry choice.
 *
 * @param {string} choice '24h', '7d' or '30d'.
 * @return {string}
 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
 */
export function expiryLabel(choice) {
	switch (choice) {
		case '24h':
			return t('keepiq', '24 hours')
		case '7d':
			return t('keepiq', '7 days')
		case '30d':
			return t('keepiq', '30 days')
		default:
			return String(choice)
	}
}

/**
 * Whether the dialog may send: a recipient address, a passphrase and how it
 * is passed on. The passphrase is always required (Ruben, 14 Dec 2026).
 *
 * @param {object} choices The dialog's choices.
 * @return {boolean}
 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-the-passphrase-is-generated-always-required-and-passed-on-outside-the-mail-req-kss-002
 */
export function mayShareLink(choices) {
	const email =
		typeof choices?.recipientEmail === 'string'
			? choices.recipientEmail.trim()
			: ''
	const passphrase =
		typeof choices?.passphrase === 'string' ? choices.passphrase.trim() : ''
	return (
		/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)
		&& passphrase !== ''
		&& ['phone', 'known'].includes(choices?.passphraseDelivery)
	)
}

/**
 * The part of a decrypted secret a link share carries: never a login's
 * one-time-code seed or passkeys.
 *
 * @param {object} secret The decrypted secret.
 * @return {object}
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
	name: 'ShareLinkDialog',

	components: {
		CnDialog,
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcNoteCard,
		NcTextArea,
		NcTextField,
	},

	props: {
		/** The ID of the secret to share. */
		secretId: {
			type: String,
			required: true,
		},

		/** Called once the link is sent (the Delen panel reloads). */
		onSaved: {
			type: Function,
			default: null,
		},
	},

	emits: ['close', 'saved'],

	data() {
		return {
			open: true,
			recipientName: '',
			recipientEmail: '',
			environment: '',
			expiry: '7d',
			expiryChoices: ['24h', '7d', '30d'],
			words: [],
			passphrase: '',
			passphraseDelivery: 'phone',
			note: '',
			sending: false,
			sent: false,
			error: '',
		}
	},

	computed: {
		/**
		 * The phone choice, naming the recipient when a name is filled in.
		 *
		 * @return {string}
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-the-passphrase-is-generated-always-required-and-passed-on-outside-the-mail-req-kss-002
		 */
		phoneLabel() {
			const name = this.recipientName.trim()
			return name === ''
				? t('keepiq', 'I call the recipient and read it out')
				: t('keepiq', 'I call {name} and read it out', { name })
		},

		/**
		 * The already-known choice, naming the recipient when a name is filled in.
		 *
		 * @return {string}
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-the-passphrase-is-generated-always-required-and-passed-on-outside-the-mail-req-kss-002
		 */
		knownLabel() {
			const name = this.recipientName.trim()
			return name === ''
				? t('keepiq', 'The recipient already knows it')
				: t('keepiq', '{name} already knows it', { name })
		},

		/**
		 * @return {object} The choices handed to the store.
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
		 */
		choices() {
			return {
				passphrase: this.passphrase,
				expiry: this.expiry,
				passphraseDelivery: this.passphraseDelivery,
				recipientName: this.recipientName,
				recipientEmail: this.recipientEmail,
				environment: this.environment,
				note: this.note,
			}
		},

		/**
		 * @return {boolean}
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
		 */
		canSend() {
			return !this.sending && mayShareLink(this.choices)
		},
	},

	async mounted() {
		try {
			const defaults = await useLinkShareStore().fetchLinkShareDefaults()
			this.expiryChoices = defaults.expiryChoices
			this.expiry = defaults.defaultExpiry
			this.words = defaults.passphraseWords
			this.newPassphrase()
		} catch {
			this.error = t('keepiq', 'Failed to create link share')
		}
	},

	methods: {
		expiryLabel,

		/**
		 * Draw a new passphrase from the configured words.
		 *
		 * @return {void}
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-the-passphrase-is-generated-always-required-and-passed-on-outside-the-mail-req-kss-002
		 */
		newPassphrase() {
			try {
				this.passphrase = generateSharePassphrase(this.words)
			} catch {
				this.passphrase = ''
				this.error = t('keepiq', 'Failed to create link share')
			}
		},

		/**
		 * Encrypt the secret with the passphrase and send the link.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
		 */
		async send() {
			if (!this.canSend) {
				return
			}
			this.error = ''
			this.sending = true
			try {
				const secret = await useSecretStore().fetchSecret(this.secretId)
				await useLinkShareStore().createLinkShare(
					this.secretId,
					linkSnapshot(secret),
					1,
					null,
					this.choices,
				)
				useLinkShareStore().clearCreatedPassword()
				this.sent = true
				this.$emit('saved')
				if (this.onSaved) {
					this.onSaved()
				}
			} catch (e) {
				this.error =
					e?.response?.data?.message
					|| e?.message
					|| t('keepiq', 'Failed to create link share')
			} finally {
				this.sending = false
			}
		},

		/**
		 * @param {boolean} value The dialog's open state.
		 * @return {void}
		 * @spec exclude Dialog plumbing: closes on dismiss.
		 */
		onUpdateOpen(value) {
			if (!value) {
				this.close()
			}
		},

		/**
		 * @return {void}
		 * @spec exclude Dialog plumbing: emits close.
		 */
		close() {
			this.open = false
			this.$emit('close')
		},
	},
}
</script>

<style scoped>
.share-link-dialog__section {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin-bottom: 16px;
	border: 0;
	padding: 0;
}

.share-link-dialog__section legend {
	font-weight: bold;
	margin-bottom: 4px;
}

.share-link-dialog__passphrase {
	font-family: var(--font-face-monospace, monospace);
	font-size: 1.2em;
	padding: 8px 12px;
	border-radius: var(--border-radius-large);
	background: var(--color-background-dark);
}

.share-link-dialog__hint {
	color: var(--color-text-maxcontrast);
}
</style>
