<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
  -->

<!--
  SecretReveal: a revealed secret shown once (boards CnKqLinkReveal,
  CnKqLinkRevealPhone, Components block 17). The fields as labelled rows with
  show/hide on the masked ones and a copy button each, a countdown after which
  the values hide again, "Hide now" to hide them at once, and the confirmation:
  a checkbox that the reader saved it, then "I have saved it" (event `saved`).

  The values never leave this component except through the copy button; once
  hidden they are not drawn again, so a reader who did not save them asks the
  sender for a new one. The parent drops the values on `saved`.
-->
<template>
	<div class="keepiq-secret-reveal" data-testid="secret-reveal">
		<p
			v-if="!hidden"
			class="keepiq-secret-reveal__timer"
			role="timer"
			data-testid="secret-reveal-timer">
			<span>{{ timerLine }}</span>
			<span class="keepiq-secret-reveal__clock" aria-hidden="true">{{
				clock
			}}</span>
		</p>
		<p
			v-else
			class="keepiq-secret-reveal__hidden"
			role="status"
			data-testid="secret-reveal-hidden">
			{{
				t(
					'keepiq',
					'Hidden. Did you not save it? Ask the sender for a new link.',
				)
			}}
		</p>
		<p
			v-if="!hidden && itemType === 'environment-login'"
			class="keepiq-secret-reveal__advice"
			data-testid="secret-reveal-advice">
			{{ t('keepiq', 'Change this password when you first sign in.') }}
		</p>
		<ul v-if="!hidden" class="keepiq-secret-reveal__fields">
			<li
				v-for="field in fields"
				:key="field.id"
				class="keepiq-secret-reveal__field"
				:data-testid="`link-share-field-${field.id}`">
				<div class="keepiq-secret-reveal__field-text">
					<span class="keepiq-secret-reveal__field-label">{{
						field.label
					}}</span>
					<span
						class="keepiq-secret-reveal__field-value"
						:class="{
							'keepiq-secret-reveal__field-value--mono': field.secret,
						}"
						:data-testid="field.testid">
						{{
							field.secret && !revealed[field.id]
								? '••••••••••'
								: field.value
						}}
					</span>
				</div>
				<div class="keepiq-secret-reveal__field-actions">
					<NcButton
						v-if="field.secret"
						variant="tertiary"
						:aria-label="
							revealed[field.id]
								? t('keepiq', 'Hide')
								: t('keepiq', 'Show')
						"
						:title="
							revealed[field.id]
								? t('keepiq', 'Hide')
								: t('keepiq', 'Show')
						"
						:data-testid="`link-share-toggle-${field.id}`"
						@click="toggleReveal(field.id)">
						<template #icon>
							<EyeOff v-if="revealed[field.id]" :size="20" />
							<Eye v-else :size="20" />
						</template>
					</NcButton>
					<CopyButton :value="field.value" :label="t('keepiq', 'Copy')" />
				</div>
			</li>
		</ul>
		<NcButton
			v-if="!hidden"
			variant="secondary"
			class="keepiq-secret-reveal__hide"
			data-testid="secret-reveal-hide"
			@click="hideNow">
			{{ t('keepiq', 'Hide now') }}
		</NcButton>
		<label
			class="keepiq-secret-reveal__confirm"
			data-testid="secret-reveal-confirm">
			<input
				v-model="confirmed"
				type="checkbox"
				data-testid="secret-reveal-confirm-box" />
			<span>{{
				t(
					'keepiq',
					'I have saved it in a password vault, not in mail, chat or a document.',
				)
			}}</span>
		</label>
		<NcButton
			variant="primary"
			wide
			:disabled="!confirmed"
			class="keepiq-secret-reveal__saved"
			data-testid="link-share-saved"
			@click="onSaved">
			{{ t('keepiq', 'I have saved it') }}
		</NcButton>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcButton } from '@nextcloud/vue'
import Eye from 'vue-material-design-icons/Eye.vue'
import EyeOff from 'vue-material-design-icons/EyeOff.vue'
import CopyButton from './CopyButton.vue'

