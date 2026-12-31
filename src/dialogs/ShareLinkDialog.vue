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
				<p>{{ t('keepiq', 'The link is on its way.') }}</p>
				<!-- Board CnKqShareSent: the passphrase is still only in this
				     browser, so the call happens now, from here. -->
				<template v-if="callNow">
					<p data-test="call-now">
						{{ callNowLead }}
						<strong class="share-link-dialog__passphrase">{{
							passphrase
						}}</strong
						>.
						{{
							t(
								'keepiq',
								'Without that passphrase the link does not open.',
							)
						}}
					</p>
					<div class="share-link-dialog__call">
						<NcButton
							v-if="recipientPhone"
							data-test="call-phone"
							:href="telLink(recipientPhone)">
							{{ fill(t('keepiq', 'Call %s'), recipientPhone) }}
						</NcButton>
						<NcButton
							variant="secondary"
							data-test="read-out"
							:disabled="readOut || !sentShareId"
							@click="markReadOut">
							{{ t('keepiq', 'Passphrase read out by phone') }}
						</NcButton>
					</div>
				</template>
			</NcNoteCard>

			<!-- Board CnKqShareSent 'Wat de link toont'. The field names come from
			     the plaintext this browser just encrypted; the server never holds
			     them in clear, so the panel exists only here, right after sending. -->
			<section
				v-if="sent && linkShows.fields !== ''"
				class="share-link-dialog__shows"
				data-test="link-shows"
				:aria-label="t('keepiq', 'What the link shows')">
				<h3>{{ t('keepiq', 'What the link shows') }}</h3>
				<dl>
					<dt>{{ t('keepiq', 'Fields') }}</dt>
					<dd>{{ linkShows.fields }}</dd>
					<template v-if="linkShows.note !== ''">
						<dt>{{ t('keepiq', 'Note') }}</dt>
						<dd>{{ linkShows.note }}</dd>
					</template>
				</dl>
			</section>

			<!-- Board CnKqShareSent 'Volgende keer via het portaal?': only where
			     a client app keeps the clients, so a portal handover exists. -->
			<section
				v-if="sent && portalAvailable"
				class="share-link-dialog__shows"
				data-test="portal-invite"
				:aria-label="t('keepiq', 'Next time through the portal?')">
				<h3>{{ t('keepiq', 'Next time through the portal?') }}</h3>
				<p>{{ portalInviteText }}</p>
				<NcButton
					variant="tertiary"
					data-test="portal-invite-link"
					:href="portalInviteUrl">
					{{ portalInviteLabel }}
				</NcButton>
			</section>

			<template v-if="!sent">
				<fieldset class="share-link-dialog__section">
					<legend>{{ t('keepiq', 'Recipient') }}</legend>
					<NcTextField
						v-model="contactSearch"
						type="search"
						data-test="contact-search"
						:label="t('keepiq', 'Find a contact person')"
						@update:modelValue="searchContacts" />
					<ul
						v-if="contacts.length > 0"
						class="share-link-dialog__contacts"
						data-test="contacts">
						<li v-for="contact in contacts" :key="contact.email">
							<NcButton
								variant="tertiary"
								wide
								@click="pickContact(contact)">
								{{ contact.name }} · {{ contact.email }}
							</NcButton>
						</li>
					</ul>
					<NcTextField
						v-model="recipientName"
						:label="t('keepiq', 'Name')" />
					<NcTextField
						v-model="recipientEmail"
						type="email"
						:label="t('keepiq', 'Email')" />
				</fieldset>

				<fieldset
					v-if="fields.length > 0"
					class="share-link-dialog__section"
					data-test="fields">
					<legend>{{ t('keepiq', 'What goes along') }}</legend>
					<p class="share-link-dialog__hint">
						{{ t('keepiq', 'You do not see the values here.') }}
					</p>
					<NcCheckboxRadioSwitch
						v-for="field in fields"
						:key="field.id"
						v-model="chosenFields"
						:value="field.id"
						name="share-link-fields"
						type="checkbox">
						{{ field.label }}
					</NcCheckboxRadioSwitch>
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

				<section
					class="share-link-dialog__preview"
					data-test="page-preview"
					:aria-label="t('keepiq', 'Access for you')">
					<p class="share-link-dialog__preview-eyebrow">
						{{ t('keepiq', 'Access for you') }}
					</p>
					<p v-if="page.label" class="share-link-dialog__preview-subject">
						{{ page.label }}
					</p>
					<p v-if="page.sender">{{ page.sender }}</p>
					<p v-if="page.forLine">{{ page.forLine }}</p>
					<blockquote v-if="page.note">{{ page.note }}</blockquote>
					<p v-if="page.expires">{{ page.expires }}</p>
					<p class="share-link-dialog__hint">
						{{ t('keepiq', 'Access password') }}
					</p>
					<p class="share-link-dialog__preview-button">
						{{ t('keepiq', 'Reveal secret') }}
					</p>
				</section>
			</template>
		</div>

		<template #actions>
			<NcButton @click="close">
				{{ t('keepiq', 'Cancel') }}
			</NcButton>
			<NcButton
				v-if="!sent && portalAvailable"
				variant="secondary"
				data-test="prefer-portal"
				:href="portalHandoverUrl">
				{{ t('keepiq', 'Prefer the portal') }}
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
import { generateUrl } from '@nextcloud/router'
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
 * @spec openspec/specs/link-sharing/spec.md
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
 * @spec openspec/specs/link-sharing/spec.md#requirement-the-passphrase-is-generated-always-required-and-passed-on-outside-the-mail-req-kss-002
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
 * @spec openspec/specs/link-sharing/spec.md#requirement-a-staff-member-shares-an-item-with-a-client-through-one-dialog-req-kss-001
 */
