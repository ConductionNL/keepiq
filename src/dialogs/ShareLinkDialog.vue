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
				</fieldset>

				<!-- Only when an app keeps the clients (pipelinq) and their
				     environments (stackiq); without them there is no environment. -->
				<fieldset
					v-if="organisations.length > 0"
					class="share-link-dialog__section">
					<label class="share-link-dialog__label">
						{{ t('keepiq', 'Client organisation') }}
						<select
							v-model="clientId"
							data-test="client"
							@change="loadEnvironments">
							<option value="">
								{{ t('keepiq', 'Choose a client') }}
							</option>
							<option
								v-for="org in organisations"
								:key="org.id"
								:value="org.id">
								{{ org.name }}
							</option>
						</select>
					</label>
					<label
						v-if="environments.length > 0"
						class="share-link-dialog__label">
						{{ t('keepiq', 'Environment') }}
						<select v-model="environment" data-test="environment">
							<option value="">
								{{ t('keepiq', 'Choose an environment') }}
							</option>
							<option
								v-for="env in environments"
								:key="env.ref"
								:value="env.label">
								{{ env.label }}
							</option>
						</select>
					</label>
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

				<section
					class="share-link-dialog__preview"
					data-test="mail-preview"
					:aria-label="t('keepiq', 'The mail the recipient gets')">
					<h3>{{ t('keepiq', 'The mail the recipient gets') }}</h3>
					<p class="share-link-dialog__preview-subject">
						{{ preview.subject }}
					</p>
					<p>{{ preview.greeting }}</p>
					<p>{{ preview.intro }}</p>
					<dl>
						<template v-for="row in preview.rows" :key="row[0]">
							<dt>{{ row[0] }}</dt>
							<dd>{{ row[1] }}</dd>
						</template>
					</dl>
					<p class="share-link-dialog__preview-button">
						{{ t('keepiq', 'Open the link') }}
					</p>
					<p>{{ preview.passphrase }}</p>
				</section>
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
import { getCurrentUser } from '@nextcloud/auth'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcLoadingIcon,
	NcNoteCard,
	NcTextArea,
	NcTextField,
} from '@nextcloud/vue'
import { generateSharePassphrase } from '../generator/sharePassphrase.js'
import { handoverApi } from '../handover/api.js'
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
 * Hours per expiry choice, as LinkShareSenderSettings::EXPIRY_HOURS.
 */
const EXPIRY_HOURS = { '24h': 24, '7d': 168, '30d': 720 }

/**
 * Fill the `%s` placeholders of a mail string, in order. The preview uses the
 * mail's own strings (lib/Service/LinkShareMail.php) so it reads as the mail.
 *
 * @param {string} text The translated mail string.
 * @param {...string} values The values, in order.
 * @return {string}
 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-a-staff-member-shares-an-item-with-a-client-through-one-dialog-req-kss-001
 */
function fill(text, ...values) {
	let index = 0
	return text.replace(/%s/g, () => String(values[index++] ?? ''))
}

/**
 * The mail the recipient gets, as LinkShareMail writes it, without any field
 * value and without the passphrase.
 *
 * @param {object} input What the preview shows.
 * @param {string} input.staff The sender's display name.
 * @param {string} [input.recipientName] The recipient's name.
 * @param {string} [input.secretName] The item's label.
 * @param {string} [input.environment] The environment.
 * @param {string} [input.expiry] '24h', '7d' or '30d'.
 * @param {Date} [input.now] The clock (tests only).
 * @return {{subject: string, greeting: string, intro: string, rows: Array<Array<string>>, passphrase: string}}
 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-a-staff-member-shares-an-item-with-a-client-through-one-dialog-req-kss-001
 */
export function mailPreview({
	staff,
	recipientName = '',
	secretName = '',
	environment = '',
	expiry = '7d',
	now = new Date(),
}) {
	const recipient = String(recipientName ?? '').trim()
	const rows = []
	if (String(secretName ?? '').trim() !== '') {
		rows.push([t('keepiq', 'Label'), String(secretName).trim()])
	}
	if (String(environment ?? '').trim() !== '') {
		rows.push([t('keepiq', 'Environment'), String(environment).trim()])
	}
	const hours = EXPIRY_HOURS[expiry]
	if (hours !== undefined) {
		const until = new Date(now.getTime() + hours * 3600 * 1000)
		rows.push([t('keepiq', 'Valid until'), until.toLocaleString()])
	}

	return {
		subject: fill(t('keepiq', '%s shared access with you'), staff),
		greeting:
			recipient === ''
				? t('keepiq', 'Hello,')
				: fill(t('keepiq', 'Hello %s,'), recipient),
		intro: fill(
			t(
				'keepiq',
				'%s shared access with you through Keepiq. The link works once.',
			),
			staff,
		),
		rows,
		passphrase: fill(
			t(
				'keepiq',
				'You get the passphrase from %s in another way, never in this mail.',
			),
			staff,
		),
	}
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

		/** The item's label, for the preview. */
		secretName: {
			type: String,
			default: '',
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
			organisations: [],
			clientId: '',
			environments: [],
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
		 * The mail as the recipient will get it.
		 *
		 * @return {object}
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-a-staff-member-shares-an-item-with-a-client-through-one-dialog-req-kss-001
		 */
		preview() {
			const user = getCurrentUser()
			return mailPreview({
				staff: user?.displayName || user?.uid || '',
				recipientName: this.recipientName,
				secretName: this.secretName,
				environment: this.environment,
				expiry: this.expiry,
			})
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
		await this.loadOrganisations()
	},

	methods: {
		/**
		 * The client organisations, when an app keeps them and the user may
		 * hand over to them; otherwise none, and the dialog has no environment.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-the-recipient-comes-from-pipelinq-when-it-is-installed-req-kss-006
		 */
		async loadOrganisations() {
			try {
				const context = await handoverApi.context()
				if (context?.enabled && context?.isStaff) {
					this.organisations =
						(await handoverApi.organisations())?.results ?? []
				}
			} catch {
				this.organisations = []
			}
		},

		/**
		 * The environments of the chosen client (stackiq).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-the-recipient-comes-from-pipelinq-when-it-is-installed-req-kss-006
		 */
		async loadEnvironments() {
			this.environments = []
			this.environment = ''
			const clientId = this.clientId
			if (!clientId) {
				return
			}
			try {
				const answer = await handoverApi.environments(clientId)
				if (clientId === this.clientId) {
					this.environments = answer?.results ?? []
				}
			} catch {
				this.environments = []
			}
		},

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

.share-link-dialog__preview {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: 12px 16px;
}

.share-link-dialog__preview-subject {
	font-weight: bold;
}

.share-link-dialog__preview dl {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 4px 12px;
}

.share-link-dialog__preview dt {
	color: var(--color-text-maxcontrast);
}

.share-link-dialog__preview-button {
	display: inline-block;
	padding: 6px 12px;
	border-radius: var(--border-radius-element, var(--border-radius-large));
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
}

.share-link-dialog__label {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.share-link-dialog__hint {
	color: var(--color-text-maxcontrast);
}
</style>
