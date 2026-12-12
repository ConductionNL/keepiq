<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  WriteSecretForAppDialog — collects plaintext fields, fetches the
  application's certificate, encrypts client-side, and POSTs the
  ciphertext to /api/v1/secrets with owner_type=application.

  The writing user CANNOT decrypt the result — only the application
  (holder of the matching private key) can. The dialog shows a
  confirmation on success and clears the form fields immediately so
  the plaintext does not linger in component state.

  @spec openspec/changes/implement-application-mgmt/tasks.md#task-10.6
-->
<template>
	<CnDialog
		:name="dialogName"
		:open="open"
		size="normal"
		@update:open="onUpdateOpen">
		<div class="write-secret-for-app">
			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>
			<NcNoteCard
				v-if="success"
				type="success"
				data-testid="write-secret-success">
				{{
					t(
						'keepiq',
						'Secret written. The application can decrypt it with its private key.',
					)
				}}
			</NcNoteCard>

			<p class="write-secret-for-app__intro">
				{{
					t(
						'keepiq',
						"These fields are encrypted in your browser with the application's public key. You will not be able to read the secret back.",
					)
				}}
			</p>

			<NcTextField
				v-model="name"
				:label="t('keepiq', 'Name')"
				:required="true"
				data-testid="write-secret-name" />

			<NcTextField v-model="url" :label="t('keepiq', 'URL (optional)')" />

			<NcTextField v-model="login" :label="t('keepiq', 'Login (optional)')" />

			<NcPasswordField
				v-model="value"
				:label="t('keepiq', 'Secret value')"
				:required="true"
				data-testid="write-secret-value" />

			<NcTextArea
				v-model="additionalFields"
				:label="t('keepiq', 'Additional fields (optional JSON)')"
				rows="3" />
		</div>

		<template #actions>
			<NcButton variant="secondary" @click="onUpdateOpen(false)">
				{{ t('keepiq', 'Close') }}
			</NcButton>
			<NcButton
				variant="primary"
				:disabled="busy || !canSubmit"
				data-testid="write-secret-submit"
				@click="submit">
				{{ submitLabel }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import {
	NcButton,
	NcNoteCard,
	NcPasswordField,
	NcTextArea,
	NcTextField,
} from '@nextcloud/vue'
import { evaluateHibp, evaluateScore, fetchPolicy } from '../policy/policy.js'
import { useApplicationStore } from '../store/modules/application.js'

export default {
	name: 'WriteSecretForAppDialog',

	components: {
		NcButton,
		CnDialog,
		NcNoteCard,
		NcPasswordField,
		NcTextArea,
		NcTextField,
	},

	props: {
		open: {
			type: Boolean,
			default: false,
		},

		applicationId: {
			type: String,
			default: '',
		},

		applicationName: {
			type: String,
			default: '',
		},
	},

	emits: ['close', 'written'],

	data() {
		return {
			name: '',
			url: '',
			login: '',
			value: '',
			additionalFields: '',
			busy: false,
			error: '',
			success: false,
		}
	},

	computed: {
		/**
		 * The dialog heading, naming the owning application when known.
		 *
		 * @return {string}
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-attribute-secrets-to-application
		 */
		dialogName() {
			return this.applicationName
				? this.t('keepiq', 'Write secret for {app}', {
						app: this.applicationName,
					})
				: this.t('keepiq', 'Write secret')
		},

		/**
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-attribute-secrets-to-application
		 */
		canSubmit() {
			return (
				this.applicationId !== ''
				&& this.name.trim() !== ''
				&& this.value !== ''
			)
		},

		/**
		 * The submit button label, which reports the in-browser encryption
		 * step while the write is in flight.
		 *
		 * @return {string}
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-attribute-secrets-to-application
		 */
		submitLabel() {
			return this.busy
				? this.t('keepiq', 'Encrypting…')
				: this.t('keepiq', 'Write secret')
		},
	},

	methods: {
		/**
		 * @param {boolean} value Whether the dialog is open.
		 *
		 * @spec exclude Event re-emitter: resets the form and emits close when the dialog closes.
		 */
		onUpdateOpen(value) {
			if (!value) {
				this.reset()
				this.$emit('close')
			}
		},

		/**
		 * @spec exclude Transient UI reset: clears the form fields, error and success flags.
		 */
		reset() {
			this.name = ''
			this.url = ''
			this.login = ''
			this.value = ''
			this.additionalFields = ''
			this.error = ''
			this.success = false
		},

		/**
		 * Encrypt the fields under the application's certificate (in the
		 * store) and write the secret against that application.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-attribute-secrets-to-application
		 */
		async submit() {
			if (!this.canSubmit || this.busy) {
				return
			}
			this.busy = true
			this.error = ''
			this.success = false

			try {
				// The organisation password policy, as the create and edit
				// dialogs apply it, before the value is encrypted (keepiq#746).
				const policyReason = await this.policyReason()
				if (policyReason !== null) {
					this.error = policyReason
					return
				}
				const result = await useApplicationStore().writeSecretForApplication(
					this.applicationId,
					this.plainPayload(),
				)

				// Wipe the plaintext immediately so a stale dialog
				// cannot leak it back via the v-model.
				this.value = ''
				this.success = true
				this.$emit('written', result)
			} catch (e) {
				this.error = this.writeFailureText(e)
			} finally {
				this.busy = false
			}
		},

		/**
		 * The plaintext fields the store encrypts for the application.
		 *
		 * @return {object}
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-attribute-secrets-to-application
		 */
		plainPayload() {
			return {
				name: this.name.trim(),
				url: this.url || null,
				login: this.login || null,
				key: this.value,
				additionalFields: this.additionalFields
					? this.parseAdditional()
					: null,
			}
		},

		/**
		 * @param {Error|object} e Why the write failed.
		 * @return {string} The server's message, else the error's, else the dialog's text.
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-attribute-secrets-to-application
		 */
		writeFailureText(e) {
			return (
				e?.response?.data?.message
				?? e?.message
				?? this.t('keepiq', 'Write failed')
			)
		},

		/**
		 * Why the value breaks the organisation password policy (strength
		 * floor, then a breach hit when the policy blocks those), or null.
		 *
		 * @return {Promise<string|null>}
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-attribute-secrets-to-application
		 */
		async policyReason() {
			const policy = await fetchPolicy()
			const verdict = evaluateScore(policy, 'login', this.value)
			if (!verdict.compliant) {
				return verdict.reason
			}
			return evaluateHibp(policy, 'login', this.value)
		},

		/**
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-attribute-secrets-to-application
		 */
		parseAdditional() {
			const raw = this.additionalFields.trim()
			if (raw === '') {
				return null
			}
			try {
				// Try to JSON.parse; if it fails, send the raw string.
				return JSON.parse(raw)
			} catch {
				return raw
			}
		},
	},
}
</script>

<style scoped>
.write-secret-for-app {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 8px 0;
}

.write-secret-for-app__intro {
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
	margin: 0 0 4px 0;
}
</style>
