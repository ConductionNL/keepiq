import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { defineStore } from 'pinia'
import {
	decryptSnapshot,
	encryptSnapshot,
	generateLinkPassword,
} from '../../crypto/index.js'

/** The dialog choices the server stores; the passphrase is never one. */
const SENT_CHOICES = [
	'expiry',
	'passphraseDelivery',
	'recipientName',
	'recipientEmail',
	'environment',
	'note',
]

/**
 * The dialog choices that go with the create request: the non-empty strings
 * among SENT_CHOICES. The passphrase is left out by construction.
 *
 * @param {object} choices The dialog's choices.
 * @return {object} The fields to send.
 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
 */
export function sentChoices(choices) {
	const out = {}
	if (!choices || typeof choices !== 'object') {
		return out
	}
	for (const key of SENT_CHOICES) {
		const value = choices[key]
		if (typeof value === 'string' && value.trim() !== '') {
			out[key] = value.trim()
		}
	}
	return out
}

/**
 * Pinia store for password-protected link shares.
 *
 * The store owns the browser-side encryption flow (Argon2id KDF + AES-GCM)
 * and the authenticated management API (list, create, revoke). The owner's
 * secret plaintext is decrypted by the caller (the secrets feature) and
 * handed to `createLinkShare` as a serialized snapshot — this store never
 * needs the owner's RSA key directly.
 */
