<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  A client's rotation request (board conduction/CnKqRotationRequest): the
  request with its reason, urgency, note and the deadline from the client's
  agreement (or none, never an invented one), the three recorded approval
  steps, decline with a reason the client reads, and the item's timeline,
  the same lines the client reads in the portal.

  @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
  @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-gets-a-deadline-from-the-clients-agreement-or-none-req-crr-003
-->
<template>
	<div class="kq-rotation" data-testid="rotation-view">
		<p class="kq-rotation__crumbs">
			<a href="#" data-testid="rotation-back" @click.prevent="toList">{{
				t('keepiq', 'Client handovers')
			}}</a>
			<span v-if="request"> / {{ request.reference }}</span>
		</p>

		<NcLoadingIcon v-if="loading" :size="32" />

		<NcNoteCard
			v-else-if="loadError"
			type="error"
			data-testid="rotation-load-error">
			{{ loadError }}
		</NcNoteCard>

		<template v-else-if="request">
			<header class="kq-rotation__header">
				<div>
					<p class="kq-rotation__eyebrow">
						{{ t('keepiq', 'Rotation request') }} ·
						{{ request.clientOrganisationName }}
					</p>
					<h2 class="kq-rotation__title">
						{{ request.label }}
					</h2>
					<p class="kq-rotation__muted">
						<CnStatusBadge
							:label="requestStateLabel(request.state)"
							:variant="running ? 'warning' : 'default'"
							size="small" />
						<CnStatusBadge
							v-if="request.incident"
							:label="t('keepiq', 'Incident')"
							variant="error"
							size="small" />
						{{
							t('keepiq', 'since {when}', {
								when: when(request.createdAt),
							})
						}}
						· {{ typeLabel(request.item?.type) }} ·
						{{ request.environmentLabel }}
					</p>
				</div>
			</header>

			<NcNoteCard v-if="actionError" type="error" data-testid="rotation-error">
				{{ actionError }}
			</NcNoteCard>

			<NcNoteCard
				v-if="request.state === 'declined'"
				type="info"
				data-testid="rotation-declined">
				{{
					t('keepiq', 'Declined: {reason}', {
						reason: request.declineReason || '',
					})
				}}
			</NcNoteCard>

			<div class="kq-rotation__grid">
				<div class="kq-rotation__main">
					<section
						class="kq-rotation__card"
						data-testid="rotation-request">
						<h3>{{ t('keepiq', 'The request') }}</h3>
						<dl class="kq-rotation__facts">
							<dt>{{ t('keepiq', 'Reference') }}</dt>
							<dd data-testid="rotation-reference">
								{{ request.reference }}
							</dd>
							<dt>{{ t('keepiq', 'Client') }}</dt>
							<dd>{{ request.clientOrganisationName }}</dd>
							<dt>{{ t('keepiq', 'Requested by') }}</dt>
							<dd>{{ request.requestedByName }}</dd>
							<dt>{{ t('keepiq', 'Reason') }}</dt>
							<dd>{{ reasonLabel(request.reason) }}</dd>
							<dt>{{ t('keepiq', 'Urgency') }}</dt>
							<dd>{{ urgencyLabel(request.urgency) }}</dd>
						</dl>
						<blockquote
							v-if="request.note"
							class="kq-rotation__note"
							data-testid="rotation-note">
							{{ request.note }}
						</blockquote>
						<p class="kq-rotation__muted">
							{{
								t(
									'keepiq',
									'Through the portal · {when} · notified: {names}',
									{
										when: when(request.createdAt),
										names: notifyNames || '-',
									},
								)
							}}
						</p>
					</section>

					<section
						v-if="running"
						class="kq-rotation__card"
						data-testid="rotation-steps">
						<h3>{{ t('keepiq', 'Approve in three steps') }}</h3>

						<div
							v-if="
								request.canSkipSteps
								&& !stepsSkipped
								&& !request.stepVaultAt
							"
							class="kq-rotation__skip">
							<p class="kq-rotation__muted">
								{{
									t(
										'keepiq',
										'This item expired before anyone saw it, so the old value was never shown. You can skip steps 1 and 2 and send it again.',
									)
								}}
							</p>
							<NcButton
								variant="secondary"
								:disabled="busy"
								data-testid="rotation-skip"
								@click="step('skip')">
								{{ t('keepiq', 'Skip steps 1 and 2') }}
							</NcButton>
						</div>

						<ol class="kq-rotation__steps">
							<li
								:class="{ 'kq-rotation__step--done': vaultDone }"
								data-testid="rotation-step-vault">
								<strong>{{
									t('keepiq', '1. New version in the vault')
								}}</strong>
								<p class="kq-rotation__muted">
									{{
										t(
											'keepiq',
											'Write a new value in the vault, for example with the generator. The previous version stays readable until step 3.',
										)
									}}
								</p>
								<p v-if="stepsSkipped" class="kq-rotation__muted">
									{{ t('keepiq', 'Skipped') }}
								</p>
								<p
									v-else-if="request.stepVaultAt"
									class="kq-rotation__muted">
									{{
										t('keepiq', 'Done {when}', {
											when: when(request.stepVaultAt),
										})
									}}
								</p>
								<div v-else class="kq-rotation__actions">
									<NcButton
										v-if="request.secret"
										variant="tertiary"
										data-testid="rotation-open-vault"
										@click="openSecret">
										{{ t('keepiq', 'Open in the vault') }}
									</NcButton>
									<NcButton
										variant="primary"
										:disabled="busy"
										data-testid="rotation-vault"
										@click="step('vault')">
										{{ t('keepiq', 'Mark step 1 as done') }}
									</NcButton>
								</div>
							</li>

							<li
								:class="{ 'kq-rotation__step--done': targetDone }"
								data-testid="rotation-step-target">
								<strong>{{
									t('keepiq', '2. Replace it on the target system')
								}}</strong>
								<p class="kq-rotation__muted">
									{{
										t(
											'keepiq',
											'Put the new value on the system that uses it and test it once.',
										)
									}}
								</p>
								<p v-if="stepsSkipped" class="kq-rotation__muted">
									{{ t('keepiq', 'Skipped') }}
								</p>
								<p
									v-else-if="request.stepTargetAt"
									class="kq-rotation__muted">
									{{
										t('keepiq', 'Done {when}', {
											when: when(request.stepTargetAt),
										})
									}}
								</p>
								<template v-else>
									<label class="kq-rotation__check">
										<input
											v-model="statement"
											type="checkbox"
											:disabled="!vaultDone"
											data-testid="rotation-statement" />
										{{
											t(
												'keepiq',
												'The old value no longer works and the new one was tested',
											)
										}}
									</label>
									<NcButton
										variant="primary"
										:disabled="busy || !vaultDone || !statement"
										data-testid="rotation-target"
										@click="step('target')">
										{{ t('keepiq', 'Mark step 2 as done') }}
									</NcButton>
								</template>
							</li>

							<li data-testid="rotation-step-handover">
								<strong>{{
									t('keepiq', '3. Hand over through the portal')
								}}</strong>
								<p class="kq-rotation__muted">
									{{
										t(
											'keepiq',
											'The notified administrators get the new value as a new item. This request closes once one of them confirms.',
										)
									}}
								</p>
								<label class="kq-rotation__label">
									{{ t('keepiq', 'Message to the client') }}
									<textarea
										v-model="message"
										rows="3"
										maxlength="2000"
										data-testid="rotation-message" />
									<span class="kq-rotation__muted">
										{{
											t(
												'keepiq',
												'Goes into the note of the new item. Never the secret itself.',
											)
										}}
									</span>
								</label>
								<NcButton
									variant="primary"
									:disabled="!readyForHandover"
									data-testid="rotation-handover"
									@click="continueToHandover">
									{{ t('keepiq', 'Continue with step 3') }}
								</NcButton>
							</li>
						</ol>
					</section>

					<section
						v-if="running"
						class="kq-rotation__card"
						data-testid="rotation-decline">
						<h3>{{ t('keepiq', 'Decline') }}</h3>
						<p class="kq-rotation__muted">
							{{
								t(
									'keepiq',
									'Only with a reason the client reads, for example when the secret is not ours. The request stays in the log.',
								)
							}}
						</p>
						<textarea
							v-model="declineReason"
							rows="3"
							maxlength="1000"
							:aria-label="t('keepiq', 'Reason')"
							data-testid="rotation-decline-reason" />
						<NcButton
							variant="error"
							:disabled="busy || declineReason.trim() === ''"
							data-testid="rotation-decline-submit"
							@click="decline">
							{{ t('keepiq', 'Decline') }}
						</NcButton>
					</section>
				</div>

				<aside class="kq-rotation__aside">
					<section
						class="kq-rotation__card kq-rotation__card--tint"
						data-testid="rotation-agreement">
						<h3>{{ t('keepiq', 'Agreement') }}</h3>
						<p v-if="request.deadlineAt">
							{{
								request.agreementLabel
									? t('keepiq', '{agreement}: handle by {when}.', {
											agreement: request.agreementLabel,
											when: when(request.deadlineAt),
										})
									: t('keepiq', 'Handle by {when}.', {
											when: when(request.deadlineAt),
										})
							}}
							<span v-if="left">{{
								t('keepiq', '{duration} left.', { duration: left })
							}}</span>
							<span v-else-if="running">{{
								t('keepiq', 'The deadline has passed.')
							}}</span>
						</p>
						<p v-else data-testid="rotation-no-deadline">
							{{
								t(
									'keepiq',
									'No agreement answered for this client. The request has no deadline.',
								)
							}}
						</p>
					</section>

					<section
						class="kq-rotation__card"
						data-testid="rotation-timeline">
						<h3>{{ t('keepiq', 'Timeline of this secret') }}</h3>
						<ol class="kq-rotation__timeline">
							<li
								v-for="(line, index) in request.timeline ?? []"
								:key="index">
								<span>{{ line.text }}</span>
								<span class="kq-rotation__muted">{{
									when(line.at)
								}}</span>
							</li>
						</ol>
					</section>
				</aside>
			</div>
		</template>
	</div>