function fill(text, ...values) {
	let index = 0
	return text.replace(/%s/g, () => String(values[index++] ?? ''))
}

/**
 * A value as trimmed text, empty when it is missing.
 *
 * @param {*} value The value to read.
 * @return {string} The trimmed text.
 */
function trimmed(value) {
	return String(value ?? '').trim()
}

/**
 * The label, environment and expiry rows of the mail preview, each only when
 * it has a value.
 *
 * @param {object} input What the rows show.
 * @param {string} [input.secretName] The item's label.
 * @param {string} [input.environment] The environment.
 * @param {string} input.expiry '24h', '7d' or '30d'.
 * @param {Date} input.now The clock.
 * @return {Array<Array<string>>} The label and value pairs.
 */
function mailRows({ secretName, environment, expiry, now }) {
	const until = expiryDate(expiry, now)
	const rows = [
		[t('keepiq', 'Label'), trimmed(secretName)],
		[t('keepiq', 'Environment'), trimmed(environment)],
		[t('keepiq', 'Valid until'), until === null ? '' : until.toLocaleString()],
	]
	return rows.filter(([, value]) => value !== '')
}

/**
 * When a link with this expiry stops working.
 *
 * @param {string} expiry '24h', '7d' or '30d'.
 * @param {Date} now The clock.
 * @return {Date|null} The moment, or null for an unknown expiry.
 */
