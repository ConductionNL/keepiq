<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Public link-share access page mounted at /share/link/:token.

  Two-phase recipient flow:

   Phase 1 — fetch the public-share metadata (ciphertext blob + Argon2id
     salt) by token. Server has NO Nextcloud session. 404 is the generic
     not-found-or-expired response.

   Phase 2 — recipient types the access password; the page derives the
     AES-GCM key via Argon2id and decrypts the snapshot client-side.
     "I have saved it" POSTs the one /confirm, which records the sender's
     'bevestigd' step and resets the attempt counter.

  The server counts the use and the attempt when it serves the blob in
  phase 1; the serve that uses up the link wipes its snapshot and keeps
  the row only until the confirm (REQ-KSR-006). The blob is
  decrypted in the browser; the password NEVER reaches the server. A wrong
  password is retried against the blob already fetched.

  The revealed secret renders as labelled FIELD ROWS with a per-field
  copy button — the way the detail sidebar (and Proton Pass/Passwork)
  present a credential — not as a raw <dl>. Card/identity secrets store
  a JSON composite in `key` (card-identity-items D1/D2); it is parsed
  and rendered as its individual fields, and sensitive values are
  masked until the recipient reveals them.

  @spec openspec/changes/implement-link-sharing/tasks.md#task-8.1
  @spec openspec/changes/implement-link-sharing/tasks.md#task-9.1
