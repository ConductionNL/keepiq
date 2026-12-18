<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Admin section "Client handovers": who may hand over (staff groups), the
  portal trust a reveal needs (substantial or high, never lower), the
  release gate of handover-hardening with evidence per item, the recorded
  acceptance, and the switch. The switch refuses while an item has no
  evidence or the acceptance is missing, and then names the open items;
  switching off is always possible.

  @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
-->
<template>
	<CnSettingsSection
		:name="t('keepiq', 'Client handovers')"
		:description="
			t(
				'keepiq',
				'Hand credentials to client administrators through the client portal. Off until every gate item has evidence and the gate is accepted.',
			)
		">
		<div class="kq-gate" data-testid="handover-gate">
			<NcLoadingIcon v-if="loading" :size="24" />
			<NcNoteCard v-if="error" type="error" data-testid="handover-gate-error">
				{{ error }}
				<ul
					v-if="refusedItems.length"
					data-testid="handover-gate-open-items">
					<li v-for="item in refusedItems" :key="item">
						{{ itemLabel(item) }}
					</li>
				</ul>
			</NcNoteCard>

			<template v-if="gate">
				<div class="kq-gate__switch" data-testid="handover-gate-switch">
					<p>
						<strong>
							{{
								gate.enabled
									? t('keepiq', 'Client handovers are on.')
									: t('keepiq', 'Client handovers are off.')
							}}
						</strong>
					</p>
					<NcButton
						v-if="gate.enabled"
						variant="secondary"
						:disabled="busy"
						data-testid="handover-gate-disable"
						@click="run(() => gateApi.disable())">
						{{ t('keepiq', 'Switch off') }}
					</NcButton>
					<NcButton
						v-else
						variant="primary"
						:disabled="busy"
						data-testid="handover-gate-enable"
						@click="enable">
						{{ t('keepiq', 'Switch on') }}
					</NcButton>
				</div>
				<p
					v-if="!gate.enabled && gate.openItems.length"
					class="kq-gate__muted">
					{{
						t('keepiq', 'Gate items still open: {count}.', {
							count: gate.openItems.length,
						})
					}}
				</p>

				<h3>{{ t('keepiq', 'Who may hand over') }}</h3>
				<div class="kq-gate__row">
					<label class="kq-gate__label">
						{{ t('keepiq', 'Handover staff groups') }}
						<input
							v-model="staffGroups"
							type="text"
							:placeholder="
								t('keepiq', 'Group ids, separated by commas')
							"
							data-testid="handover-gate-groups" />
						<span class="kq-gate__muted">{{
							t('keepiq', 'Empty means nobody may hand over.')
						}}</span>
					</label>
					<label class="kq-gate__label">
						{{
							t(
								'keepiq',
								'Portal trust needed to show, confirm or request rotation',
							)
						}}
						<select v-model="minTrust" data-testid="handover-gate-trust">
							<option value="substantial">
								{{
									t(
										'keepiq',
										'Substantial (a second step at sign-in)',
									)
								}}
							</option>
							<option value="high">
								{{ t('keepiq', 'High') }}
							</option>
						</select>
					</label>
				</div>
				<NcButton
					variant="secondary"
					:disabled="busy"
					data-testid="handover-gate-save"
					@click="save">
					{{ t('keepiq', 'Save') }}
				</NcButton>

				<h3>{{ t('keepiq', 'Release gate') }}</h3>
				<table class="kq-gate__table" data-testid="handover-gate-items">
					<thead>
						<tr>
							<th scope="col">
								{{ t('keepiq', 'Gate item') }}
							</th>
							<th scope="col">
								{{ t('keepiq', 'Evidence') }}
							</th>
							<th scope="col" />
						</tr>
					</thead>
					<tbody>
						<tr
							v-for="item in gate.items"
							:key="item.id"
							:data-testid="'handover-gate-item-' + item.id">
							<td>{{ itemLabel(item.id) }}</td>
							<td v-if="item.evidence">
								<a
									:href="item.evidence.link"
									target="_blank"
									rel="noopener noreferrer"
									>{{ item.evidence.link }}</a
								>
								<span
									v-if="item.evidence.note"
									class="kq-gate__muted"
									>{{ item.evidence.note }}</span
								>
								<span class="kq-gate__muted">
									{{
										t('keepiq', 'Recorded by {who} on {when}', {
											who: item.evidence.recordedBy,
											when: when(item.evidence.recordedAt),
										})
									}}
								</span>
							</td>
							<td
								v-else-if="editing === item.id"
								class="kq-gate__edit">
								<input
									v-model="evidenceLink"
									type="url"
									:aria-label="t('keepiq', 'Link to the evidence')"
									:placeholder="
										t('keepiq', 'Link to the evidence')
									"
									:data-testid="'handover-gate-link-' + item.id" />
								<input
									v-model="evidenceNote"
									type="text"
									:aria-label="
										t(
											'keepiq',
											'What it shows, or how a finding was accepted',
										)
									"
									:placeholder="
										t(
											'keepiq',
											'What it shows, or how a finding was accepted',
										)
									"
									:data-testid="'handover-gate-note-' + item.id" />
							</td>
							<td v-else class="kq-gate__open">
								{{ t('keepiq', 'No evidence yet') }}
							</td>
							<td class="kq-gate__actions">
								<NcButton
									v-if="item.evidence"
									variant="tertiary"
									:disabled="busy"
									:data-testid="'handover-gate-clear-' + item.id"
									@click="
										run(() => gateApi.clearEvidence(item.id))
									">
									{{ t('keepiq', 'Clear') }}
								</NcButton>
								<template v-else-if="editing === item.id">
									<NcButton
										variant="primary"
										:disabled="
											busy || evidenceLink.trim() === ''
										"
										:data-testid="
											'handover-gate-record-' + item.id
										"
										@click="recordEvidence(item.id)">
										{{ t('keepiq', 'Record') }}
									</NcButton>
									<NcButton
										variant="tertiary"
										@click="editing = ''">
										{{ t('keepiq', 'Cancel') }}
									</NcButton>
								</template>
								<NcButton
									v-else
									variant="tertiary"
									:data-testid="'handover-gate-add-' + item.id"
									@click="startEvidence(item.id)">
									{{ t('keepiq', 'Add evidence') }}
								</NcButton>
							</td>
						</tr>
					</tbody>
				</table>

				<h3>{{ t('keepiq', 'Acceptance of the gate') }}</h3>
				<div v-if="gate.acceptance" data-testid="handover-gate-acceptance">
					<p>
						{{
							t(
								'keepiq',
								'Accepted by {who}, recorded by {recorder} on {when}.',
								{
									who: gate.acceptance.acceptedBy,
									recorder: gate.acceptance.recordedBy,
									when: when(gate.acceptance.recordedAt),
								},
							)
						}}
					</p>
					<blockquote class="kq-gate__statement">
						{{ gate.acceptance.statement }}
					</blockquote>
				</div>
				<div
					v-else
					class="kq-gate__row"
					data-testid="handover-gate-acceptance-form">
					<label class="kq-gate__label">
						{{ t('keepiq', 'Accepted by') }}
						<input
							v-model="acceptedBy"
							type="text"
							maxlength="255"
							data-testid="handover-gate-accepted-by" />
					</label>
					<label class="kq-gate__label">
						{{
							t(
								'keepiq',
								'Statement, including any accepted finding and its reason',
							)
						}}
						<textarea
							v-model="statement"
							rows="3"
							maxlength="2000"
							data-testid="handover-gate-statement" />
					</label>
					<NcButton
						variant="secondary"
						:disabled="busy || acceptedBy.trim() === ''"
						data-testid="handover-gate-accept"
						@click="recordAcceptance">
						{{ t('keepiq', 'Record acceptance') }}
					</NcButton>
				</div>
			</template>
		</div>
	</CnSettingsSection>
