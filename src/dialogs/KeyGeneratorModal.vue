<template>
	<CnDialog
		:name="t('keepiq', 'Generate key')"
		:open="open"
		size="normal"
		@update:open="onUpdateOpen">
		<div class="key-generator-modal">
			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>

			<div
				v-if="passphraseOffered"
				class="key-generator-modal__mode"
				role="radiogroup"
				:aria-label="t('keepiq', 'Kind of key')">
				<NcCheckboxRadioSwitch
					v-model="mode"
					type="radio"
					value="password"
					name="key-generator-mode"
					data-testid="mode-password">
					{{ t('keepiq', 'Password') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch
					v-model="mode"
					type="radio"
					value="passphrase"
					name="key-generator-mode"
					data-testid="mode-passphrase">
					{{ t('keepiq', 'Passphrase') }}
				</NcCheckboxRadioSwitch>
			</div>

			<fieldset
				v-if="mode === 'passphrase'"
				class="key-generator-modal__basic"
				data-testid="passphrase-options">
				<NcInputField
					v-model="wordsInput"
					type="number"
					:label="t('keepiq', 'Number of words')"
					:min="4"
					:max="12" />
				<NcInputField
					v-model="separator"
					:label="t('keepiq', 'Separator')" />
				<NcCheckboxRadioSwitch v-model="capitalise" type="switch">
					{{ t('keepiq', 'Capitalise each word') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="includeNumber" type="switch">
					{{ t('keepiq', 'Include a number') }}
				</NcCheckboxRadioSwitch>
			</fieldset>

			<fieldset
				v-if="mode === 'password'"
				:disabled="regex.length > 0"
				class="key-generator-modal__basic">
				<NcInputField
					v-model="lengthInput"
					type="number"
					:label="t('keepiq', 'Length')"
					:min="minLength"
					:max="maxLength" />
				<p
					v-if="policyFloorActive"
					class="key-generator-modal__policy-hint"
					data-testid="policy-floor-hint">
					{{
						t('keepiq', 'Locked by org policy: minimum length {min}', {
							min: minLength,
						})
					}}
				</p>

				<NcCheckboxRadioSwitch
					v-model="includeSpecialCharacters"
					type="switch"
					:disabled="symbolLocked">
					{{
						symbolLocked
							? t(
									'keepiq',
									'Include special characters (locked by org policy)',
								)
							: t('keepiq', 'Include special characters')
					}}
				</NcCheckboxRadioSwitch>

				<NcInputField
					v-model="excludedCharacters"
					:label="t('keepiq', 'Exclude characters')" />
			</fieldset>

			<details
				v-if="mode === 'password'"
				class="key-generator-modal__advanced">
				<summary>{{ t('keepiq', 'Advanced') }}</summary>
				<NcInputField
					v-model="regex"
					:label="t('keepiq', 'Regex pattern')"
					:helperText="
						t(
							'keepiq',
							'When set, overrides length, special characters and exclusions.',
						)
					" />
			</details>

			<div v-if="generatedKey" class="key-generator-modal__preview">
				<!-- v9 models through `modelValue`; `:value` is a dead binding. -->
				<NcInputField
					:modelValue="generatedKey"
					:label="t('keepiq', 'Generated key')"
					:readOnly="true"
					:showTrailingButton="true"
					:trailingButtonLabel="t('keepiq', 'Copy to clipboard')"
					@trailingButtonClick="copyToClipboard">
					<template #trailing-button-icon>
						<ContentCopy :size="20" />
					</template>
				</NcInputField>
			</div>
		</div>

		<template #actions>
			<NcButton variant="tertiary" @click="onUpdateOpen(false)">
				{{ t('keepiq', 'Cancel') }}
			</NcButton>
			<NcButton variant="secondary" :disabled="loading" @click="generate">
				<template #icon>
					<NcLoadingIcon v-if="loading" :size="20" />
					<Dice5 v-else :size="20" />
				</template>
				{{ t('keepiq', 'Generate') }}
			</NcButton>
			<NcButton variant="primary" :disabled="!generatedKey" @click="use">
				{{ t('keepiq', 'Use') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcInputField,
	NcLoadingIcon,
	NcNoteCard,
} from '@nextcloud/vue'
import ContentCopy from 'vue-material-design-icons/ContentCopy.vue'
import Dice5 from 'vue-material-design-icons/Dice5.vue'
import {
	generateKey,
	generatePassphrase,
	passphraseAllowed,
} from '../generator/generator.js'
import { fetchPolicy } from '../policy/policy.js'

export default {
	name: 'KeyGeneratorModal',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		CnDialog,
		NcInputField,
		NcLoadingIcon,
		NcNoteCard,
		ContentCopy,
		Dice5,
	},

	props: {
		/**
		 * Whether the dialog is open.
		 */
		open: {
			type: Boolean,
			default: false,
		},
	},

	data() {
		return {
			lengthInput: 16,
			includeSpecialCharacters: true,
			excludedCharacters: '',
			regex: '',
			generatedKey: '',
			loading: false,
			error: null,
			minLength: 8,
			maxLength: 128,
			policyFloorActive: false,
			symbolLocked: false,
			policy: null,
			mode: 'password',
			wordsInput: 5,
			separator: '-',
			capitalise: false,
			includeNumber: false,
		}
	},

	computed: {
		/**
		 * Whether to offer passphrases: on unless the organisation policy
		 * switched them off.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/client-side-key-generator/specs/passphrase-generator/spec.md#requirement-passphrases-follow-the-organisation-password-policy
		 */
		passphraseOffered() {
			return passphraseAllowed(this.policy)
		},
	},

	/**
	 * Clamp the controls to the org policy floor (org-password-policies
	 * §5.2) — the server clamp stays authoritative regardless.
	 *
	 * @spec openspec/specs/org-password-policies/spec.md#requirement-generator-locked-to-policy
	 */
	async mounted() {
		const policy = await fetchPolicy()
		this.policy = policy ?? null
		if (policy?.policy_enabled === true) {
			const floor = Math.min(
				Number.parseInt(policy.generator_min_length, 10) || 0,
				this.maxLength,
			)
			if (floor > this.minLength) {
				this.minLength = floor
				this.policyFloorActive = true
				if (Number(this.lengthInput) < floor) {
					this.lengthInput = floor
				}
			}
			if (policy.generator_require_symbol === true) {
				this.includeSpecialCharacters = true
				this.symbolLocked = true
			}
		}
	},

	methods: {
		/**
		 * Proxy the dialog's open state to the parent and reset on close.
		 *
		 * @param {boolean} value The new open state.
		 *
		 * @spec exclude Event re-emitter: resets transient state and emits update:open.
		 */
		onUpdateOpen(value) {
			if (value === false) {
				this.reset()
			}
			this.$emit('update:open', value)
		},

		/**
		 * Reset transient state (preview + error) when the dialog closes.
		 *
		 * @spec exclude Transient UI reset: clears preview, error and loading flags on close.
		 */
		reset() {
			this.generatedKey = ''
			this.error = null
			this.loading = false
		},

		/**
		 * Generate the key in the browser and display it. The value never
		 * leaves this page unencrypted: the server only sees the ciphertext
		 * once the secret is saved.
		 *
		 * @spec openspec/specs/key-generator/spec.md#requirement-default-generation
		 * @spec openspec/specs/key-generator/spec.md#requirement-frontend-integration
		 * @spec openspec/changes/client-side-key-generator/specs/passphrase-generator/spec.md#requirement-generate-a-passphrase
		 */
		async generate() {
			this.loading = true
			this.error = null

			try {
				this.generatedKey =
					this.mode === 'passphrase' && this.passphraseOffered
						? generatePassphrase(this.passphraseOptions(), this.policy)
						: generateKey(this.passwordOptions(), this.policy)
			} catch (e) {
				this.generatedKey = ''
				this.error = e?.message || t('keepiq', 'Failed to generate key')
			} finally {
				this.loading = false
			}
		},

		/**
		 * The passphrase generator's options from the form.
		 *
		 * @return {object}
		 * @spec openspec/changes/client-side-key-generator/specs/passphrase-generator/spec.md#requirement-generate-a-passphrase
		 */
		passphraseOptions() {
			return {
				words: Number(this.wordsInput),
				separator: this.separator,
				capitalise: this.capitalise,
				includeNumber: this.includeNumber,
			}
		},

		/**
		 * The password generator's options: the pattern alone when one is set.
		 *
		 * @return {object}
		 * @spec openspec/specs/key-generator/spec.md#requirement-default-generation
		 */
		passwordOptions() {
			if (this.regex) {
				return { regex: this.regex }
			}
			return {
				length: Number(this.lengthInput),
				includeSpecialCharacters: this.includeSpecialCharacters,
				excludedCharacters: this.excludedCharacters,
			}
		},

		/**
		 * Emit the generated value to the parent and close the dialog.
		 *
		 * @spec openspec/specs/key-generator/spec.md#requirement-frontend-integration
		 */
		use() {
			if (!this.generatedKey) {
				return
			}
			this.$emit('generated', this.generatedKey)
			this.onUpdateOpen(false)
		},

		/**
		 * Copy the generated key to the clipboard.
		 *
		 * @spec openspec/specs/key-generator/spec.md#requirement-frontend-integration
		 */
		async copyToClipboard() {
			if (!this.generatedKey || !navigator.clipboard) {
				return
			}
			await navigator.clipboard.writeText(this.generatedKey)
		},
	},
}
</script>

<style scoped>
.key-generator-modal {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 0 8px 8px;
}

.key-generator-modal__basic {
	display: flex;
	flex-direction: column;
	gap: 12px;
	border: none;
	margin: 0;
	padding: 0;
}

.key-generator-modal__mode {
	display: flex;
	gap: 16px;
}

.key-generator-modal__advanced summary {
	cursor: pointer;
	padding: 8px 0;
	font-weight: bold;
}

.key-generator-modal__preview {
	margin-top: 8px;
}

.key-generator-modal__policy-hint {
	color: var(--color-text-maxcontrast, #777);
	font-size: 13px;
	margin: 0;
}
</style>