-->
<template>
	<div
		class="keepiq-link-share-access"
		:class="{ 'keepiq-link-share-access--wide': step === 1 && about }"
		data-testid="link-share-access">
		<!-- The board's band (CnKqLinkOpen): a full-width page header with the
		     emblem and what this page is on the left, and that it is a
		     secured link on the right. -->
		<div class="keepiq-link-share-access__band" data-testid="link-share-band">
			<span class="keepiq-link-share-access__band-emblem" aria-hidden="true"
				>⬢</span
			>
			<p class="keepiq-link-share-access__band-title">
				{{ t('keepiq', 'Access for you') }}
			</p>
			<p
				class="keepiq-link-share-access__band-sub"
				data-testid="link-share-band-secured">
				{{ t('keepiq', 'Secured link') }}
			</p>
		</div>
		<header class="keepiq-link-share-access__header">
			<h1>{{ t('keepiq', 'Shared secret') }}</h1>
			<!-- The board's three steps (CnKqLinkOpen, CnKqLinkReveal,
			     CnKqLinkDone): read, show, confirm. Not on the gone page. -->
			<ol
				v-if="step > 0"
				class="keepiq-link-share-access__steps"
				data-testid="link-share-steps">
				<li
					v-for="(label, index) in stepLabels"
					:key="index"
					class="keepiq-link-share-access__step"
					:class="{
						'keepiq-link-share-access__step--done': index + 1 < step,
					}"
					:aria-current="index + 1 === step ? 'step' : null"
					:data-testid="`link-share-step-${index + 1}`">
					<span
						class="keepiq-link-share-access__step-hex"
						aria-hidden="true">
						{{ index + 1 < step ? '✓' : index + 1 }}
					</span>
					{{ label }}
				</li>
			</ol>
		</header>

		<p v-if="loading && !share" class="keepiq-link-share-access__loading">
			{{ t('keepiq', 'Loading…') }}
		</p>

		<!-- Terminal not-found/expired state. Deliberately GENERIC, translated
		     copy rather than the raw (English) server message the view stores
		     in `loadError`: the controller answers one generic 404 for
		     not-found / expired / used-up by design, and a recipient gets a
		     recognisable error page (icon + heading + explanation) instead of
		     a bare red sentence. -->
		<div
			v-else-if="loadError"
			class="keepiq-link-share-access__not-found"
			data-testid="link-share-load-error">
			<LinkUnavailableIcon />
			<h2>{{ t('keepiq', 'This link no longer works') }}</h2>
			<p>
				{{
					t(
						'keepiq',
						'This share is not available. It may have expired or been used up.',
					)
				}}
			</p>
			<!-- The board's three reasons (CnKqLinkExpired), all of them, never
			     which one: the server answers one generic 404 on purpose. -->
			<ul
				class="keepiq-link-share-access__reasons"
				data-testid="link-share-gone-reasons">
				<li>
					{{
						t(
							'keepiq',
							'Already shown: you or a colleague has already viewed it. Was that not you? Call the sender now.',
						)
					}}
				</li>
				<li>
					{{
						t(
							'keepiq',
							'Expired: the link was only valid for a limited time.',
						)
					}}
				</li>
				<li>
					{{
						t(
							'keepiq',
							'Withdrawn: the sender has taken the link back, for example because there is a newer one.',
						)
					}}
				</li>
			</ul>
			<p data-testid="link-share-gone-next">
				{{
					t(
						'keepiq',
						'A new link comes by mail again, with a new passphrase by phone.',
					)
				}}
			</p>
		</div>

		<!-- Saved and confirmed (board CnKqLinkDone, task 2.3): the recipient
		     said it is stored, the decrypted value leaves memory and the page
		     only says when it was shown and confirmed. -->
		<section
			v-else-if="done"
			class="keepiq-link-share-access__done"
			data-testid="link-share-done">
			<h2>{{ t('keepiq', 'Saved and confirmed') }}</h2>
			<dl class="keepiq-link-share-access__done-times">
				<div>
					<dt>{{ t('keepiq', 'Shown') }}</dt>
					<dd data-testid="link-share-done-shown">
						{{ formatTime(done.shownAt) }}
					</dd>
				</div>
				<div>
					<dt>{{ t('keepiq', 'Confirmed') }}</dt>
					<dd data-testid="link-share-done-confirmed">
						{{ formatTime(done.confirmedAt) }}
					</dd>
				</div>
			</dl>
			<p>
				{{
					t(
						'keepiq',
						'The secret is no longer in this link. You can close this window.',
					)
				}}
			</p>
		</section>

		<form
			v-else-if="share && !snapshot"
			class="keepiq-link-share-access__form"
			data-testid="link-share-form"
			@submit.prevent="onUnlock">
			<!-- Who sent what, before the passphrase (REQ-KSR-002, board
			     CnKqLinkOpen): label, sender, recipient and environment, the
			     note and until when the link works. Never a value. -->
			<section
				v-if="about"
				class="keepiq-link-share-access__about"
				data-testid="link-share-about">
				<h2 v-if="about.label" data-testid="link-share-about-label">
					{{ about.label }}
				</h2>
				<span
					v-if="about.typeName"
					class="keepiq-link-share-access__type"
					data-testid="link-share-about-type">
					{{ about.typeName }}
				</span>
				<p v-if="about.senderName" data-testid="link-share-about-sender">
					{{ t('keepiq', 'From {name}', { name: about.senderName }) }}
				</p>
				<p v-if="forLine" data-testid="link-share-about-for">
					{{ forLine }}
				</p>
				<!-- The sender's note as a card (board CnKqLinkOpen): their
				     initials, the note, and since when it is ready. -->
				<section
					v-if="about.note"
					class="keepiq-link-share-access__note-card"
					:aria-label="t('keepiq', 'Note')"
					data-testid="link-share-about-note-card">
					<span
						v-if="senderInitials"
						class="keepiq-link-share-access__initials"
						aria-hidden="true"
						data-testid="link-share-about-initials">
						{{ senderInitials }}
					</span>
					<div class="keepiq-link-share-access__note-body">
						<h3>{{ t('keepiq', 'Note') }}</h3>
						<p
							class="keepiq-link-share-access__note"
							data-testid="link-share-about-note">
							{{ about.note }}
						</p>
						<span
							v-if="readyLine"
							class="keepiq-link-share-access__ready"
							data-testid="link-share-about-ready">
							{{ readyLine }}
						</span>
					</div>
				</section>
			</section>
			<p>
				{{
					t(
						'keepiq',
						'This link is protected with a password. Enter the password you received to view the secret.',
					)
				}}
			</p>

			<label>
				<span>{{ t('keepiq', 'Access password') }}</span>
				<input
					v-model="password"
					type="password"
					autocomplete="off"
					required
					data-testid="link-share-password" />
			</label>

			<p
				v-if="unlockError"
				class="keepiq-link-share-access__error"
				data-testid="link-share-unlock-error">
				{{ unlockError }}
			</p>

			<NcButton
				variant="primary"
				wide
				type="submit"
				:disabled="busy || !password"
				data-testid="link-share-submit">
				{{
					busy ? t('keepiq', 'Decrypting…') : t('keepiq', 'Reveal secret')
				}}
			</NcButton>
			<!-- Board CnKqLinkOpen: beside the button, a way out to the help
			     card for a recipient who did not expect this link. -->
			<NcButton
				v-if="about"
				variant="tertiary"
				wide
				type="button"
				data-testid="link-share-not-expected"
				@click="showHelp">
				{{ t('keepiq', 'I did not expect this') }}
			</NcButton>
			<!-- Board CnKqLinkOpen: until when the link works sits in the form
			     card's footer, under the button. -->
			<!-- A div, not a footer: the public shell styles footer elements
			     as the page footer. -->
			<div
				v-if="expiresLine"
				class="keepiq-link-share-access__form-footer"
				data-testid="link-share-form-footer">
				<p data-testid="link-share-about-expires">
					{{ expiresLine }}
				</p>
			</div>
		</form>

		<div
			v-else-if="snapshot"
			class="keepiq-link-share-access__snapshot"
			data-testid="link-share-snapshot">
			<!-- Status banner at the TOP, where a notice about the whole card
			     belongs — tucked under the field list it read as an afterthought
			     glued to the card's edge. -->
			<NcNoteCard type="warning" class="keepiq-link-share-access__usage-note">
				{{
					t(
						'keepiq',
						'You have viewed this share. It will not be reachable again once the usage cap is reached.',
					)
				}}
			</NcNoteCard>
			<!-- The fields, the countdown, "Hide now" and the confirmation:
			     one component shared with the portal handover (task 2.2). -->
			<SecretReveal
				:fields="snapshotFields"
				:shownAt="shownAt"
				@saved="onSaved" />
		</div>

		<!-- The board's trust cards (CnKqLinkOpen), next to the passphrase:
		     how it stays safe, how to know it is genuine, where to get help.
		     Generic text; only the sender's name and this page's address vary. -->
		<aside
			v-if="step === 1 && about"
			class="keepiq-link-share-access__trust"
			data-testid="link-share-trust">
			<section class="keepiq-link-share-access__trust-card">
				<h3>{{ t('keepiq', 'How it stays safe') }}</h3>
				<ul>
					<li>
						{{
							t(
								'keepiq',
								'You see this once. Close this screen and it is gone from the link.',
							)
						}}
					</li>
					<li>
						{{
							t(
								'keepiq',
								'It is stored encrypted and only unlocked for you when you reveal it.',
							)
						}}
					</li>
					<li>
						{{
							t(
								'keepiq',
								'Do not take a screenshot and do not forward it. Lost it? Ask the sender for a new one.',
							)
						}}
					</li>
				</ul>
			</section>
			<section class="keepiq-link-share-access__trust-card">
				<h3>{{ t('keepiq', 'How you know this is genuine') }}</h3>
				<ul>
					<li data-testid="link-share-trust-origin">
						{{
							t(
								'keepiq',
								'The address in your browser starts with {origin}',
								{ origin },
							)
						}}
					</li>
					<li>
						{{
							t(
								'keepiq',
								'The mail says who sent it and what it is, never the value itself. A password in mail or chat is not from us.',
							)
						}}
					</li>
					<li>
						{{
							t(
								'keepiq',
								'You get the passphrase by phone, on a number you already know.',
							)
						}}
					</li>
				</ul>
			</section>
			<section
				ref="helpCard"
				class="keepiq-link-share-access__trust-card"
				tabindex="-1"
				data-testid="link-share-help-card">
				<h3>{{ t('keepiq', 'Need help?') }}</h3>
				<p data-testid="link-share-trust-help">
					{{ helpLine }}
				</p>
			</section>
		</aside>
	</div>