export default {
	name: 'SecretReveal',

	components: { CopyButton, Eye, EyeOff, NcButton },

	props: {
		/** The rows: `{id, label, value, secret, testid}`. */
		fields: { type: Array, required: true },
		/** Seconds the values stay shown (board: 60). */
		seconds: { type: Number, default: 60 },
		/** When the values were shown; defaults to the mount. */
		shownAt: { type: Date, default: null },
		/** Handover item type; `environment-login` adds the change-password advice. */
		itemType: { type: String, default: '' },
	},

	emits: ['saved', 'hidden'],

	/**
	 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.2
	 * @return {{t: (app: string, text: string) => string}} The translate helper for the template.
	 */
	setup() {
		return { t }
	},

	data() {
		return {
			revealed: {},
			remaining: this.seconds,
			hidden: false,
			confirmed: false,
			timer: null,
			startedAt: this.shownAt ?? new Date(),
		}
	},

	computed: {
		/**
		 * @return {string} The time left as m:ss.
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.2
		 */
		clock() {
			const left = Math.max(0, this.remaining)
			return `${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`
		},

		/**
		 * @return {string} When it was shown and how long it stays.
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.2
		 */
		timerLine() {
			return t('keepiq', 'Shown at {time}. It hides again in {clock}.', {
				time: this.startedAt.toLocaleTimeString([], {
					hour: '2-digit',
					minute: '2-digit',
					second: '2-digit',
				}),
				clock: this.clock,
			})
		},
	},

	mounted() {
		this.timer = setInterval(this.tick, 1000)
	},

	beforeUnmount() {
		this.stop()
	},

	methods: {
		/**
		 * One second passed; at zero the values hide.
		 *
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.2
		 */
		tick() {
			this.remaining -= 1
			if (this.remaining <= 0) {
				this.hideNow()
			}
		},

		/**
		 * Hide the values now and for good; the confirmation stays.
		 *
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.2
		 */
		hideNow() {
			this.stop()
			this.hidden = true
			this.revealed = {}
			this.$emit('hidden')
		},

		/**
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.2
		 */
		stop() {
			if (this.timer !== null) {
				clearInterval(this.timer)
				this.timer = null
			}
		},

		/**
		 * Toggle the mask of one field.
		 *
		 * @param {string} id The field row id.
		 * @spec exclude Local view state flip.
		 */
		toggleReveal(id) {
			this.revealed = { ...this.revealed, [id]: !this.revealed[id] }
		},

		/**
		 * The reader confirmed: stop the clock and tell the parent.
		 *
		 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.2
		 */
		onSaved() {
			if (!this.confirmed) {
				return
			}
			this.stop()
			this.revealed = {}
			this.$emit('saved')
		},
	},
}
</script>

<style scoped>
.keepiq-secret-reveal__timer {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	margin: 0 0 12px;
	color: var(--color-text-maxcontrast);
}

.keepiq-secret-reveal__clock {
	flex-shrink: 0;
	font-family: var(--font-face-mono, monospace);
	font-weight: 600;
	color: var(--color-main-text);
}

.keepiq-secret-reveal__hidden {
	margin: 0 0 12px;
	color: var(--color-text-maxcontrast);
}

.keepiq-secret-reveal__advice {
	margin: 0 0 var(--default-grid-baseline, 4px);
	color: var(--color-text-maxcontrast);
}

.keepiq-secret-reveal__fields {
	list-style: none;
	margin: 0;
	padding: 0;
}

.keepiq-secret-reveal__field {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 8px;
	padding: 8px 0;
	border-bottom: 1px solid var(--color-border);
}

.keepiq-secret-reveal__field:last-child {
	border-bottom: none;
}

.keepiq-secret-reveal__field-text {
	min-width: 0;
}

.keepiq-secret-reveal__field-label {
	display: block;
	font-size: 12px;
	color: var(--color-text-maxcontrast);
}

.keepiq-secret-reveal__field-value {
	display: block;
	overflow-wrap: anywhere;
	color: var(--color-main-text);
}

.keepiq-secret-reveal__field-value--mono {
	font-family: var(--font-face-mono, monospace);
	font-size: 13px;
}

.keepiq-secret-reveal__field-actions {
	display: flex;
	flex-shrink: 0;
	align-items: center;
}

.keepiq-secret-reveal__hide {
	margin-top: 8px;
}

.keepiq-secret-reveal__confirm {
	display: flex;
	align-items: flex-start;
	gap: 8px;
	margin: 16px 0 12px;
}

.keepiq-secret-reveal__confirm input {
	margin-top: 3px;
}

/* Phone (CnKqLinkRevealPhone, 720px): label above value and actions. */
@media (max-width: 720px) {
	.keepiq-secret-reveal__field {
		flex-direction: column;
		align-items: stretch;
	}
}
</style>
