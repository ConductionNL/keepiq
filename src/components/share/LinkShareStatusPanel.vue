<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  "Delen": what became of each link share of an item (board
  conduction/CnKqShareSent). Per share the recipient, the status chain
  sent / opened / shown / confirmed, the end state, the sender's actions
  and the share's log. Never a value, never the passphrase.

  @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
-->
<template>
	<section class="keepiq-link-status" data-testid="link-share-status">
		<p v-if="loading" class="keepiq-link-status__muted">
			{{ t('keepiq', 'Loading…') }}
		</p>

		<p
			v-else-if="shares.length === 0"
			class="keepiq-link-status__muted"
			data-testid="link-share-status-empty">
			{{ t('keepiq', 'No active link shares.') }}
		</p>

		<article
			v-for="share in shares"
			:key="share.id"
			class="keepiq-link-status__card"
			data-testid="link-share-status-card">
			<header class="keepiq-link-status__head">
				<strong>
					{{ t('keepiq', 'Link')
					}}<template v-if="share.recipientName">
						· {{ share.recipientName }}</template
					>
				</strong>
				<span
					class="keepiq-link-status__state"
					:class="`keepiq-link-status__state--${share.state}`"
					data-testid="link-share-status-state">
					{{ stateLabel(share) }}
				</span>
			</header>

			<ol class="keepiq-link-status__chain">
				<li
					v-for="step in chain(share)"
					:key="step.key"
					class="keepiq-link-status__step"
					:class="{ 'keepiq-link-status__step--done': step.at !== null }"
					:data-testid="`link-share-step-${step.key}`">
					<span class="keepiq-link-status__step-label">{{
						step.label
					}}</span>
					<span class="keepiq-link-status__muted">{{
						step.at ? formatDate(step.at) : t('keepiq', 'Pending')
					}}</span>
				</li>
			</ol>

			<div v-if="share.state === 'open'" class="keepiq-link-status__actions">
				<NcButton
					variant="secondary"
					:disabled="busy"
					data-testid="link-share-remind"
					@click="act(share, 'remind')">
					{{ t('keepiq', 'Remind') }}
				</NcButton>
				<NcButton
					variant="tertiary"
					:disabled="busy"
					data-testid="link-share-resend"
					@click="act(share, 'resend')">
					{{ t('keepiq', 'Send again') }}
				</NcButton>
				<NcButton
					v-if="share.passphraseDelivery === 'phone'"
					variant="tertiary"
					:disabled="busy"
					data-testid="link-share-read-out"
					@click="act(share, 'passphrase-read-out')">
					{{ t('keepiq', 'Passphrase read out by phone') }}
				</NcButton>
				<NcButton
					variant="error"
					:disabled="busy"
					data-testid="link-share-revoke"
					@click="revoke(share)">
					{{ t('keepiq', 'Revoke') }}
				</NcButton>
			</div>

			<details
				v-if="share.log && share.log.length > 0"
				class="keepiq-link-status__log">
				<summary>{{ t('keepiq', 'Activity') }}</summary>
				<ul>
					<li
						v-for="(entry, index) in share.log"
						:key="index"
						data-testid="link-share-log-entry">
						{{ logLabel(entry.type) }}
						<span class="keepiq-link-status__muted">{{
							formatDate(entry.at)
						}}</span>
					</li>
				</ul>
			</details>
		</article>

		<!-- What keepiq records about a link share and what it cannot see
		     (board CnKqShareSent); true of every share, so shown once. -->
		<details
			v-if="!loading && shares.length > 0"
			class="keepiq-link-status__seen"
			data-testid="link-share-status-seen">
			<summary>{{ t('keepiq', 'What we see and do not see') }}</summary>
			<ul>
				<li>
					{{
						t(
							'keepiq',
							'We see that the mail was sent and that the link was opened, shown and confirmed, and when.',
						)
					}}
				</li>
				<li>
					{{ t('keepiq', 'We see a wrong passphrase, and how often.') }}
				</li>
				<li>
					{{
						t(
							'keepiq',
							'We do not see the passphrase after sending, or where the recipient keeps the secret.',
						)
					}}
				</li>
				<li>
					{{
						t(
							'keepiq',
							'Once shown, the secret is no longer in the link. Needed again? Send a new link.',
						)
					}}
				</li>
			</ul>
		</details>

		<p
			v-if="message"
			role="status"
			class="keepiq-link-status__muted"
			data-testid="link-share-status-message">
			{{ message }}
		</p>
	</section>
</template>

<script>
import { NcButton } from '@nextcloud/vue'
import { useLinkShareStore } from '../../store/modules/linkShare.js'
import { auditEventLabel } from '../../utils/auditEventLabels.js'