</template>

<script>
import { NcButton, NcNoteCard } from '@nextcloud/vue'
import LinkUnavailableIcon from '../components/LinkUnavailableIcon.vue'
import SecretReveal from '../components/SecretReveal.vue'
import { parsePayload } from '../cardIdentity/cardIdentity.js'
import { useLinkShareStore } from '../store/modules/linkShare.js'
import { objectToMembers } from '../utils/additionalFields.js'

/**
 * Composite members whose value stays masked until revealed. Everything a
 * shoulder-surfer can abuse directly; expiry/cardholder/address read like
 * ordinary metadata and stay visible so the row is recognisable.
 *
 * @type {string[]}
 */
const MASKED_COMPOSITE_FIELDS = ['number', 'cvv', 'pin', 'bsn']

/**
 * @param {string|number|boolean|null|undefined} value A composite member's value.
 * @return {boolean} Whether it holds something to show.
 */
function isFilled(value) {
	return value !== null && value !== undefined && value !== ''
}

/**
 * The additional fields as rows. They live in the encrypted blob by design,
 * so they are treated as sensitive until the recipient reveals them.
 *
 * @param {object|undefined} additionalFields The name→value blob.
 * @return {Array<object>} Display rows.
 * @spec openspec/changes/implement-link-sharing/tasks.md#task-8.1
 */