</template>

<script>
import { CnStatusBadge } from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import { errorMessage, handoverApi } from '../../handover/api.js'
import {
	reasonLabel,
	remaining,
	requestStateLabel,
	typeLabel,
	urgencyLabel,
	when,
} from '../../handover/format.js'

export default {
	name: 'RotationRequestView',

	components: {
		CnStatusBadge,
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
	},

	props: {
		/** The request id, from the route. */
		id: {
			type: String,
			default: '',
		},
	},

	data() {
		return {
			loading: true,
			loadError: '',
			request: null,
			busy: false,
			actionError: '',
			statement: false,
			message: '',
			declineReason: '',
		}
	},

	computed: {
		/**
		 * @spec exclude Route passthrough.
		 */
		requestId() {
			return this.id || this.$route?.params?.id || ''
		},

		/**
		 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
		 */
		running() {
			return ['open', 'in_progress'].includes(this.request?.state)
		},

		/**
		 * @spec exclude Presentation-only.
		 */
		stepsSkipped() {
			return this.request?.stepsSkipped === true
		},

		/**
		 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
		 */
		vaultDone() {
			return this.stepsSkipped || Boolean(this.request?.stepVaultAt)
		},

		/**
		 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
		 */
		targetDone() {
			return this.stepsSkipped || Boolean(this.request?.stepTargetAt)
		},

		/**
		 * Steps 1 and 2 are done or skipped.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
		 */
		readyForHandover() {
			return (
				this.running
				&& this.vaultDone
				&& this.targetDone
				&& Boolean(this.request?.secret?.id)
			)
		},

		/**
		 * @spec exclude Presentation-only.
		 */
		notifyNames() {
			return (this.request?.notify ?? [])
				.map((person) => person.name)
				.join(', ')
		},

		/**
		 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-gets-a-deadline-from-the-clients-agreement-or-none-req-crr-003
		 */
		left() {
			return remaining(this.request?.deadlineAt)
		},
	},

	/**
	 * Load the request.
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	async created() {
		try {
			this.request = await handoverApi.rotationRequest(this.requestId)
		} catch (e) {
			this.loadError = errorMessage(
				e,
				t('keepiq', 'The rotation request could not be loaded.'),
			)
		} finally {
			this.loading = false
		}
	},

	methods: {
		t,
		when,
		typeLabel,
		reasonLabel,
		urgencyLabel,
		requestStateLabel,

		/**
		 * Record a step: vault, target or skip. A refusal shows the server's
		 * reason, such as the vault still holding the old version.
		 *
		 * @param {'vault'|'target'|'skip'} name The step.
		 * @return {Promise<void>}
		 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
		 */
		async step(name) {
			this.busy = true
			this.actionError = ''
			try {
				const summary = await handoverApi.rotationStep(this.requestId, name)
				this.request = { ...this.request, ...summary }
			} catch (e) {
				this.actionError = errorMessage(
					e,
					t('keepiq', 'This step could not be recorded.'),
				)
			} finally {
				this.busy = false
			}
		},

		/**
		 * Decline with the reason the client reads.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
		 */
		async decline() {
			const reason = this.declineReason.trim()
			if (reason === '') {
				return
			}
			this.busy = true
			this.actionError = ''
			try {
				const summary = await handoverApi.rotationStep(
					this.requestId,
					'decline',
					{ reason },
				)
				this.request = { ...this.request, ...summary }
				this.declineReason = ''
			} catch (e) {
				this.actionError = errorMessage(
					e,
					t('keepiq', 'The request could not be declined.'),
				)
			} finally {
				this.busy = false
			}
		},

		/**
		 * Open the handover form for the follow-up, prefilled from this request.
		 *
		 * @return {void}
		 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
		 */
		continueToHandover() {
			if (!this.readyForHandover) {
				return
			}
			const query = { rotationRequestId: this.requestId }
			if (this.message.trim() !== '') {
				query.note = this.message.trim()
			}
			this.$router?.push({ name: 'HandoverNew', query })
		},

		/**
		 * Open the secret in the vault.
		 *
		 * @return {void}
		 * @spec exclude Navigation only.
		 */
		openSecret() {
			this.$router?.push({
				name: 'SecretList',
				params: { id: this.request.secret.id },
			})
		},

		/**
		 * Back to the list of handovers.
		 *
		 * @return {void}
		 * @spec exclude Navigation only.
		 */
		toList() {
			this.$router?.push({ name: 'Handovers' })
		},
	},
}
</script>

