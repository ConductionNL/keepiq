<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Client handovers (board conduction/CnKqHandovers): every handover item
  with what the client did with it, one action per status, tabs with
  counts, search, filters, paging, what waits on staff, the key figures of
  the last 90 days and the CSV export of the log. The list never holds a
  value: the server answers labels, names, statuses and times only.

  @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-see-every-handover-item-with-the-action-its-status-allows-req-hst-006
  @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-narrow-the-list-by-tab-search-and-filters-req-hst-006b
-->
<template>
	<div class="kq-handovers" data-testid="handovers-view">
		<header class="kq-handovers__header">
			<div>
				<h2 class="kq-handovers__title">
					{{ t('keepiq', 'Client handovers') }}
				</h2>
				<p class="kq-handovers__muted">
					{{
						t(
							'keepiq',
							'Every secret handed over through a portal, with what the client did with it.',
						)
					}}
					<span v-if="page" data-testid="handovers-summary">
						{{
							t(
								'keepiq',
								'Waiting for a confirmation: {unconfirmed}. Expired: {expired}.',
								{
									unconfirmed: page.counts.unconfirmed,
									expired: page.counts.expired,
								},
							)
						}}
					</span>
				</p>
			</div>
			<div v-if="context.isStaff" class="kq-handovers__header-actions">
				<a
					class="button"
					:href="exportUrl"
					download
					data-testid="handovers-export">
					{{ t('keepiq', 'Export the log') }}
				</a>
				<NcButton
					v-if="context.enabled"
					variant="primary"
					data-testid="handovers-new"
					@click="openForm()">
					{{ t('keepiq', 'New handover') }}
				</NcButton>
			</div>
		</header>

		<NcLoadingIcon v-if="loading && !page" :size="32" />

		<NcNoteCard v-if="error" type="error" data-testid="handovers-error">
			{{ error }}
		</NcNoteCard>

		<NcNoteCard
			v-if="contextLoaded && !context.isStaff"
			type="info"
			data-testid="handovers-not-staff">
			{{
				t(
					'keepiq',
					'You are not handover staff. Only members of a handover staff group see the handovers to clients.',
				)
			}}
		</NcNoteCard>

		<template v-else-if="page">
			<NcNoteCard
				v-if="!context.enabled"
				type="info"
				data-testid="handovers-off">
				{{
					t(
						'keepiq',
						'Client handovers are switched off. Clients cannot show pending items now and no new handover can be sent.',
					)
				}}
			</NcNoteCard>

			<div class="kq-handovers__grid">
				<div class="kq-handovers__main">
					<div class="kq-handovers__tabs" role="tablist">
						<button
							v-for="tab in tabs"
							:key="tab.id"
							type="button"
							role="tab"
							class="kq-handovers__tab"
							:class="{
								'kq-handovers__tab--on': query.tab === tab.id,
							}"
							:aria-selected="String(query.tab === tab.id)"
							:data-testid="'handovers-tab-' + tab.id"
							@click="setTab(tab.id)">
							{{ tab.label }}
							<span class="kq-handovers__count">{{
								page.counts[tab.id] ?? 0
							}}</span>
						</button>
					</div>

					<div class="kq-handovers__filters">
						<input
							v-model="query.search"
							type="search"
							:placeholder="t('keepiq', 'Search handovers')"
							:aria-label="t('keepiq', 'Search handovers')"
							data-testid="handovers-search"
							@input="onSearchInput" />
						<select
							v-model="query.client"
							:aria-label="t('keepiq', 'Client')"
							data-testid="handovers-client"
							@change="reload(1)">
							<option value="">
								{{ t('keepiq', 'Client: all') }}
							</option>
							<option
								v-for="client in page.clients"
								:key="client.id"
								:value="client.id">
								{{ client.name }}
							</option>
						</select>
						<select
							v-model="query.type"
							:aria-label="t('keepiq', 'Type')"
							data-testid="handovers-type"
							@change="reload(1)">
							<option value="">
								{{ t('keepiq', 'Type: all') }}
							</option>
							<option v-for="type in types" :key="type" :value="type">
								{{ typeLabel(type) }}
							</option>
						</select>
					</div>

					<table
						v-if="page.results.length"
						class="kq-handovers__table"
						data-testid="handovers-table">
						<thead>
							<tr>
								<th scope="col">
									{{ t('keepiq', 'Secret') }}
								</th>
								<th scope="col">
									{{ t('keepiq', 'Client') }}
								</th>
								<th scope="col">
									{{ t('keepiq', 'Status') }}
								</th>
								<th scope="col">
									{{ t('keepiq', 'Action') }}
								</th>
							</tr>
						</thead>
						<tbody>
							<tr
								v-for="row in page.results"
								:key="row.itemId"
								:data-testid="'handovers-row-' + row.itemId">
								<td>
									<strong>{{ row.label }}</strong>
									<span class="kq-handovers__sub"
										>{{ typeLabel(row.type) }} ·
										{{ row.environmentLabel }}</span
									>
								</td>
								<td>
									{{ row.clientOrganisationName }}
									<span class="kq-handovers__sub">{{
										row.recipients.join(', ')
									}}</span>
									<span class="kq-handovers__sub"
										>{{ when(row.sentAt) }} ·
										{{ row.sentByName }}</span
									>
								</td>
								<td>
									<CnStatusBadge
										:label="statusLabel(row.status)"
										:variant="statusVariant(row.status)"
										size="small" />
									<span class="kq-handovers__sub">{{
										rowDetail(row)
									}}</span>
									<span
										v-if="rowDue(row)"
										class="kq-handovers__sub"
										:class="{
											'kq-handovers__due--soon':
												rowDueSoon(row),
										}"
										>{{ rowDue(row) }}</span
									>
									<span
										v-if="row.status === 'shown'"
										class="kq-handovers__sub"
										>{{
											t('keepiq', 'Only rotation helps now.')
										}}</span
									>
									<span
										v-if="notices[row.itemId]"
										class="kq-handovers__sub kq-handovers__notice"
										:data-testid="
											'handovers-notice-' + row.itemId
										"
										>{{ notices[row.itemId] }}</span
									>
								</td>
								<td>
									<NcButton
										variant="secondary"
										:disabled="busy === row.itemId"
										:data-testid="
											'handovers-action-' + row.itemId
										"
										@click="act(row)">
										{{ actionLabel(row.action) }}
									</NcButton>
								</td>
							</tr>
						</tbody>
					</table>
					<p
						v-else
						class="kq-handovers__muted"
						data-testid="handovers-empty">
						{{ t('keepiq', 'No handovers match.') }}
					</p>

					<div class="kq-handovers__paging">
						<span data-testid="handovers-range">
							{{
								t('keepiq', '{from} to {to} of {total}', {
									from:
										page.total === 0
											? 0
											: (page.page - 1) * page.limit + 1,
									to: Math.min(page.page * page.limit, page.total),
									total: page.total,
								})
							}}
						</span>
						<NcButton
							variant="tertiary"
							:disabled="page.page <= 1"
							data-testid="handovers-previous"
							@click="reload(page.page - 1)">
							{{ t('keepiq', 'Previous') }}
						</NcButton>
						<NcButton
							variant="tertiary"
							:disabled="page.page * page.limit >= page.total"
							data-testid="handovers-next"
							@click="reload(page.page + 1)">
							{{ t('keepiq', 'Next') }}
						</NcButton>
					</div>

					<section
						class="kq-handovers__figures"
						data-testid="handovers-figures">
						<div
							v-for="figure in figures"
							:key="figure.id"
							class="kq-handovers__figure">
							<span class="kq-handovers__sub">{{ figure.label }}</span>
							<strong>{{ figure.value }}</strong>
						</div>
						<p
							class="kq-handovers__muted kq-handovers__median"
							data-testid="handovers-median">
							{{
								median
									? t(
											'keepiq',
											'Last 90 days. Median from sent to confirmed: {duration}.',
											{ duration: median },
										)
									: t(
											'keepiq',
											'Last 90 days. No confirmed handovers yet.',
										)
							}}
						</p>
					</section>
				</div>

				<aside class="kq-handovers__aside">
					<section
						class="kq-handovers__card"
						data-testid="handovers-waiting">
						<h3>{{ t('keepiq', 'Waiting for you') }}</h3>
						<p
							v-if="page.waiting.length === 0"
							class="kq-handovers__muted">
							{{ t('keepiq', 'Nothing waits for you.') }}
						</p>
						<ul v-else class="kq-handovers__list">
							<li v-for="entry in page.waiting" :key="entry.itemId">
								<template v-if="entry.kind === 'rotation_requested'">
									{{
										t(
											'keepiq',
											'Rotation request from {client} for {label}.',
											{
												client: entry.clientOrganisationName,
												label: entry.label,
											},
										)
									}}
									<a
										href="#"
										:data-testid="
											'handovers-waiting-' + entry.itemId
										"
										@click.prevent="
											openRotation(entry.rotationRequestId)
										"
										>{{ t('keepiq', 'Handle it') }}</a
									>
								</template>
								<template v-else>
									{{
										t(
											'keepiq',
											'Expired: {label} for {client} was not opened.',
											{
												client: entry.clientOrganisationName,
												label: entry.label,
											},
										)
									}}
									<a
										href="#"
										:data-testid="
											'handovers-waiting-' + entry.itemId
										"
										@click.prevent="
											openForm({ resendOf: entry.itemId })
										"
										>{{ t('keepiq', 'Send again') }}</a
									>
								</template>
							</li>
						</ul>
					</section>
					<section class="kq-handovers__card kq-handovers__card--tint">
						<h3>{{ t('keepiq', 'How a handover works') }}</h3>
						<ul class="kq-handovers__list">
							<li>
								{{
									t(
										'keepiq',
										'The client shows a secret once. After that it is gone from the portal.',
									)
								}}
							</li>
							<li>
								{{
									t(
										'keepiq',
										'Sending again makes a new handover from the vault. The earlier item stays in the log.',
									)
								}}
							</li>
							<li>
								{{
									t(
										'keepiq',
										'Revoking is possible until the secret is shown. After that only rotation helps.',
									)
								}}
							</li>
							<li>
								{{
									t(
										'keepiq',
										'Clients create the administrator accounts of their environments themselves. Those are not here.',
									)
								}}
							</li>
						</ul>
					</section>
				</aside>
			</div>
		</template>

		<NcDialog
			:open="revokeRow !== null"
			:name="t('keepiq', 'Revoke handover item')"
			data-testid="handovers-revoke-dialog"
			@update:open="(open) => !open && closeRevoke()">
			<p v-if="revokeRow">
				{{
					t(
						'keepiq',
						'Revoke {label} for {client}? The client can no longer show it.',
						{
							label: revokeRow.label,
							client: revokeRow.clientOrganisationName,
						},
					)
				}}
			</p>
			<label class="kq-handovers__label">
				{{ t('keepiq', 'Reason') }}
				<textarea
					v-model="revokeReason"
					rows="3"
					maxlength="1000"
					data-testid="handovers-revoke-reason" />
			</label>
			<NcNoteCard
				v-if="revokeError"
				type="error"
				data-testid="handovers-revoke-error">
				{{ revokeError }}
			</NcNoteCard>
			<template #actions>
				<NcButton variant="tertiary" @click="closeRevoke">
					{{ t('keepiq', 'Cancel') }}
				</NcButton>
				<NcButton
					variant="error"
					:disabled="revokeReason.trim() === '' || busy !== ''"
					data-testid="handovers-revoke-confirm"
					@click="confirmRevoke">
					{{ t('keepiq', 'Revoke') }}
				</NcButton>
			</template>
		</NcDialog>

		<NcDialog
			:open="detail !== null"
			:name="detail ? detail.item.label : ''"
			data-testid="handovers-detail-dialog"
			@update:open="(open) => !open && (detail = null)">
			<template v-if="detail">
				<p class="kq-handovers__muted">
					{{ detail.item.clientOrganisationName }} ·
					{{ detail.item.environmentLabel }} ·
					{{ statusLabel(detail.item.status) }}
				</p>
				<h3>{{ t('keepiq', 'Log of this item') }}</h3>
				<ol class="kq-handovers__log" data-testid="handovers-log">
					<li v-for="(line, index) in detail.log" :key="index">
						<span>{{ line.text }}</span>
						<span class="kq-handovers__sub">{{ when(line.at) }}</span>
					</li>
				</ol>
				<p class="kq-handovers__muted">
					{{
						t('keepiq', 'The client reads the same lines in the portal.')
					}}
				</p>
			</template>
		</NcDialog>
	</div>