function expiryDate(expiry, now) {
	const hours = EXPIRY_HOURS[expiry]
	if (hours === undefined) {
		return null
	}
	return new Date(now.getTime() + hours * 3600 * 1000)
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
 * @spec openspec/specs/link-sharing/spec.md#requirement-a-staff-member-shares-an-item-with-a-client-through-one-dialog-req-kss-001
 */
export function mailPreview({
	staff,
	recipientName = '',
	secretName = '',
	environment = '',
	expiry = '7d',
	now = new Date(),
}) {
	const recipient = trimmed(recipientName)
	const rows = mailRows({ secretName, environment, expiry, now })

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
 * The "for whom" line of the link page: the recipient, the environment, both
 * or neither.
 *
 * @param {string} name The trimmed recipient name.
 * @param {string} env The trimmed environment.
 * @return {string} The line, empty when both are empty.
 */
function previewForLine(name, env) {
	if (name && env) {
		return t('keepiq', 'For {name}, environment {environment}', {
			name,
			environment: env,
		})
	}
	if (name) {
		return t('keepiq', 'For {name}', { name })
	}
	if (env) {
		return t('keepiq', 'Environment {environment}', { environment: env })
	}
	return ''
}

/**
 * The line that says when the link stops working.
 *
 * @param {string} expiry '24h', '7d' or '30d'.
 * @param {Date} now The clock.
 * @return {string} The line, empty for an unknown expiry.
 */
function previewExpiresLine(expiry, now) {
	const until = expiryDate(expiry, now)
	if (until === null) {
		return ''
	}
	return t('keepiq', 'The link works until {date}', {
		date: until.toLocaleString(
			undefined,
			{
				dateStyle: 'long',
				timeStyle: 'short',
			},
		),
	})
}

/**
 * The link page the recipient opens, as LinkShareAccess shows it before the
 * passphrase: the item, the sender, for whom, the note and the end. Never a
 * value or the passphrase.
 *
 * @param {object} input What the preview shows.
 * @param {string} input.staff The sender's display name.
 * @param {string} [input.recipientName] The recipient's name.
 * @param {string} [input.secretName] The item's label.
 * @param {string} [input.environment] The environment.
 * @param {string} [input.note] The personal note.
 * @param {string} [input.expiry] '24h', '7d' or '30d'.
 * @param {Date} [input.now] The clock (tests only).
 * @return {{label: string, sender: string, forLine: string, note: string, expires: string}}
 * @spec openspec/specs/link-sharing/spec.md#requirement-a-staff-member-shares-an-item-with-a-client-through-one-dialog-req-kss-001
 */
export function pagePreview({
	staff,
	recipientName = '',
	secretName = '',
	environment = '',
	note = '',
	expiry = '7d',
	now = new Date(),
}) {
	return {
		label: trimmed(secretName),
		sender: staff ? t('keepiq', 'From {name}', { name: staff }) : '',
		forLine: previewForLine(trimmed(recipientName), trimmed(environment)),
		note: trimmed(note),
		expires: previewExpiresLine(expiry, now),
	}
}

/**
 * The fields of a decrypted secret a link share can carry, by id and label,
 * never their values: the login, the password, the URL and each additional
 * field. Never a one-time-code seed or passkeys.
 *
 * @param {object} secret The decrypted secret.
 * @return {Array<{id: string, label: string}>}
 * @spec openspec/specs/link-sharing/spec.md#requirement-a-staff-member-shares-an-item-with-a-client-through-one-dialog-req-kss-001
 */
export function snapshotFields(secret) {
	const fields = []
	if (secret?.login) {
		fields.push({ id: 'login', label: t('keepiq', 'Login') })
	}
	if (secret?.key) {
		fields.push({ id: 'key', label: t('keepiq', 'Password') })
	}
	if (secret?.url) {
		fields.push({ id: 'url', label: t('keepiq', 'URL') })
	}
	const extra = secret?.additionalFields
	if (extra && typeof extra === 'object' && !Array.isArray(extra)) {
		for (const name of Object.keys(extra)) {
			fields.push({ id: 'field:' + name, label: name })
		}
	}
	return fields
}

/**
 * The part of a decrypted secret a link share carries: the chosen fields
 * only (all when no choice is given), never a one-time-code seed or passkeys.
 *
 * @param {object} secret The decrypted secret.
 * @param {string[]|null} [chosen] The field ids that go along.
 * @return {{name: string, url: (string|null), login: (string|null), key: string, additionalFields: (object|null)}}
 * @spec openspec/specs/link-sharing/spec.md#requirement-create-link-share
 * @spec openspec/specs/link-sharing/spec.md#requirement-a-staff-member-shares-an-item-with-a-client-through-one-dialog-req-kss-001
 */
export function linkSnapshot(secret, chosen = null) {
	const goes = (id) => chosen === null || chosen.includes(id)
	return {
		name: secret.name,
		url: goes('url') ? secret.url || null : null,
		login: goes('login') ? secret.login || null : null,
		key: goes('key') ? secret.key || '' : '',
		additionalFields: chosenAdditionalFields(secret.additionalFields, goes),
	}
}

/**
 * The additional fields a link share carries: an object is narrowed to the
 * chosen fields (null when none is left); any other value passes through.
 *
 * @param {*} extra The secret's additional fields.
 * @param {(id: string) => boolean} goes Whether a field id is chosen.
 * @return {*} The fields to share, or null.
 */
function chosenAdditionalFields(extra, goes) {
	if (!isPlainObject(extra)) {
		return extra || null
	}
	const kept = Object.fromEntries(
		Object.entries(extra).filter(([name]) => goes('field:' + name)),
	)
	return Object.keys(kept).length === 0 ? null : kept
}

/**
 * Whether a value is a plain object rather than null, a scalar or an array.
 *
 * @param {*} value The value.
 * @return {boolean} True for a plain object.
 */
function isPlainObject(value) {
	return Boolean(value) && typeof value === 'object' && !Array.isArray(value)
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
			recipientPhone: '',
			contactSearch: '',
			contacts: [],
			contactTimer: null,
			sentShareId: '',
			readOut: false,
			environment: '',
			organisations: [],
			fields: [],
			chosenFields: [],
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
		 * Whether the sent dialog asks the sender to call now: the passphrase
		 * goes by phone (board CnKqShareSent).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-passphrase-is-generated-always-required-and-passed-on-outside-the-mail-req-kss-002
		 */
		callNow() {
			return (
				this.sent
				&& this.passphraseDelivery === 'phone'
				&& this.passphrase !== ''
			)
		},

		/**
		 * What the sent link shows: the names of the chosen fields, from the
		 * plaintext in this browser, and the note.
		 *
		 * @return {{fields: string, note: string}}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-a-staff-member-shares-an-item-with-a-client-through-one-dialog-req-kss-001
		 */
		linkShows() {
			const labels = this.fields
				.filter((field) => this.chosenFields.includes(field.id))
				.map((field) => field.label)
			return { fields: labels.join(', '), note: this.note.trim() }
		},

		/**
		 * Whether the portal is offered: a client app keeps the clients and the
		 * user may hand over to them (board CnKqShareCreate, CnKqShareSent).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-portal-is-offered-where-a-client-app-keeps-the-clients-req-kss-007
		 */
		portalAvailable() {
			return this.organisations.length > 0
		},

		/**
		 * The portal handover form for this item (and the chosen client), the
		 * board's "Liever via het portaal".
		 *
		 * @return {string}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-portal-is-offered-where-a-client-app-keeps-the-clients-req-kss-007
		 */
		portalHandoverUrl() {
			const query = new URLSearchParams({ secretId: String(this.secretId) })
			if (this.clientId) {
				query.set('clientId', String(this.clientId))
			}
			return generateUrl('/apps/keepiq/handovers/new') + '?' + query.toString()
		},

		/**
		 * The client app where the sender invites the recipient to the portal.
		 *
		 * @return {string}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-portal-is-offered-where-a-client-app-keeps-the-clients-req-kss-007
		 */
		portalInviteUrl() {
			return generateUrl('/apps/pipelinq/')
		},

		/**
		 * "With a portal account Fatima sees ...", or without a name the recipient.
		 *
		 * @return {string}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-portal-is-offered-where-a-client-app-keeps-the-clients-req-kss-007
		 */
		portalInviteText() {
			const first =
				this.recipientName.trim().split(/\s+/)[0] || t('keepiq', 'Recipient')
			return fill(
				t(
					'keepiq',
					'With a portal account, %s sees all access details in one place. No mail, no passphrase.',
				),
				first,
			)
		},

		/**
		 * "Invite Fatima to the portal", or without a name the recipient.
		 *
		 * @return {string}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-portal-is-offered-where-a-client-app-keeps-the-clients-req-kss-007
		 */
		portalInviteLabel() {
			const first =
				this.recipientName.trim().split(/\s+/)[0] || t('keepiq', 'Recipient')
			return fill(t('keepiq', 'Invite %s to the portal'), first)
		},

		/**
		 * "Call Fatima now for the passphrase:", or without a name the recipient.
		 *
		 * @return {string}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-passphrase-is-generated-always-required-and-passed-on-outside-the-mail-req-kss-002
		 */
		callNowLead() {
			const first =
				this.recipientName.trim().split(/\s+/)[0] || t('keepiq', 'Recipient')
			return fill(t('keepiq', 'Call %s now for the passphrase:'), first)
		},

		/**
		 * The phone choice, naming the recipient when a name is filled in.
		 *
		 * @return {string}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-passphrase-is-generated-always-required-and-passed-on-outside-the-mail-req-kss-002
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
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-passphrase-is-generated-always-required-and-passed-on-outside-the-mail-req-kss-002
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
		 * @spec openspec/specs/link-sharing/spec.md#requirement-a-staff-member-shares-an-item-with-a-client-through-one-dialog-req-kss-001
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
		 * The link page as the recipient will see it.
		 *
		 * @return {object}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-a-staff-member-shares-an-item-with-a-client-through-one-dialog-req-kss-001
		 */
		page() {
			const user = getCurrentUser()
			return pagePreview({
				staff: user?.displayName || user?.uid || '',
				recipientName: this.recipientName,
				secretName: this.secretName,
				environment: this.environment,
				note: this.note,
				expiry: this.expiry,
			})
		},

		/**
		 * @return {object} The choices handed to the store.
		 * @spec openspec/specs/link-sharing/spec.md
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
		 * @spec openspec/specs/link-sharing/spec.md
		 */
		canSend() {
			return (
				!this.sending
				&& mayShareLink(this.choices)
				&& (this.fields.length === 0 || this.chosenFields.length > 0)
			)
		},
	},

	/**
	 * Load the served defaults, the client organisations and the item's fields.
	 *
	 * @spec openspec/specs/link-sharing/spec.md#requirement-a-staff-member-shares-an-item-with-a-client-through-one-dialog-req-kss-001
	 */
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
		await this.loadFields()
		await this.loadOrganisations()
	},

	beforeUnmount() {
		clearTimeout(this.contactTimer)
	},

	methods: {
		/**
		 * The names of the fields that can go along, all chosen; the values
		 * are not kept.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-a-staff-member-shares-an-item-with-a-client-through-one-dialog-req-kss-001
		 */
		async loadFields() {
			try {
				const secret = await useSecretStore().fetchSecret(this.secretId)
				this.fields = snapshotFields(secret)
				this.chosenFields = this.fields.map((field) => field.id)
			} catch {
				this.fields = []
				this.chosenFields = []
			}
		},

		/**
		 * The client organisations, when an app keeps them and the user may
		 * hand over to them; otherwise none, and the dialog has no environment.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-recipient-comes-from-pipelinq-when-it-is-installed-req-kss-006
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
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-recipient-comes-from-pipelinq-when-it-is-installed-req-kss-006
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

		/**
		 * Ask for contact persons once the sender stops typing (two or more
		 * characters); nothing found leaves the text fields as they are.
		 *
		 * @param {string} value The search text.
		 * @return {void}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-recipient-comes-from-pipelinq-when-it-is-installed-req-kss-006
		 */
		searchContacts(value) {
			clearTimeout(this.contactTimer)
			const search = String(value ?? '').trim()
			if (search.length < 2) {
				this.contacts = []
				return
			}
			this.contactTimer = setTimeout(async () => {
				try {
					const answer =
						await useLinkShareStore().searchLinkShareContacts(search)
					if (search === String(this.contactSearch ?? '').trim()) {
						this.contacts = answer.contacts
					}
				} catch {
					this.contacts = []
				}
			}, 300)
		},

		/**
		 * Fill the recipient from a picked contact person.
		 *
		 * @param {{name: string, email: string, phone: ?string}} contact The contact.
		 * @return {void}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-recipient-comes-from-pipelinq-when-it-is-installed-req-kss-006
		 */
		pickContact(contact) {
			this.recipientName = contact.name || ''
			this.recipientEmail = contact.email || ''
			this.recipientPhone = contact.phone || ''
			this.contacts = []
			this.contactSearch = ''
		},

		expiryLabel,

		fill,

		/**
		 * A tel: link for a phone number as people write it.
		 *
		 * @param {string} phone The number.
		 * @return {string}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-passphrase-is-generated-always-required-and-passed-on-outside-the-mail-req-kss-002
		 */
		telLink(phone) {
			return `tel:${String(phone).replace(/[^\d+]/g, '')}`
		},

		/**
		 * Record that the passphrase was read out by phone (audit entry).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-sender-can-remind-resend-revoke-and-record-the-read-out-req-kss-004
		 */
		async markReadOut() {
			try {
				await useLinkShareStore().linkShareAction(
					this.sentShareId,
					'passphrase-read-out',
				)
				this.readOut = true
			} catch (e) {
				this.error =
					e?.response?.data?.message
					|| e?.message
					|| t('keepiq', 'Failed to create link share')
			}
		},

		/**
		 * Draw a new passphrase from the configured words.
		 *
		 * @return {void}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-the-passphrase-is-generated-always-required-and-passed-on-outside-the-mail-req-kss-002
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
		 * @spec openspec/specs/link-sharing/spec.md
		 */
		async send() {
			if (!this.canSend) {
				return
			}
			this.error = ''
			this.sending = true
			try {
				const secret = await useSecretStore().fetchSecret(this.secretId)
				const created = await useLinkShareStore().createLinkShare({
					secretId: this.secretId,
					snapshot: linkSnapshot(
						secret,
						this.fields.length > 0 ? this.chosenFields : null,
					),
					usageLimit: 1,
					expiresAt: null,
					choices: this.choices,
				})
				useLinkShareStore().clearCreatedPassword()
				this.sentShareId = String(created?.id ?? '')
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
.share-link-dialog__shows dl {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 4px 16px;
	margin: 0;
}

.share-link-dialog__shows dt {
	color: var(--color-text-maxcontrast);
}

.share-link-dialog__shows dd {
	margin: 0;
}

.share-link-dialog__call {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-top: 8px;
}

.share-link-dialog__passphrase {
	font-family: var(--font-face-monospace, monospace);
}

.share-link-dialog__contacts {
	margin: 0;
	padding: 0;
	list-style: none;
}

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

.share-link-dialog__preview-eyebrow {
	color: var(--color-text-maxcontrast);
	text-transform: uppercase;
	font-size: 0.85em;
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