function additionalFieldRows(additionalFields) {
	return objectToMembers(additionalFields).map((member) => ({
		id: `extra-${member.name}`,
		label: member.name,
		value: member.value,
		secret: true,
	}))
}

export default {
	name: 'LinkShareAccess',

	components: {
		LinkUnavailableIcon,
		NcButton,
		NcNoteCard,
		SecretReveal,
	},

	data() {
		return {
			token: '',
			share: null,
			/** Who sent what, from the about answer (REQ-KSR-002), or null. */
			about: null,
			snapshot: null,
			password: '',
			loading: false,
			busy: false,
			loadError: '',
			unlockError: '',
			/** @type {Date|null} When the secret was decrypted and shown. */
			shownAt: null,
			/** @type {{shownAt: Date, confirmedAt: Date}|null} The done state. */
			done: null,
		}
	},

	computed: {
		/**
		 * This page's address, for the trust card.
		 *
		 * @return {string} The origin.
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.1
		 */
		origin() {
			return window.location.origin
		},

		/**
		 * Who to contact when it does not work: the sender when known.
		 *
		 * @return {string} The line.
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.1
		 */
		helpLine() {
			const name = this.about?.senderName
			return name
				? this.t(
						'keepiq',
						'Does it not work, or did you not expect this? Contact {name}. In doubt, do not reveal it: the link stays.',
						{ name },
					)
				: this.t(
						'keepiq',
						'Does it not work, or did you not expect this? Contact the sender. In doubt, do not reveal it: the link stays.',
					)
		},

		/**
		 * The step the recipient is on: 1 read, 2 show, 4 all three done,
		 * 0 for no steps (loading, gone).
		 *
		 * @return {number} The step.
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.1
		 */
		step() {
			if (this.done) {
				return 4
			}
			if (this.snapshot) {
				return 2
			}
			return this.share && !this.loadError ? 1 : 0
		},

		/**
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.1
		 * @return {string[]} The three step labels.
		 */
		stepLabels() {
			return [
				this.t('keepiq', 'Read'),
				this.t('keepiq', 'Show'),
				this.t('keepiq', 'Confirm'),
			]
		},

		/**
		 * For whom and which environment, or ''.
		 *
		 * @return {string} The line.
		 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-link-page-says-who-sent-what-before-it-asks-for-the-passphrase-req-ksr-002
		 */
		forLine() {
			const name = this.about?.recipientName
			const environment = this.about?.environment
			if (name && environment) {
				return this.t('keepiq', 'For {name}, environment {environment}', {
					name,
					environment,
				})
			}
			if (name) {
				return this.t('keepiq', 'For {name}', { name })
			}
			return environment
				? this.t('keepiq', 'Environment {environment}', { environment })
				: ''
		},

		/**
		 * The sender's initials for the note card: first and last word, or ''.
		 *
		 * @return {string} The initials.
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.1
		 */
		senderInitials() {
			const name = (this.about?.senderName ?? '').trim()
			if (name === '') {
				return ''
			}
			const words = name.split(/\s+/)
			const first = words[0].charAt(0)
			const last = words.length > 1 ? words[words.length - 1].charAt(0) : ''
			return (first + last).toUpperCase()
		},

		/**
		 * Since when the share is ready, in the reader's locale, or ''.
		 *
		 * @return {string} The line.
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.1
		 */
		readyLine() {
			const at = this.about?.createdAt ? new Date(this.about.createdAt) : null
			if (!at || Number.isNaN(at.getTime())) {
				return ''
			}
			return this.t('keepiq', 'Ready since {date}', {
				date: at.toLocaleString(undefined, {
					dateStyle: 'long',
					timeStyle: 'short',
				}),
			})
		},

		/**
		 * Until when the link works, in the reader's locale, or ''.
		 *
		 * @return {string} The line.
		 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-link-page-says-who-sent-what-before-it-asks-for-the-passphrase-req-ksr-002
		 */
		expiresLine() {
			const at = this.about?.expiresAt ? new Date(this.about.expiresAt) : null
			if (!at || Number.isNaN(at.getTime())) {
				return ''
			}
			return this.t('keepiq', 'The link works until {date}', {
				date: at.toLocaleString(undefined, {
					dateStyle: 'long',
					timeStyle: 'short',
				}),
			})
		},

		/**
		 * The decrypted snapshot as labelled display rows.
		 *
		 * A card/identity secret stores a JSON composite in `key`
		 * (card-identity-items D1/D2) — it is parsed into its individual
		 * fields so the recipient sees "Card number", "CVV" … rows instead of
		 * a raw JSON blob. A plain string `key` stays one "Secret value" row.
		 * Additional fields (an encrypted name→value blob) follow.
		 *
		 * @return {Array<{id: string, label: string, value: string, secret: boolean, testid: (string|undefined)}>} Display rows.
		 * @spec openspec/changes/implement-link-sharing/tasks.md#task-8.1
		 */
		snapshotFields() {
			if (!this.snapshot) {
				return []
			}
			return [
				...this.headerFields(),
				...this.keyFields(),
				...additionalFieldRows(this.snapshot.additionalFields),
			]
		},
	},

	/**
	 * Resolve the share token from the route (or the URL path when no router
	 * is wired) and start the public Phase-1 fetch.
	 *
	 * @spec openspec/specs/link-sharing/spec.md#requirement-access-via-link
	 */
	mounted() {
		// The manifest router passes :token through props. When no
		// router is wired (component-test mount), we fall back to
		// reading the URL path so the spec can drive the flow.
		this.token = this.$route?.params?.token ?? this.tokenFromUrl()
		if (this.token) {
			this.loadShare()
		} else {
			this.loadError = this.t('keepiq', 'No share token in the URL.')
		}
	},

	methods: {
		/**
		 * Take a recipient who did not expect this link to the help card.
		 *
		 * @return {void}
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.1
		 */
		showHelp() {
			const card = this.$refs.helpCard
			if (!card) {
				return
			}
			card.scrollIntoView?.({ behavior: 'smooth', block: 'center' })
			card.focus({ preventScroll: true })
		},

		/**
		 * @spec openspec/specs/link-sharing/spec.md#requirement-access-via-link
		 */
		tokenFromUrl() {
			const m = String(window?.location?.pathname ?? '').match(
				/share\/link\/([^/?#]+)/,
			)
			return m ? decodeURIComponent(m[1]) : ''
		},

		/**
		 * The name, login and URL rows, each only when the snapshot has it.
		 *
		 * @return {Array<object>} Display rows.
		 * @spec openspec/changes/implement-link-sharing/tasks.md#task-8.1
		 */
		headerFields() {
			const labels = {
				name: this.t('keepiq', 'Name'),
				login: this.t('keepiq', 'Login'),
				url: this.t('keepiq', 'URL'),
			}
			return Object.entries(labels)
				.filter(([id]) => this.snapshot[id])
				.map(([id, label]) => ({
					id,
					label,
					value: String(this.snapshot[id]),
					secret: false,
				}))
		},

		/**
		 * The rows of the secret's value: a card/identity composite member by
		 * member, else one masked "Secret value" row when there is a value.
		 *
		 * @return {Array<object>} Display rows.
		 * @spec openspec/specs/card-identity-items/spec.md#requirement-composite-payload-stored-as-ciphertext-in-the-key-field
		 */
		keyFields() {
			const composite = parsePayload(this.snapshot.key ?? '')
			if (composite !== null) {
				return this.compositeFields(composite)
			}
			if (!this.snapshot.key) {
				return []
			}
			return [
				{
					id: 'key',
					label: this.t('keepiq', 'Secret value'),
					value: String(this.snapshot.key),
					secret: true,
					testid: 'link-share-value',
				},
			]
		},

		/**
		 * One row per filled composite member, the sensitive ones masked.
		 *
		 * @param {object} composite The parsed card/identity composite.
		 * @return {Array<object>} Display rows.
		 * @spec openspec/specs/card-identity-items/spec.md#requirement-composite-payload-stored-as-ciphertext-in-the-key-field
		 */
		compositeFields(composite) {
			return Object.entries(composite)
				.filter(([, value]) => isFilled(value))
				.map(([member, value]) => ({
					id: `key-${member}`,
					label: this.compositeLabel(member),
					value: String(value),
					secret: MASKED_COMPOSITE_FIELDS.includes(member),
				}))
		},

		/**
		 * The translated label for a card/identity composite member.
		 *
		 * An unknown member falls back to its raw name rather than being
		 * dropped — the recipient was sent this data on purpose.
		 *
		 * @param {string} member The composite member name.
		 * @return {string} The display label.
		 * @spec openspec/specs/card-identity-items/spec.md#requirement-composite-payload-stored-as-ciphertext-in-the-key-field
		 */
		compositeLabel(member) {
			const labels = {
				number: this.t('keepiq', 'Card number'),
				expiry: this.t('keepiq', 'Expiry'),
				cvv: this.t('keepiq', 'CVV'),
				pin: this.t('keepiq', 'PIN'),
				cardholder: this.t('keepiq', 'Cardholder'),
				firstName: this.t('keepiq', 'First name'),
				lastName: this.t('keepiq', 'Last name'),
				address: this.t('keepiq', 'Address'),
				phone: this.t('keepiq', 'Phone'),
				email: this.t('keepiq', 'Email'),
				bsn: this.t('keepiq', 'BSN'),
			}
			return labels[member] ?? member
		},

		/**
		 * Who sent what (REQ-KSR-002). Read before the share itself: serving
		 * the share counts a use, so on a one-use link the share is gone once
		 * it is served. A failure leaves the page as it was.
		 *
		 * @param {object} store The link share store.
		 * @return {Promise<void>}
		 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-link-page-says-who-sent-what-before-it-asks-for-the-passphrase-req-ksr-002
		 */
		loadAbout(store) {
			return Promise.resolve()
				.then(() => store.fetchPublicLinkShareAbout(this.token))
				.then((about) => {
					this.about = about && typeof about === 'object' ? about : null
				})
				.catch(() => {
					this.about = null
				})
		},

		/**
		 * Phase 1: fetch the public share metadata and encrypted snapshot for
		 * the token. A 404 is the generic not-found-or-expired answer.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-access-via-link
		 */
		async loadShare() {
			this.loading = true
			this.loadError = ''
			try {
				const store = useLinkShareStore()
				// Who sent what is extra and never fails the page; it is read
				// first because serving the share below may use it up.
				await this.loadAbout(store)
				this.share = await store.fetchPublicLinkShare(this.token)
			} catch (e) {
				this.share = null
				this.loadError =
					e?.response?.data?.message
					?? this.t(
						'keepiq',
						'This share is not available. It may have expired or been used up.',
					)
			} finally {
				this.loading = false
			}
		},

		/**
		 * The message after a wrong passphrase: that it was wrong and, while
		 * the serve answer says so, how many more times the link can be
		 * opened before it is burnt (a wrong passphrase costs no opening).
		 *
		 * @return {string} The message.
		 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-a-wrong-passphrase-says-how-many-more-times-the-link-can-be-opened-req-ksr-003
		 */
		wrongPassphraseMessage() {
			const wrong = this.t('keepiq', 'Invalid password. Please try again.')
			const left = Number(this.share?.attemptsLeft)
			if (!Number.isInteger(left) || left <= 0) {
				return wrong
			}
			return `${wrong} ${this.n(
				'keepiq',
				'You can open this link %n more time.',
				'You can open this link %n more times.',
				left,
			)}`
		},

		/**
		 * Phase 2: derive the Argon2id key from the supplied password,
		 * decrypt the snapshot in the browser. The confirm follows from
		 * "I have saved it" (onSaved).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/link-sharing/spec.md#requirement-kdf-for-snapshot-encryption
		 * @spec openspec/specs/link-sharing/spec.md#requirement-brute-force-protection
		 * @spec openspec/specs/link-sharing/spec.md#requirement-auto-deletion
		 */
		async onUnlock() {
			if (!this.password || this.busy) {
				return
			}
			this.busy = true
			this.unlockError = ''

			const store = useLinkShareStore()
			try {
				this.snapshot = await store.decryptPublicSnapshot(
					this.share,
					this.password,
				)
				this.shownAt = new Date()
			} catch (e) {
				// "Invalid password", NOT "does not match": nothing is being
				// compared against a second entry here — the recipient typed
				// one password and it failed to decrypt.
				this.unlockError = this.wrongPassphraseMessage()
			} finally {
				this.busy = false
			}
		},

		/**
		 * The recipient stored the secret: send the one /confirm (REQ-KSR-004),
		 * drop the decrypted value and the passphrase from the page and show
		 * when it was shown and confirmed. The use was counted when the blob
		 * was served, so a failed confirm does not undo the done state.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.3
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.5
		 */
		async onSaved() {
			if (this.done) {
				return
			}
			await useLinkShareStore()
				.confirmPublicLinkShare(this.token)
				.catch(() => null)
			this.done = {
				shownAt: this.shownAt ?? new Date(),
				confirmedAt: new Date(),
			}
			this.snapshot = null
			this.share = null
			this.password = ''
		},

		/**
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.3
		 * @param {Date} date A moment today.
		 * @return {string} Hours and minutes in the reader's locale.
		 */
		formatTime(date) {
			return date.toLocaleTimeString([], {
				hour: '2-digit',
				minute: '2-digit',
			})
		},
	},
}
</script>

<style scoped>
/* The band is the page header: it runs to the card's edges (the card's
   padding is 32px, 20px 16px on a phone) and keeps the card's top corners. */
.keepiq-link-share-access__band {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 12px;
	margin: -32px -32px 24px;
	padding: 16px 32px;
	border-radius: var(--border-radius-container, 16px)
		var(--border-radius-container, 16px) 0 0;
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
}

.keepiq-link-share-access__band-emblem {
	font-size: 28px;
	line-height: 1;
}

.keepiq-link-share-access__band-title {
	margin: 0;
	font-weight: 700;
	font-size: 1.2em;
}

.keepiq-link-share-access__band-sub {
	margin: 0 0 0 auto;
	padding: 2px 12px;
	border: 1px solid currentColor;
	border-radius: var(--border-radius-pill, 999px);
	font-size: 0.9em;
}

.keepiq-link-share-access__form-footer {
	margin-top: 16px;
	padding-top: 12px;
	border-top: 1px solid var(--color-border);
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.keepiq-link-share-access__form-footer p {
	margin: 0;
}

.keepiq-link-share-access__type {
	display: inline-block;
	margin: 0 0 8px 0;
	padding: 2px 10px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-pill, 999px);
	font-size: 12px;
	letter-spacing: 0.08em;
	text-transform: uppercase;
}

.keepiq-link-share-access__trust {
	display: grid;
	gap: 12px;
	margin-top: 16px;
}

.keepiq-link-share-access__trust-card {
	padding: 12px 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	background: var(--color-main-background);
}

.keepiq-link-share-access__trust-card h3 {
	margin: 0 0 8px;
	font-size: 1em;
}

.keepiq-link-share-access__trust-card ul {
	margin: 0;
	padding-inline-start: 20px;
	list-style: disc;
}

.keepiq-link-share-access {
	box-sizing: border-box;
	width: 100%;
	max-width: 480px;
	/* Centred by the public shell's flex wrapper (App.vue) — `auto` on both
	   axes keeps the card centred AND scrollable when taller than the
	   viewport. */
	margin: auto;
	padding: 32px;
	background: var(--color-main-background, #fff);
	border-radius: var(--border-radius-container, 16px);
	box-shadow: 0 8px 40px rgba(0, 0, 0, 0.2);
}

.keepiq-link-share-access__steps {
	display: flex;
	flex-wrap: wrap;
	gap: 8px 24px;
	margin: 0 0 16px 0;
	padding: 0;
	list-style: none;
}

.keepiq-link-share-access__step {
	display: flex;
	align-items: center;
	gap: 8px;
	font-size: 14px;
	font-weight: 600;
	color: var(--color-text-maxcontrast);
	white-space: nowrap;
}

.keepiq-link-share-access__step-hex {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 28px;
	height: 32px;
	font-size: 12px;
	font-weight: 700;
	clip-path: polygon(50% 0, 100% 25%, 100% 75%, 50% 100%, 0 75%, 0 25%);
	background: var(--color-background-darker);
	color: var(--color-main-text);
}

.keepiq-link-share-access__step[aria-current='step'] {
	color: var(--color-main-text);
}

.keepiq-link-share-access__step[aria-current='step']
	.keepiq-link-share-access__step-hex {
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
}

.keepiq-link-share-access__step--done {
	color: var(--color-main-text);
}

.keepiq-link-share-access__step--done .keepiq-link-share-access__step-hex {
	background: var(--color-success);
	color: var(--color-primary-element-text);
}

.keepiq-link-share-access__done h2 {
	margin: 0 0 12px 0;
	font-size: 18px;
	font-weight: 600;
	color: var(--color-success-text);
}

.keepiq-link-share-access__done-times {
	display: grid;
	gap: 4px;
	margin: 0 0 12px 0;
}

.keepiq-link-share-access__done-times div {
	display: flex;
	gap: 8px;
}

.keepiq-link-share-access__done-times dt {
	min-width: 96px;
	color: var(--color-text-maxcontrast);
}

.keepiq-link-share-access__done-times dd {
	margin: 0;
}

.keepiq-link-share-access__saved {
	margin-top: 16px;
}

.keepiq-link-share-access__header h1 {
	margin: 0 0 16px 0;
	font-size: 20px;
	font-weight: 600;
}

.keepiq-link-share-access__form label {
	display: block;
	margin: 12px 0;
}

.keepiq-link-share-access__form label span {
	display: block;
	margin-bottom: 4px;
	font-size: 13px;
	color: var(--color-text-maxcontrast, #666);
}

.keepiq-link-share-access__form input {
	box-sizing: border-box;
	display: block;
	width: 100%;
	padding: 10px 12px;
	border: 2px solid var(--color-border-maxcontrast, #949494);
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-main-background, #fff);
	color: var(--color-main-text, #222);
}

.keepiq-link-share-access__form input:focus-visible {
	border-color: var(--color-main-elevated, var(--color-primary-element, #21468b));
	outline: none;
}

.keepiq-link-share-access__form > .button-vue,
.keepiq-link-share-access__form > button {
	margin-top: 8px;
}

.keepiq-link-share-access__about {
	margin-block-end: calc(var(--default-grid-baseline) * 4);
}

.keepiq-link-share-access__eyebrow {
	margin: 0;
	color: var(--color-text-maxcontrast);
	font-size: 0.8125rem;
	letter-spacing: 0.04em;
	text-transform: uppercase;
}

.keepiq-link-share-access__note-card {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 4);
	align-items: flex-start;
	margin: calc(var(--default-grid-baseline) * 3) 0;
	padding: calc(var(--default-grid-baseline) * 5)
		calc(var(--default-grid-baseline) * 6);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	background: var(--color-main-background);
}

.keepiq-link-share-access__initials {
	flex: none;
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 36px;
	height: 41px;
	clip-path: polygon(50% 0, 100% 25%, 100% 75%, 50% 100%, 0 75%, 0 25%);
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
	font-size: 0.8125rem;
	font-weight: 700;
}

.keepiq-link-share-access__note-body {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 1.5);
	min-width: 0;
}

.keepiq-link-share-access__note-body h3 {
	margin: 0;
	font-size: 1rem;
}

.keepiq-link-share-access__note {
	margin: 0;
	line-height: 1.55;
	white-space: pre-line;
}

.keepiq-link-share-access__ready {
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.8125rem;
	color: var(--color-text-maxcontrast);
}

.keepiq-link-share-access__error {
	color: var(--color-error-text);
}

.keepiq-link-share-access__not-found {
	padding: 16px 0 8px;
	text-align: center;
}

.keepiq-link-share-access__not-found h2 {
	margin: 0 0 8px 0;
	font-size: 18px;
	font-weight: 600;
}

.keepiq-link-share-access__not-found p {
	margin: 0;
	color: var(--color-text-maxcontrast, #666);
}

.keepiq-link-share-access__reasons {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin: 16px 0;
	padding: 16px 0 0 20px;
	border-top: 1px solid var(--color-border, #b6c2dd);
	text-align: start;
	line-height: 1.5;
}

.keepiq-link-share-access__usage-note {
	margin: 0 0 16px 0;
}

/* Phone layout (boards CnKqLinkOpenPhone, CnKqLinkRevealPhone; the boards
   switch at 720px): the card fills the screen, smaller step hexagons, and a
   field row puts its label above the value and actions. */
/* Board CnKqLinkOpen on a desktop: the steps beside the title, the form on
   the left and the trust cards in their own column on the right. */
@media (min-width: 1024px) {
	.keepiq-link-share-access--wide {
		display: grid;
		grid-template-columns: minmax(0, 1fr) 380px;
		column-gap: 24px;
		align-items: start;
		max-width: 1136px;
	}

	.keepiq-link-share-access--wide > .keepiq-link-share-access__band,
	.keepiq-link-share-access--wide > .keepiq-link-share-access__header {
		grid-column: 1 / -1;
	}

	.keepiq-link-share-access--wide > .keepiq-link-share-access__header {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: 8px 24px;
	}

	.keepiq-link-share-access--wide > .keepiq-link-share-access__form {
		grid-column: 1;
		grid-row: 3;
	}

	.keepiq-link-share-access--wide > .keepiq-link-share-access__trust {
		grid-column: 2;
		grid-row: 3;
		margin-top: 0;
	}
}

@media (max-width: 720px) {
	.keepiq-link-share-access {
		max-width: none;
		min-height: 100%;
		padding: 20px 16px;
		border-radius: 0;
		box-shadow: none;
	}

	.keepiq-link-share-access__band {
		margin: -20px -16px 16px;
		padding: 12px 16px;
		border-radius: 0;
	}

	.keepiq-link-share-access__step {
		gap: 6px;
		font-size: 13px;
	}

	.keepiq-link-share-access__step-hex {
		width: 24px;
		height: 28px;
		font-size: 11px;
	}

	.keepiq-link-share-access__done-times div {
		flex-direction: column;
		gap: 0;
	}
}
</style>