export default {
	name: 'LinkShareStatusPanel',
	components: { NcButton },
	props: {
		secretId: {
			type: String,
			required: true,
		},
	},

	data() {
		return {
			shares: [],
			loading: false,
			busy: false,
			message: '',
		}
	},

	watch: {
		/**
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
		 */
		secretId() {
			this.load()
		},
	},

	/**
	 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
	 */
	created() {
		this.load()
	},

	methods: {
		/**
		 * Load the statuses; a refusal shows an empty list, never another item's shares.
		 *
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
		 */
		async load() {
			if (!this.secretId) {
				return
			}

			this.loading = true
			try {
				this.shares = await useLinkShareStore().fetchLinkShareStatuses(
					this.secretId,
				)
			} catch {
				this.shares = []
			} finally {
				this.loading = false
			}
		},

		/**
		 * The four steps of a share, in order.
		 *
		 * @param {object} share The share status
		 * @return {Array<{key: string, label: string, at: string|null}>} The steps
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
		 */
		chain(share) {
			const steps = share.steps || {}
			return [
				{
					key: 'verstuurd',
					label: t('keepiq', 'Sent'),
					at: steps.verstuurd ?? null,
				},
				{
					key: 'geopend',
					label: t('keepiq', 'Opened'),
					at: steps.geopend ?? null,
				},
				{
					key: 'getoond',
					label: t('keepiq', 'Shown'),
					at: steps.getoond ?? null,
				},
				{
					key: 'bevestigd',
					label: t('keepiq', 'Confirmed'),
					at: steps.bevestigd ?? null,
				},
			]
		},

		/**
		 * The share's state: the end states by name, a live share by the last step it reached.
		 *
		 * @param {object} share The share status
		 * @return {string} Its label
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
		 */
		stateLabel(share) {
			const ended = {
				afgerond: t('keepiq', 'Shown'),
				verlopen: t('keepiq', 'Expired'),
				ingetrokken: t('keepiq', 'Revoked'),
			}
			if (ended[share.state]) {
				return ended[share.state]
			}

			const reached = this.chain(share).filter((step) => step.at !== null)
			return reached.length > 0
				? reached[reached.length - 1].label
				: t('keepiq', 'Sent')
		},

		/**
		 * @param {string} type The audit event type
		 * @return {string} What happened, in words: the same labels as the item's activity
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
		 */
		logLabel(type) {
			return auditEventLabel(type)
		},

		/**
		 * @param {string|null} iso An ISO date
		 * @return {string} The date in the reader's locale
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
		 */
		formatDate(iso) {
			return iso ? new Date(iso).toLocaleString() : ''
		},

		/**
		 * Run a sender action, then reload.
		 *
		 * @param {object} share The share
		 * @param {string} action `remind`, `resend` or `passphrase-read-out`
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
		 */
		async act(share, action) {
			this.busy = true
			try {
				const answer = await useLinkShareStore().linkShareAction(
					share.id,
					action,
				)
				if (answer.mailSent === false) {
					this.message = t('keepiq', 'The mail could not be sent.')
				} else if (answer.recorded === true) {
					this.message = auditEventLabel('link_share.passphrase_read_out')
				} else {
					this.message = t('keepiq', 'Sent')
				}

				await this.load()
			} catch {
				this.message = t('keepiq', 'Try again')
			} finally {
				this.busy = false
			}
		},

		/**
		 * Revoke through the existing link share delete, then reload.
		 *
		 * @param {object} share The share
		 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
		 */
		async revoke(share) {
			this.busy = true
			try {
				await useLinkShareStore().deleteLinkShare(share.id)
				this.message = t('keepiq', 'Revoked')
				await this.load()
			} catch {
				this.message = t('keepiq', 'Try again')
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.keepiq-link-status__seen {
	margin-top: 8px;
	color: var(--color-text-maxcontrast);
}

.keepiq-link-status__seen ul {
	margin: 4px 0 0 16px;
	list-style: disc;
}

.keepiq-link-status__card {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: 12px;
	margin-bottom: 12px;
}

.keepiq-link-status__head {
	display: flex;
	justify-content: space-between;
	align-items: baseline;
	gap: 8px;
}

.keepiq-link-status__state {
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}

.keepiq-link-status__state--open {
	color: var(--color-primary-element);
}

.keepiq-link-status__state--ingetrokken,
.keepiq-link-status__state--verlopen {
	color: var(--color-error-text);
}

.keepiq-link-status__chain {
	list-style: none;
	padding: 0;
	margin: 12px 0;
	display: grid;
	grid-template-columns: repeat(4, 1fr);
	gap: 8px;
}

.keepiq-link-status__step {
	display: flex;
	flex-direction: column;
	border-top: 3px solid var(--color-border-dark);
	padding-top: 4px;
}

.keepiq-link-status__step--done {
	border-top-color: var(--color-success);
}

.keepiq-link-status__step-label {
	font-weight: bold;
}

.keepiq-link-status__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.keepiq-link-status__muted {
	color: var(--color-text-maxcontrast);
}

.keepiq-link-status__log ul {
	list-style: none;
	padding: 0;
}
</style>