<style scoped lang="scss">
.kq-rotation {
	padding: 20px;
	max-width: 1200px;

	&__crumbs {
		margin: 0 0 8px;
		color: var(--color-text-maxcontrast);
	}

	&__eyebrow {
		margin: 0;
		font-size: 0.85em;
		text-transform: uppercase;
		letter-spacing: 0.08em;
		color: var(--color-text-maxcontrast);
	}

	&__title {
		margin: 4px 0;
	}

	&__muted {
		color: var(--color-text-maxcontrast);
		margin: 4px 0;
	}

	&__grid {
		display: grid;
		grid-template-columns: minmax(0, 1fr) 320px;
		gap: 20px;
		margin-top: 16px;

		@media (max-width: 1024px) {
			grid-template-columns: minmax(0, 1fr);
		}
	}

	&__card {
		padding: 16px 20px;
		margin-bottom: 16px;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);

		&--tint {
			background: var(--color-background-hover);
		}

		h3 {
			margin-top: 0;
		}

		textarea {
			width: 100%;
		}
	}

	&__facts {
		display: grid;
		grid-template-columns: max-content 1fr;
		gap: 6px 16px;

		dt {
			color: var(--color-text-maxcontrast);
		}

		dd {
			margin: 0;
		}
	}

	&__note {
		margin: 12px 0;
		padding: 10px 14px;
		border-inline-start: 4px solid var(--color-border-dark);
		background: var(--color-background-hover);
		white-space: pre-wrap;
	}

	&__steps {
		list-style: none;
		padding: 0;

		li {
			padding: 12px 0;
			border-bottom: 1px solid var(--color-border);
		}
	}

	&__step--done strong {
		color: var(--color-success-text);
	}

	&__actions {
		display: flex;
		gap: 8px;
	}

	&__check {
		display: flex;
		gap: 10px;
		align-items: flex-start;
		margin: 8px 0;
	}

	&__label {
		display: flex;
		flex-direction: column;
		gap: 6px;
		margin: 8px 0;
	}

	&__skip {
		margin-bottom: 8px;
	}

	&__timeline {
		padding-inline-start: 18px;

		li {
			margin: 8px 0;
			display: flex;
			flex-direction: column;
		}
	}
}
</style>