</template>

<script>
import { CnSettingsSection } from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import { errorMessage, gateApi } from '../../handover/api.js'
import { when } from '../../handover/format.js'

export default {
	name: 'HandoverGateSection',

	components: {
		CnSettingsSection,
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
	},

	data() {
		return {
			gateApi,
			loading: true,
			busy: false,
			error: '',
			refusedItems: [],
			gate: null,
			staffGroups: '',
			minTrust: 'substantial',
			editing: '',
			evidenceLink: '',
			evidenceNote: '',
			acceptedBy: '',
			statement: '',
		}
	},

	/**
	 * Load the gate.
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	async created() {
		await this.run(() => gateApi.get())
		this.loading = false
	},

	methods: {
		t,
		when,

		/**
		 * Take a gate answer into the form.
		 *
		 * @param {object} gate The gate.
		 * @return {void}
		 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
		 */
		apply(gate) {
			this.gate = {
				items: [],
				openItems: [],
				acceptance: null,
				staffGroups: [],
				...gate,
			}
			this.staffGroups = (this.gate.staffGroups ?? []).join(', ')
			this.minTrust = this.gate.minTrust === 'high' ? 'high' : 'substantial'
		},

		/**
		 * Run a call that answers the gate, and show its refusal.
		 *
		 * @param {function(): Promise<object>} call The call.
		 * @return {Promise<boolean>} Whether it succeeded.
		 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
		 */
		async run(call) {
			this.busy = true
			this.error = ''
			this.refusedItems = []
			try {
				this.apply(await call())
				return true
			} catch (e) {
				this.error = errorMessage(
					e,
					t('keepiq', 'The client handover settings could not be saved.'),
				)
				return false
			} finally {
				this.busy = false
			}
		},

		/**
		 * Switch on; a refusal names the open gate items.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
		 */
		async enable() {
			this.busy = true
			this.error = ''
			this.refusedItems = []
			try {
				this.apply(await gateApi.enable())
			} catch (e) {
				const open = e?.response?.data?.openItems
				this.refusedItems = Array.isArray(open) ? open : []
				this.error = errorMessage(
					e,
					t('keepiq', 'Client handovers could not be switched on.'),
				)
				if (this.gate && this.refusedItems.length) {
					this.gate.openItems = this.refusedItems
				}
			} finally {
				this.busy = false
			}
		},

		/**
		 * Save the staff groups and the trust floor.
		 *
		 * @return {Promise<boolean>}
		 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
		 */
		save() {
			const staffGroups = this.staffGroups
				.split(',')
				.map((group) => group.trim())
				.filter(Boolean)
			return this.run(() =>
				gateApi.save({ staffGroups, minTrust: this.minTrust }),
			)
		},

		/**
		 * Open the evidence fields of a gate item.
		 *
		 * @param {string} item The gate item id.
		 * @return {void}
		 * @spec exclude Form state only.
		 */
		startEvidence(item) {
			this.editing = item
			this.evidenceLink = ''
			this.evidenceNote = ''
		},

		/**
		 * Record evidence for a gate item.
		 *
		 * @param {string} item The gate item id.
		 * @return {Promise<void>}
		 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
		 */
		async recordEvidence(item) {
			const ok = await this.run(() =>
				gateApi.recordEvidence({
					item,
					link: this.evidenceLink.trim(),
					note: this.evidenceNote.trim(),
				}),
			)
			if (ok) {
				this.editing = ''
			}
		},

		/**
		 * Record who accepted the gate, with their statement.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-sealing-and-release-code-is-reviewed-from-outside-req-hhd-009
		 */
		async recordAcceptance() {
			const ok = await this.run(() =>
				gateApi.recordAcceptance({
					acceptedBy: this.acceptedBy.trim(),
					statement: this.statement.trim(),
				}),
			)
			if (ok) {
				this.acceptedBy = ''
				this.statement = ''
			}
		},

		/**
		 * A gate item in words.
		 *
		 * @param {string} item The gate item id.
		 * @return {string}
		 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
		 */
		itemLabel(item) {
			switch (item) {
				case 'threat_model_reviewed':
					return t(
						'keepiq',
						'Threat model, reviewed by someone other than its author',
					)
				case 'csp_evidence':
					return t('keepiq', 'Content security policy on both portals')
				case 'key_handling_tests':
					return t('keepiq', 'Key handling tests')
				case 'rate_limits':
					return t('keepiq', 'Rate limits')
				case 'audit_reconciliation':
					return t('keepiq', 'Nightly audit reconciliation')
				case 'retention_statement':
					return t('keepiq', 'Backup retention statement per platform')
				case 'log_scan':
					return t('keepiq', 'Transit log scan')
				case 'external_review':
					return t('keepiq', 'External code review')
				case 'penetration_test':
					return t('keepiq', 'Penetration test')
				case 'acceptance':
					return t('keepiq', 'Acceptance of the gate')
				default:
					return item
			}
		},
	},
}
</script>

<style scoped lang="scss">
.kq-gate {
	max-width: 1000px;

	&__switch {
		display: flex;
		align-items: center;
		gap: 12px;
	}

	&__row {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
		gap: 12px;
		margin: 8px 0 12px;
	}

	&__label {
		display: flex;
		flex-direction: column;
		gap: 6px;

		input,
		select,
		textarea {
			width: 100%;
		}
	}

	&__muted {
		display: block;
		color: var(--color-text-maxcontrast);
		font-size: 0.9em;
	}

	&__open {
		color: var(--color-warning-text);
	}

	&__table {
		width: 100%;
		border-collapse: collapse;

		th,
		td {
			text-align: start;
			padding: 6px 8px;
			border-bottom: 1px solid var(--color-border);
			vertical-align: top;
			overflow-wrap: anywhere;
		}
	}

	&__edit {
		display: flex;
		flex-direction: column;
		gap: 6px;
	}

	&__actions {
		display: flex;
		gap: 4px;
	}

	&__statement {
		margin: 8px 0;
		padding: 8px 12px;
		border-inline-start: 4px solid var(--color-border-dark);
		white-space: pre-wrap;
	}
}
</style>