</template>

<script>
import { CnStatusBadge } from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'
import { NcButton, NcDialog, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import { errorMessage, errorStatus, handoverApi } from '../../handover/api.js'
import {
	duration,
	HANDOVER_TYPES,
	rowDetail,
	rowDue,
	rowDueSoon,
	statusLabel,
	statusVariant,
	typeLabel,
	when,
} from '../../handover/format.js'

const PAGE_SIZE = 8
const SEARCH_DELAY_MS = 300

export default {
	name: 'HandoversView',

	components: {
		CnStatusBadge,
		NcButton,
		NcDialog,
		NcLoadingIcon,
		NcNoteCard,
	},

	data() {
		return {
			loading: false,
			error: '',
			context: { enabled: false, isStaff: false, types: HANDOVER_TYPES },
			contextLoaded: false,
			page: null,
			query: {
				tab: 'all',
				search: '',
				client: '',
				type: '',
				page: 1,
				limit: PAGE_SIZE,
			},

			searchTimer: null,
			busy: '',
			notices: {},
			revokeRow: null,
			revokeReason: '',
			revokeError: '',
			detail: null,
		}
	},

	computed: {
		/**
		 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-narrow-the-list-by-tab-search-and-filters-req-hst-006b
		 */
		tabs() {
			return [
				{ id: 'all', label: t('keepiq', 'All') },
				{ id: 'unconfirmed', label: t('keepiq', 'Not confirmed') },
				{ id: 'rotation', label: t('keepiq', 'Rotation requested') },
				{ id: 'expired', label: t('keepiq', 'Expired') },
				{ id: 'done', label: t('keepiq', 'Done') },
			]
		},

		/**
		 * @spec exclude Presentation-only: the type filter choices.
		 */
		types() {
			return this.context.types?.length ? this.context.types : HANDOVER_TYPES
		},

		/**
		 * @spec exclude Presentation-only: the export link.
		 */
		exportUrl() {
			return handoverApi.exportUrl()
		},

		/**
		 * The key figures of the last 90 days.
		 *
		 * @return {Array<{id: string, label: string, value: number}>}
		 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-key-figures-cover-the-last-90-days-req-hst-007
		 */
		figures() {
			const figures = this.page?.figures ?? {}
			const statuses = figures.statuses ?? {}
			return [
				...[
					'sent',
					'shown',
					'confirmed',
					'expired',
					'rotation_requested',
					'revoked',
				].map((status) => ({
					id: status,
					label: statusLabel(status),
					value: statuses[status] ?? 0,
				})),
				{
					id: 'clients',
					label: t('keepiq', 'Clients'),
					value: figures.clients ?? 0,
				},
			]
		},

		/**
		 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-key-figures-cover-the-last-90-days-req-hst-007
		 */
		median() {
			return duration(this.page?.figures?.medianSecondsToConfirm ?? null)
		},
	},

	/**
	 * Load the context and the first page.
	 */
	async created() {
		const tab = this.$route?.query?.tab
		if (
			typeof tab === 'string'
			&& ['all', 'unconfirmed', 'rotation', 'expired', 'done'].includes(tab)
		) {
			this.query.tab = tab
		}
		try {
			this.context = { ...this.context, ...(await handoverApi.context()) }
		} catch (e) {
			this.error = errorMessage(
				e,
				t('keepiq', 'The handovers could not be loaded.'),
			)
		}
		this.contextLoaded = true
		if (this.context.isStaff) {
			await this.reload(1)
		}
	},

	beforeUnmount() {
		clearTimeout(this.searchTimer)
	},

	methods: {
		t,
		typeLabel,
		statusLabel,
		statusVariant,
		rowDetail,
		rowDue,
		rowDueSoon,
		when,

		/**
		 * Load one page of the list with the current tab, search and filters.
		 *
		 * @param {number} pageNumber The page.
		 * @return {Promise<void>}
		 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-narrow-the-list-by-tab-search-and-filters-req-hst-006b
		 */
		async reload(pageNumber = this.query.page) {
			this.query.page = pageNumber
			this.loading = true
			try {
				const params = {
					tab: this.query.tab,
					page: this.query.page,
					limit: this.query.limit,
				}
				for (const key of ['search', 'client', 'type']) {
					if (this.query[key]) {
						params[key] = this.query[key]
					}
				}
				const answer = await handoverApi.items(params)
				this.page = {
					results: [],
					counts: {},
					clients: [],
					waiting: [],
					figures: {},
					total: 0,
					page: 1,
					limit: PAGE_SIZE,
					...answer,
				}
				this.error = ''
			} catch (e) {
				this.error = errorMessage(
					e,
					t('keepiq', 'The handovers could not be loaded.'),
				)
			} finally {
				this.loading = false
			}
		},

		/**
		 * Switch the tab and load its first page.
		 *
		 * @param {string} tab The tab id.
		 * @return {Promise<void>}
		 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-narrow-the-list-by-tab-search-and-filters-req-hst-006b
		 */
		setTab(tab) {
			this.query.tab = tab
			return this.reload(1)
		},

		/**
		 * Search again shortly after typing stops.
		 *
		 * @return {void}
		 * @spec exclude Debounce wiring only.
		 */
		onSearchInput() {
			clearTimeout(this.searchTimer)
			this.searchTimer = setTimeout(() => this.reload(1), SEARCH_DELAY_MS)
		},

		/**
		 * The label of a row's one action.
		 *
		 * @param {string} action revoke, remind, resend, handle or details.
		 * @return {string}
		 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-see-every-handover-item-with-the-action-its-status-allows-req-hst-006
		 */
		actionLabel(action) {
			switch (action) {
				case 'revoke':
					return t('keepiq', 'Revoke')
				case 'remind':
					return t('keepiq', 'Remind')
				case 'resend':
					return t('keepiq', 'Send again')
				case 'handle':
					return t('keepiq', 'Handle')
				default:
					return t('keepiq', 'Details')
			}
		},

		/**
		 * Run a row's action.
		 *
		 * @param {object} row The row.
		 * @return {Promise<void>|void}
		 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-see-every-handover-item-with-the-action-its-status-allows-req-hst-006
		 */
		act(row) {
			switch (row.action) {
				case 'revoke':
					this.revokeRow = row
					this.revokeReason = ''
					this.revokeError = ''
					return
				case 'remind':
					return this.remind(row)
				case 'resend':
					return this.openForm({ resendOf: row.itemId })
				case 'handle':
					return this.openRotation(row.rotationRequestId)
				default:
					return this.openDetail(row)
			}
		},

		/**
		 * Send a reminder; a second one within a day names the next possible time.
		 *
		 * @param {object} row The row.
		 * @return {Promise<void>}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-resend-from-the-vault-and-remind-req-pho-009
		 */
		async remind(row) {
			this.busy = row.itemId
			try {
				const answer = await handoverApi.remind(row.itemId)
				this.notices = {
					...this.notices,
					[row.itemId]: t(
						'keepiq',
						'Reminder sent. The next one is possible {when}.',
						{ when: when(answer.nextAt) },
					),
				}
			} catch (e) {
				const nextAt = e?.response?.data?.nextAt
				const text =
					errorStatus(e) === 429 && nextAt
						? t(
								'keepiq',
								'A reminder was already sent. The next one is possible {when}.',
								{ when: when(nextAt) },
							)
						: errorMessage(
								e,
								t('keepiq', 'The reminder could not be sent.'),
							)
				this.notices = { ...this.notices, [row.itemId]: text }
			} finally {
				this.busy = ''
			}
		},

		/**
		 * Close the revoke dialog.
		 *
		 * @return {void}
		 * @spec exclude Dialog state only.
		 */
		closeRevoke() {
			this.revokeRow = null
			this.revokeReason = ''
			this.revokeError = ''
		},

		/**
		 * Revoke the item in the dialog with its reason.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-revoke-before-the-reveal-and-only-then-req-pho-007
		 */
		async confirmRevoke() {
			const row = this.revokeRow
			const reason = this.revokeReason.trim()
			if (!row || reason === '') {
				return
			}
			this.busy = row.itemId
			try {
				await handoverApi.revoke(row.itemId, reason)
				this.closeRevoke()
				await this.reload()
			} catch (e) {
				this.revokeError = errorMessage(
					e,
					t('keepiq', 'The item could not be revoked.'),
				)
			} finally {
				this.busy = ''
			}
		},

		/**
		 * Open an item's details with its log.
		 *
		 * @param {object} row The row.
		 * @return {Promise<void>}
		 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-and-client-read-the-same-item-log-req-hst-005
		 */
		async openDetail(row) {
			this.busy = row.itemId
			try {
				const answer = await handoverApi.item(row.itemId)
				this.detail = { item: answer.item ?? row, log: answer.log ?? [] }
			} catch (e) {
				this.error = errorMessage(
					e,
					t('keepiq', 'The log of this item could not be loaded.'),
				)
			} finally {
				this.busy = ''
			}
		},

		/**
		 * Open the handover form, optionally prefilled.
		 *
		 * @param {object} query The form's query.
		 * @return {void}
		 * @spec exclude Navigation only.
		 */
		openForm(query = {}) {
			this.$router?.push({ name: 'HandoverNew', query })
		},

		/**
		 * Open a rotation request.
		 *
		 * @param {string} requestId The request id.
		 * @return {void}
		 * @spec exclude Navigation only.
		 */
		openRotation(requestId) {
			if (requestId) {
				this.$router?.push({
					name: 'HandoverRotation',
					params: { id: requestId },
				})
			}
		},
	},
}
</script>

<style scoped lang="scss">
.kq-handovers {
	padding: 20px;
	max-width: 1300px;

	&__header {
		display: flex;
		flex-wrap: wrap;
		justify-content: space-between;
		gap: 16px;
		margin-bottom: 16px;
	}

	&__header-actions {
		display: flex;
		gap: 8px;
		align-items: flex-start;
	}

	&__title {
		margin: 0 0 4px;
	}

	&__muted {
		color: var(--color-text-maxcontrast);
		margin: 0;
	}

	&__grid {
		display: grid;
		grid-template-columns: minmax(0, 1fr) 300px;
		gap: 20px;

		@media (max-width: 1024px) {
			grid-template-columns: minmax(0, 1fr);
		}
	}

	&__tabs {
		display: flex;
		flex-wrap: wrap;
		gap: 4px;
		border-bottom: 1px solid var(--color-border);
	}

	&__tab {
		border: 0;
		border-bottom: 3px solid transparent;
		border-radius: 0;
		background: transparent;
		margin: 0;
		padding: 8px 12px;

		&--on {
			border-bottom-color: var(--color-primary-element);
			font-weight: bold;
		}
	}

	&__count {
		margin-inline-start: 6px;
		color: var(--color-text-maxcontrast);
	}

	&__filters {
		display: flex;
		flex-wrap: wrap;
		gap: 8px;
		margin: 12px 0;

		input[type='search'] {
			flex: 1 1 220px;
		}
	}

	&__table {
		width: 100%;
		border-collapse: collapse;

		th,
		td {
			text-align: start;
			padding: 8px;
			border-bottom: 1px solid var(--color-border);
			vertical-align: top;
			overflow-wrap: anywhere;
		}
	}

	&__sub {
		display: block;
		font-size: 0.9em;
		color: var(--color-text-maxcontrast);
	}

	&__due--soon {
		color: var(--color-warning-text);
		font-weight: bold;
	}

	&__notice {
		color: var(--color-main-text);
	}

	&__paging {
		display: flex;
		align-items: center;
		justify-content: flex-end;
		gap: 8px;
		margin: 8px 0 16px;
	}

	&__figures {
		display: flex;
		flex-wrap: wrap;
		gap: 12px;
	}

	&__figure {
		min-width: 110px;
		padding: 10px 12px;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);
	}

	&__median {
		flex-basis: 100%;
	}

	&__card {
		padding: 14px 16px;
		margin-bottom: 16px;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);

		&--tint {
			background: var(--color-background-hover);
		}

		h3 {
			margin-top: 0;
		}
	}

	&__list {
		margin: 0;
		padding-inline-start: 18px;

		li {
			margin: 6px 0;
		}
	}

	&__label {
		display: flex;
		flex-direction: column;
		gap: 6px;

		textarea {
			width: 100%;
		}
	}

	&__log {
		padding-inline-start: 18px;

		li {
			margin: 6px 0;
		}
	}
}
</style>