export const useLinkShareStore = defineStore('linkShare', {
	state: () => ({
		/** @type {Array<object>} Link shares for the current secret (metadata only). */
		linkShares: [],
		/** @type {boolean} Whether a request is in flight. */
		loading: false,
		/** @type {string|null} One-time display of the generated password. */
		createdPassword: null,
		/** @type {string|null} One-time display of the generated link URL. */
		createdLinkUrl: null,
	}),

	actions: {
		/**
		 * Load the link shares for a secret (metadata only — no blobs).
		 *
		 * @param {string} secretId The secret ID
		 * @spec openspec/specs/link-sharing/spec.md#requirement-multiple-concurrent-link-shares
		 */
		async fetchLinkShares(secretId) {
			this.loading = true
			try {
				const response = await axios.get(
					generateUrl(
						`/apps/keepiq/api/v1/secrets/${secretId}/link-shares`,
					),
				)
				this.linkShares = response.data || []
			} finally {
				this.loading = false
			}
		},

		/**
		 * Create a link share from an already-decrypted snapshot.
		 *
		 * Generates a one-time password, derives an AES key via Argon2id,
		 * encrypts the snapshot client-side, and POSTs only the encrypted blob
		 * and salt. The password is stored transiently for a single display and
		 * is never transmitted to the server.
		 *
		 * @param {string} secretId The secret ID
		 * @param {object} snapshot The plaintext snapshot fields (key, login, additionalFields)
		 * @param {number} usageLimit The usage limit (1-10)
		 * @param {string|null} expiresAt Optional ISO-8601 expiry timestamp
		 * @param {object} [choices] What the share-via-link dialog chose
		 *   (keepiq-share-sender): `passphrase` (the read-out passphrase the
		 *   snapshot is encrypted with; never sent), `expiry` ('24h', '7d' or
		 *   '30d'), `passphraseDelivery` ('phone' or 'known'), `recipientName`,
		 *   `recipientEmail`, `environment` and `note`. Without a passphrase a
		 *   random password is generated, as before.
		 * @return {Promise<object>} The created link share metadata
		 * @spec openspec/specs/link-sharing/spec.md#requirement-create-link-share
		 * @spec openspec/specs/link-sharing/spec.md#requirement-kdf-for-snapshot-encryption
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
		 */
		async createLinkShare(
			secretId,
			snapshot,
			usageLimit = 1,
			expiresAt = null,
			choices = {},
		) {
			this.loading = true
			try {
				const chosen =
					typeof choices?.passphrase === 'string'
						? choices.passphrase.trim()
						: ''
				const password = chosen !== '' ? chosen : generateLinkPassword()
				const { blob, salt } = await encryptSnapshot(
					JSON.stringify(snapshot),
					password,
				)

				const response = await axios.post(
					generateUrl(
						`/apps/keepiq/api/v1/secrets/${secretId}/link-shares`,
					),
					{
						encryptedSecretSnapshot: blob,
						argon2idSalt: salt,
						usageLimit,
						expiresAt,
						...sentChoices(choices),
					},
				)

				this.linkShares.push(response.data)
				this.createdPassword = password
				this.createdLinkUrl = response.data.linkUrl
				return response.data
			} finally {
				this.loading = false
			}
		},

		/**
		 * Revoke (delete) a link share by ID.
		 *
		 * @param {string} id The link share ID
		 * @spec openspec/specs/link-sharing/spec.md#requirement-manual-revocation
		 */
		/**
		 * Load what became of each link share of a secret: live and ended,
		 * with the status chain and log (keepiq-share-sender REQ-KSS-003).
		 *
		 * @param {string} secretId The secret ID
		 * @return {Promise<Array<object>>} The statuses
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
		 */
		async fetchLinkShareStatuses(secretId) {
			const response = await axios.get(
				generateUrl(
					`/apps/keepiq/api/v1/secrets/${secretId}/link-shares/status`,
				),
			)
			return response.data || []
		},

		/**
		 * Run a sender action on a live link share (REQ-KSS-004).
		 *
		 * @param {string} id The link share ID
		 * @param {'resend'|'remind'|'passphrase-read-out'} action The action
		 * @return {Promise<object>} The answer (`mailSent` or `recorded`)
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
		 */
		async linkShareAction(id, action) {
			const response = await axios.post(
				generateUrl(`/apps/keepiq/api/v1/link-shares/${id}/${action}`),
			)
			return response.data || {}
		},

		/**
		 * Contact persons matching a search text, as the app that keeps them
		 * answers for the signed-in user (pipelinq). No rows when nobody
		 * answers; the dialog then keeps its text fields.
		 *
		 * @param {string} search The search text.
		 * @return {Promise<{contacts: Array<{name: string, email: string, phone: ?string, organisation: ?string}>, answered: boolean}>}
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-the-recipient-comes-from-pipelinq-when-it-is-installed-req-kss-006
		 */
		async searchLinkShareContacts(search) {
			const response = await axios.get(
				generateUrl('/apps/keepiq/api/v1/link-share-contacts'),
				{ params: { search } },
			)
			const data = response.data || {}
			return {
				contacts: Array.isArray(data.contacts) ? data.contacts : [],
				answered: data.answered === true,
			}
		},

		/**
		 * The share dialog's defaults: expiry choices and default, reminder
		 * hours and the passphrase word list (keepiq-share-sender REQ-KSS-002).
		 *
		 * @return {Promise<{defaultExpiry: string, expiryChoices: string[], reminderHours: number, passphraseWords: string[]}>} The defaults
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-the-passphrase-is-generated-always-required-and-passed-on-outside-the-mail-req-kss-002
		 */
		async fetchLinkShareDefaults() {
			const response = await axios.get(
				generateUrl('/apps/keepiq/api/v1/link-share-defaults'),
			)
			const data = response.data || {}
			return {
				defaultExpiry: data.defaultExpiry || '7d',
				expiryChoices: Array.isArray(data.expiryChoices)
					? data.expiryChoices
					: ['24h', '7d', '30d'],
				reminderHours: Number.isInteger(data.reminderHours)
					? data.reminderHours
					: 48,
				passphraseWords: Array.isArray(data.passphraseWords)
					? data.passphraseWords
					: [],
			}
		},

		async deleteLinkShare(id) {
			await axios.delete(generateUrl(`/apps/keepiq/api/v1/link-shares/${id}`))
			this.linkShares = this.linkShares.filter((share) => share.id !== id)
		},

		/**
		 * Clear the transient one-time password and link URL (on dialog close).
		 *
		 * @spec openspec/specs/link-sharing/spec.md#requirement-create-link-share
		 */
		clearCreatedPassword() {
			this.createdPassword = null
			this.createdLinkUrl = null
		},

		/**
		 * Who sent what (sender, label, type, recipient, environment,
		 * expiry, note), never a value. Its own route: it counts no use.
		 *
		 * @param {string} token The public token from the share URL
		 * @return {Promise<object>} The share's plain metadata
		 *
		 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-link-page-says-who-sent-what-before-it-asks-for-the-passphrase-req-ksr-002
		 */
		async fetchPublicLinkShareAbout(token) {
			const response = await axios.get(
				generateUrl(
					`/apps/keepiq/api/v1/public/link-shares/${encodeURIComponent(token)}/about`,
				),
			)
			return response.data
		},

		/**
		 * Phase 1 — fetch the public-share metadata (ciphertext blob +
		 * salt) by token. Runs with NO Nextcloud session — the
		 * controller is `#[PublicPage]`. A 404 is the generic
		 * not-found-or-expired response. Each fetch counts as one use and
		 * one attempt on the server.
		 *
		 * @param {string} token The public token from the share URL
		 * @return {Promise<object>} The public link-share metadata
		 *
		 * @spec openspec/changes/implement-link-sharing/tasks.md#task-8.1
		 */
		async fetchPublicLinkShare(token) {
			const response = await axios.get(
				generateUrl(
					`/apps/keepiq/api/v1/public/link-shares/${encodeURIComponent(token)}`,
				),
			)
			return response.data
		},

		/**
		 * Phase 2 — confirm that the recipient successfully decrypted
		 * the blob. The server resets the attempts; the use was counted
		 * when the blob was fetched.
		 *
		 * @param {string} token The public token
		 * @return {Promise<object>} The updated usage envelope
		 *   `{ usageCount, usageLimit, remaining }`
		 *
		 * @spec openspec/changes/implement-link-sharing/tasks.md#task-8.1
		 */
		async confirmPublicLinkShare(token) {
			const response = await axios.post(
				generateUrl(
					`/apps/keepiq/api/v1/public/link-shares/${encodeURIComponent(token)}/confirm`,
				),
				{},
			)
			return response.data
		},

		/**
		 * Decrypt the public-share blob with the recipient-supplied
		 * password. Wraps the shared Argon2id-AES-GCM decrypt step so
		 * the LinkShareAccess view stays thin.
		 *
		 * @param {object} share The Phase-1 public-share payload (carries
		 *   `encryptedSecretSnapshot`, `argon2idSalt`)
		 * @param {string} password The user-supplied access password
		 * @return {Promise<object>} The decrypted snapshot object
		 *
		 * @spec openspec/changes/implement-link-sharing/tasks.md#task-8.1
		 */
		async decryptPublicSnapshot(share, password) {
			const plaintext = await decryptSnapshot(
				share.encryptedSecretSnapshot,
				share.argon2idSalt,
				password,
			)
			return JSON.parse(plaintext)
		},
	},
})
