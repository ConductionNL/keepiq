<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  The handover form (board conduction/CnKqHandover): hand one or more vault
  secrets to the administrators of one client organisation, for one
  environment, through the client portal. The chosen fields are decrypted
  and sealed in this browser (src/handover/seal.js); the server only ever
  receives ciphertext, a nonce and the content key it wraps at once
  (ADR-008). Clients, environments and contacts come from the apps that own
  them; nothing here can be typed in instead.

  @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
  @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
-->
<template>
	<div class="kq-handover" data-testid="handover-form">
		<NcLoadingIcon v-if="loading" :size="32" />

		<NcNoteCard
			v-else-if="loadError"
			type="error"
			data-testid="handover-load-error">
			{{ loadError }}
		</NcNoteCard>

		<NcNoteCard
			v-else-if="!context.enabled"
			type="info"
			data-testid="handover-off">
			{{
				t(
					'keepiq',
					'Client handovers are switched off. An administrator can switch them on in the Keepiq admin settings once the release gate has evidence.',
				)
			}}
		</NcNoteCard>

		<NcNoteCard
			v-else-if="!context.isStaff"
			type="info"
			data-testid="handover-not-staff">
			{{
				t(
					'keepiq',
					'You are not handover staff. Only members of a handover staff group can hand secrets to a client.',
				)
			}}
		</NcNoteCard>

		<NcNoteCard
			v-else-if="organisations.length === 0"
			type="info"
			data-testid="handover-no-clients">
			{{
				t(
					'keepiq',
					'No client organisations are available. Keepiq takes them from the app that keeps your clients, and none answered.',
				)
			}}
		</NcNoteCard>

		<NcNoteCard
			v-else-if="created"
			type="success"
			data-testid="handover-created">
			<p>
				{{
					t(
						'keepiq',
						'Handed over to {client}. The client sees each secret once in the portal.',
						{
							client: clientName,
						},
					)
				}}
			</p>
			<ul class="kq-handover__created">
				<li v-for="item in created.items" :key="item.id">
					{{ item.label }}:
					{{ t('keepiq', 'expires {day}', { day: day(item.expiresAt) }) }}
				</li>
			</ul>
			<NcButton
				variant="secondary"
				data-testid="handover-to-list"
				@click="toList">
				{{ t('keepiq', 'View all handovers') }}
			</NcButton>
		</NcNoteCard>

		<form v-else class="kq-handover__form" @submit.prevent="submit">
			<header class="kq-handover__header">
				<div>
					<p class="kq-handover__eyebrow">
						{{ t('keepiq', 'Client handovers') }}
					</p>
					<h2 class="kq-handover__title">
						{{
							clientName
								? t('keepiq', 'Hand over to {client}', {
										client: clientName,
									})
								: t('keepiq', 'New handover')
						}}
					</h2>
					<p class="kq-handover__muted">
						{{
							t(
								'keepiq',
								'The client views each secret once in the portal.',
							)
						}}
					</p>
				</div>
				<div class="kq-handover__header-actions">
					<NcButton
						variant="tertiary"
						data-testid="handover-cancel"
						@click="toList">
						{{ t('keepiq', 'Cancel') }}
					</NcButton>
					<NcButton
						variant="primary"
						:disabled="submitting"
						data-testid="handover-submit"
						@click="submit">
						{{ t('keepiq', 'Hand over through the portal') }}
					</NcButton>
				</div>
			</header>

			<NcNoteCard
				v-if="resendOf"
				type="info"
				data-testid="handover-resend-note">
				{{
					t(
						'keepiq',
						'Sending again makes a new handover from the vault. The earlier item stays in the log.',
					)
				}}
			</NcNoteCard>
			<NcNoteCard
				v-if="rotationRequestId"
				type="info"
				data-testid="handover-rotation-note">
				{{
					t(
						'keepiq',
						'This is step 3 of a rotation request. The request closes once a recipient confirms the new item.',
					)
				}}
			</NcNoteCard>

			<NcNoteCard
				v-if="submitError"
				type="error"
				data-testid="handover-submit-error">
				{{ submitError }}
			</NcNoteCard>

			<div class="kq-handover__grid">
				<div class="kq-handover__main">
					<!-- 1. Client and recipients -->
					<section
						class="kq-handover__card"
						data-testid="handover-section-client">
						<h3 class="kq-handover__section">
							{{ t('keepiq', '1. Client and recipients') }}
						</h3>
						<p class="kq-handover__muted">
							{{
								t(
									'keepiq',
									'Only contacts with the administrator role in the portal can receive credentials.',
								)
							}}
						</p>

						<div class="kq-handover__row">
							<label class="kq-handover__label">
								{{ t('keepiq', 'Client organisation') }}
								<select
									v-model="clientId"
									data-testid="handover-client"
									@change="onClientChange">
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
								<span class="kq-handover__help">
									{{
										t(
											'keepiq',
											'From the client register. The client decides which environments and contacts you see.',
										)
									}}
								</span>
							</label>

							<label class="kq-handover__label">
								{{ t('keepiq', 'Environment') }}
								<select
									v-model="environmentRef"
									:disabled="
										!clientId || environments.length === 0
									"
									data-testid="handover-environment">
									<option value="">
										{{
											clientId
											&& environmentsLoaded
											&& environments.length === 0
												? t(
														'keepiq',
														'No environments available',
													)
												: t(
														'keepiq',
														'Choose an environment',
													)
										}}
									</option>
									<option
										v-for="env in environments"
										:key="env.ref"
										:value="env.ref">
										{{ env.label }}
									</option>
								</select>
								<span
									v-if="
										clientId
										&& environmentsLoaded
										&& environments.length === 0
									"
									class="kq-handover__help kq-handover__help--warning"
									data-testid="handover-no-environments">
									{{
										t(
											'keepiq',
											'No environments are available for this client, so nothing can be handed over.',
										)
									}}
								</span>
								<span v-else class="kq-handover__help">
									{{
										t(
											'keepiq',
											'The secrets appear in the portal under this environment.',
										)
									}}
								</span>
							</label>
						</div>

						<fieldset
							v-if="clientId"
							class="kq-handover__people"
							data-testid="handover-recipients">
							<legend class="kq-handover__label">
								{{ t('keepiq', 'Contacts who may view') }}
							</legend>
							<p
								v-if="contacts.length === 0"
								class="kq-handover__muted">
								{{
									t(
										'keepiq',
										'This client has no contacts to choose from.',
									)
								}}
							</p>
							<label
								v-for="contact in contacts"
								:key="contact.subjectRef"
								class="kq-handover__person"
								:class="{
									'kq-handover__person--off':
										!contact.isAdministrator,
									'kq-handover__person--on': recipients.includes(
										contact.subjectRef,
									),
								}"
								:data-testid="
									'handover-recipient-' + contact.subjectRef
								">
								<input
									v-model="recipients"
									type="checkbox"
									:value="contact.subjectRef"
									:disabled="!contact.isAdministrator" />
								<span
									class="kq-handover__initials"
									aria-hidden="true"
									>{{ initials(contact.name) }}</span
								>
								<span>
									<strong>{{ contact.name }}</strong>
									<span class="kq-handover__help">{{
										contact.role
									}}</span>
								</span>
								<span class="kq-handover__help">
									{{
										contact.isAdministrator
											? lastActive(contact)
											: t('keepiq', 'no administrator role')
									}}
								</span>
							</label>
							<p class="kq-handover__help">
								{{
									t(
										'keepiq',
										'Whoever opens it first sees it. The others are told it was already viewed.',
									)
								}}
							</p>
						</fieldset>
					</section>

					<!-- 2. Secrets -->
					<section
						class="kq-handover__card"
						data-testid="handover-section-secrets">
						<h3 class="kq-handover__section">
							{{ t('keepiq', '2. Secrets') }}
						</h3>
						<p class="kq-handover__muted">
							{{
								t(
									'keepiq',
									'Each secret becomes its own item in the portal, with its own status.',
								)
							}}
						</p>

						<div class="kq-handover__picker">
							<label class="kq-handover__label">
								{{ t('keepiq', 'Add a secret') }}
								<input
									v-model="search"
									type="search"
									:placeholder="
										t(
											'keepiq',
											'Search API keys, client secrets, passwords and logins',
										)
									"
									data-testid="handover-secret-search"
									@input="onSearchInput" />
							</label>
							<ul
								v-if="pickable.length"
								class="kq-handover__results"
								data-testid="handover-secret-results">
								<li v-for="secret in pickable" :key="secret.id">
									<span>{{ secret.name }}</span>
									<NcButton
										variant="tertiary"
										:disabled="adding === secret.id"
										:data-testid="'handover-add-' + secret.id"
										@click="addSecret(secret.id)">
										{{ t('keepiq', 'Add') }}
									</NcButton>
								</li>
							</ul>
							<p v-else-if="searched" class="kq-handover__help">
								{{
									t(
										'keepiq',
										'No API keys, client secrets, passwords or logins match.',
									)
								}}
							</p>
						</div>

						<NcNoteCard
							v-if="addError"
							type="error"
							data-testid="handover-add-error">
							{{ addError }}
						</NcNoteCard>

						<div
							v-for="(item, index) in items"
							:key="item.secretId"
							class="kq-handover__item"
							:data-testid="'handover-item-' + item.secretId">
							<div class="kq-handover__item-head">
								<strong>{{ item.name }}</strong>
								<NcButton
									variant="tertiary"
									:aria-label="
										t(
											'keepiq',
											'Remove {name} from this handover',
											{ name: item.name },
										)
									"
									:data-testid="'handover-remove-' + item.secretId"
									@click="removeItem(index)">
									{{ t('keepiq', 'Remove') }}
								</NcButton>
							</div>
							<div class="kq-handover__row">
								<label class="kq-handover__label">
									{{ t('keepiq', 'Label for the client') }}
									<input
										v-model="item.label"
										type="text"
										maxlength="255"
										:data-testid="
											'handover-label-' + item.secretId
										" />
								</label>
								<label class="kq-handover__label">
									{{ t('keepiq', 'Type') }}
									<select
										v-model="item.type"
										:data-testid="
											'handover-type-' + item.secretId
										"
										@change="onTypeChange(item)">
										<option
											v-for="type in item.typeChoices"
											:key="type"
											:value="type">
											{{ typeLabel(type) }}
										</option>
									</select>
								</label>
							</div>
							<fieldset class="kq-handover__fields">
								<legend class="kq-handover__help">
									{{ t('keepiq', 'Fields to include') }}
								</legend>
								<label
									v-for="field in item.fields"
									:key="field.name"
									class="kq-handover__check">
									<input
										v-model="field.include"
										type="checkbox"
										:data-testid="
											'handover-field-'
											+ item.secretId
											+ '-'
											+ field.name
										" />
									{{ field.label }}
								</label>
							</fieldset>
						</div>

						<p
							class="kq-handover__aside-line"
							data-testid="handover-admin-account">
							<strong>{{
								t(
									'keepiq',
									'Administrator account of the environment: not needed.',
								)
							}}</strong>
							{{
								t(
									'keepiq',
									'The client created its own administrator. The bootstrap password was never shared.',
								)
							}}
						</p>
					</section>

					<!-- 3. Conditions -->
					<section
						class="kq-handover__card"
						data-testid="handover-section-conditions">
						<h3 class="kq-handover__section">
							{{ t('keepiq', '3. Conditions') }}
						</h3>
						<p class="kq-handover__muted">
							{{
								t(
									'keepiq',
									'These rules apply to every secret in this handover.',
								)
							}}
						</p>

						<fieldset
							class="kq-handover__options"
							data-testid="handover-expiry">
							<legend class="kq-handover__label">
								{{ t('keepiq', 'Expires when not viewed after') }}
							</legend>
							<label
								v-for="option in expiryOptions"
								:key="option.hours"
								class="kq-handover__option"
								:class="{
									'kq-handover__option--on':
										expiryHours === option.hours,
								}">
								<input
									v-model="expiryHours"
									type="radio"
									name="kq-handover-expiry"
									:value="option.hours"
									:data-testid="
										'handover-expiry-' + option.hours
									" />
								<span>
									<strong>{{ option.label }}</strong>
									<span class="kq-handover__help">{{
										option.text
									}}</span>
								</span>
							</label>
						</fieldset>

						<div class="kq-handover__fixed" data-testid="handover-views">
							<span class="kq-handover__label">{{
								t('keepiq', 'Times to view: 1')
							}}</span>
							<span class="kq-handover__help">
								{{
									t(
										'keepiq',
										'Fixed at one. The client sees the secret once and confirms. Lost it? Then you send it again, and you see that.',
									)
								}}
							</span>
						</div>

						<label class="kq-handover__check">
							<input
								v-model="confirmationRequired"
								type="checkbox"
								:disabled="hasEnvironmentLogin"
								data-testid="handover-confirmation" />
							<span>
								<strong>{{
									t('keepiq', 'Ask for confirmation of receipt')
								}}</strong>
								<span class="kq-handover__help">
									{{
										t(
											'keepiq',
											'The client clicks I have stored it. Without a confirmation after 48 hours you get a reminder.',
										)
									}}
								</span>
							</span>
						</label>

						<label class="kq-handover__check">
							<input
								v-model="rotationAllowed"
								type="checkbox"
								data-testid="handover-rotation" />
							<span>
								<strong>{{
									t('keepiq', 'Allow rotation requests')
								}}</strong>
								<span class="kq-handover__help">
									{{
										t(
											'keepiq',
											'The client can ask for a new secret through the portal. It arrives under rotation requests.',
										)
									}}
								</span>
							</span>
						</label>

						<label class="kq-handover__label">
							{{ t('keepiq', 'Note for the client') }}
							<textarea
								v-model="note"
								rows="4"
								maxlength="2000"
								data-testid="handover-note" />
							<span class="kq-handover__help">
								{{
									t(
										'keepiq',
										'The client reads this before opening. Never put a secret or part of one in it.',
									)
								}}
							</span>
						</label>
						<NcNoteCard
							v-if="noteHasSecret"
							type="error"
							data-testid="handover-note-secret">
							{{
								t(
									'keepiq',
									'The note contains a value of a secret in this handover. Remove it before you hand over.',
								)
							}}
						</NcNoteCard>
					</section>
				</div>

				<aside class="kq-handover__aside">
					<section class="kq-handover__card kq-handover__card--tint">
						<h3 class="kq-handover__section">
							{{ t('keepiq', 'What the client sees') }}
						</h3>
						<p>
							{{
								t(
									'keepiq',
									'The recipients sign in with their own portal account. No vault, no master password. They read your note, show the secret once, store it and confirm.',
								)
							}}
						</p>
						<p class="kq-handover__muted">
							{{
								t(
									'keepiq',
									'The email only says that something is waiting. The secret itself is never in an email or chat.',
								)
							}}
						</p>
					</section>
					<section
						class="kq-handover__card"
						data-testid="handover-what-we-see">
						<h3 class="kq-handover__section">
							{{ t('keepiq', 'What we do and do not see') }}
						</h3>
						<ul class="kq-handover__list">
							<li>
								{{
									t(
										'keepiq',
										'We do see who opens it, when, and whether it was confirmed.',
									)
								}}
							</li>
							<li>
								{{
									t(
										'keepiq',
										"We do see a rotation request, with the client's reason.",
									)
								}}
							</li>
							<li>
								{{
									t(
										'keepiq',
										'We do not see where the client stores it or who uses it after that.',
									)
								}}
							</li>
							<li>
								{{
									t(
										'keepiq',
										'We no longer see the secret in the portal once it is shown. Need it again? You send it again from the vault.',
									)
								}}
							</li>
							<li>
								{{
									t(
										'keepiq',
										'Until it is shown, the server holds it sealed. Whoever controls the server can read a pending item.',
									)
								}}
							</li>
						</ul>
					</section>
					<section class="kq-handover__card">
						<h3 class="kq-handover__section">
							{{ t('keepiq', 'Recorded in the log') }}
						</h3>
						<p class="kq-handover__muted">
							{{
								t(
									'keepiq',
									"Handover, opening, confirmation, expiry and revocation go into the Keepiq audit and into the environment's log in the portal. The client sees the same lines as you.",
								)
							}}
						</p>
					</section>
				</aside>
			</div>
		</form>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import { errorMessage, handoverApi } from '../../handover/api.js'
import { day, DEFAULT_EXPIRY_HOURS, typeLabel } from '../../handover/format.js'
import {
	newItemId,
	noteContainsSecret,
	PayloadTooLargeError,
	sealFields,
} from '../../handover/seal.js'
import { defaultType, eligibleTypes, fieldsOf } from '../../handover/vaultItems.js'
import { useSecretStore } from '../../store/modules/secret.js'
import { useSecretTypeStore } from '../../store/modules/secretType.js'

const ENVIRONMENT_LOGIN = 'environment-login'
const SEARCH_DELAY_MS = 250

export default {
	name: 'HandoverFormView',

	components: {
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
	},

	data() {
		return {
			loading: true,
			loadError: '',
			context: {
				enabled: false,
				isStaff: false,
				types: [],
				expiryHours: [24, 168, 720],
			},

			organisations: [],
			clientId: '',
			environments: [],
			environmentsLoaded: false,
			environmentRef: '',
			contacts: [],
			recipients: [],
			vaultTypes: {},
			search: '',
			searched: false,
			results: [],
			searchTimer: null,
			adding: '',
			addError: '',
			items: [],
			expiryHours: DEFAULT_EXPIRY_HOURS,
			confirmationRequired: true,
			rotationAllowed: true,
			note: '',
			resendOf: '',
			rotationRequestId: '',
			submitting: false,
			submitError: '',
			created: null,
		}
	},

	computed: {
		/**
		 * @spec exclude Presentation-only: the chosen client's name.
		 */
		clientName() {
			return (
				this.organisations.find((org) => org.id === this.clientId)?.name
				?? ''
			)
		},

		/**
		 * The search results not yet in the handover.
		 *
		 * @return {Array<object>}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-v1-hands-over-only-api-keys-client-secrets-passwords-and-logins-req-pho-012
		 */
		pickable() {
			const chosen = new Set(this.items.map((item) => item.secretId))
			return this.results.filter((secret) => !chosen.has(secret.id))
		},

		/**
		 * Whether an environment login is in the handover: it expires within 7 days and is always confirmed.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-an-environment-login-has-stricter-handover-rules-req-elh-002
		 */
		hasEnvironmentLogin() {
			return this.items.some((item) => item.type === ENVIRONMENT_LOGIN)
		},

		/**
		 * The expiry choices with their explanation (board CnKqHandover).
		 *
		 * @return {Array<{hours: number, label: string, text: string}>}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
		 */
		expiryOptions() {
			const all = [
				{
					hours: 24,
					label: t('keepiq', '24 hours'),
					text: t('keepiq', 'For something needed today.'),
				},
				{
					hours: 168,
					label: t('keepiq', '7 days'),
					text: t(
						'keepiq',
						'Default. The client gets a reminder on day 5.',
					),
				},
				{
					hours: 720,
					label: t('keepiq', '30 days'),
					text: t('keepiq', 'Only when the client asks for more time.'),
				},
			]
			const allowed = this.context.expiryHours?.length
				? this.context.expiryHours
				: [24, 168, 720]
			return all.filter(
				(option) =>
					allowed.includes(option.hours)
					&& (!this.hasEnvironmentLogin || option.hours <= 168),
			)
		},

		/**
		 * The secret values of the chosen fields, looked for in the note.
		 *
		 * @return {string[]}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-note-never-carries-a-secret-req-pho-011
		 */
		secretValues() {
			return this.items.flatMap((item) =>
				item.fields
					.filter((field) => field.secret)
					.map((field) => field.value),
			)
		},

		/**
		 * Whether the note holds a value of a chosen secret (REQ-PHO-011).
		 *
		 * @return {boolean}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-note-never-carries-a-secret-req-pho-011
		 */
		noteHasSecret() {
			return noteContainsSecret(this.note, this.secretValues)
		},
	},

	/**
	 * Load the context and the clients, then apply a prefill from the address.
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
	 */
	async created() {
		const query = this.$route?.query ?? {}
		this.resendOf = typeof query.resendOf === 'string' ? query.resendOf : ''
		this.rotationRequestId =
			typeof query.rotationRequestId === 'string'
				? query.rotationRequestId
				: ''
		if (typeof query.note === 'string') {
			this.note = query.note
		}
		try {
			this.context = { ...this.context, ...(await handoverApi.context()) }
			if (this.context.enabled && this.context.isStaff) {
				this.organisations =
					(await handoverApi.organisations()).results ?? []
				await this.loadVaultTypes()
				await this.prefill()
			}
		} catch (e) {
			this.loadError = errorMessage(
				e,
				t('keepiq', 'The handover form could not be loaded.'),
			)
		} finally {
			this.loading = false
		}
	},

	/**
	 * Drop the decrypted values when the page closes.
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-content-key-is-handled-so-no-copy-outlives-the-item-req-hhd-004
	 */
	beforeUnmount() {
		clearTimeout(this.searchTimer)
		this.forgetValues()
	},

	methods: {
		t,
		day,
		typeLabel,

		/**
		 * The vault types a handover may draw from.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-v1-hands-over-only-api-keys-client-secrets-passwords-and-logins-req-pho-012
		 */
		async loadVaultTypes() {
			const store = useSecretTypeStore()
			if (!store.types?.length) {
				await store.fetchTypes()
			}
			this.vaultTypes = eligibleTypes(store.types)
		},

		/**
		 * Fill the form from a resend (`resendOf`) or a rotation follow-up
		 * (`rotationRequestId`) in the address.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-resend-from-the-vault-and-remind-req-pho-009
		 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
		 */
		async prefill() {
			if (this.rotationRequestId) {
				await this.prefillFromRotation()
				return
			}
			if (this.resendOf) {
				await this.prefillFromResend()
				return
			}
			const query = this.$route?.query ?? {}
			if (typeof query.clientId === 'string' && query.clientId !== '') {
				await this.chooseClient(query.clientId)
			}
			if (typeof query.secretId === 'string' && query.secretId !== '') {
				await this.addSecret(query.secretId)
			}
		},

		/**
		 * Fill the form from the rotation request named in the address.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
		 */
		async prefillFromRotation() {
			const request = await handoverApi.rotationRequest(this.rotationRequestId)
			await this.chooseClient(request.clientOrganisationId)
			this.environmentRef =
				this.environments.find(
					(env) => env.label === request.environmentLabel,
				)?.ref ?? ''
			const notify = (request.notify ?? []).map((person) => person.subjectRef)
			this.recipients = this.adminRefs().filter((ref) => notify.includes(ref))
			if (request.secret?.id) {
				await this.addSecret(request.secret.id, {
					label: request.label,
					type: request.item?.type,
				})
			}
		},

		/**
		 * Fill the form from the handover item that is resent.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-resend-from-the-vault-and-remind-req-pho-009
		 */
		async prefillFromResend() {
			const { item } = await handoverApi.item(this.resendOf)
			await this.chooseClient(item.clientOrganisationId)
			if (this.environments.some((env) => env.ref === item.environmentRef)) {
				this.environmentRef = item.environmentRef
			}
			const names = item.recipients ?? []
			this.recipients = this.contacts
				.filter((c) => c.isAdministrator && names.includes(c.name))
				.map((c) => c.subjectRef)
			this.confirmationRequired = item.confirmationRequired !== false
			await this.addSecret(item.secretId, item)
		},

		/**
		 * The subject refs of the client's administrators.
		 *
		 * @return {string[]}
		 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
		 */
		adminRefs() {
			return this.contacts
				.filter((contact) => contact.isAdministrator)
				.map((contact) => contact.subjectRef)
		},

		/**
		 * Choose a client and load its environments and contacts.
		 *
		 * @param {string} clientId The client organisation id.
		 * @return {Promise<void>}
		 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-the-environments-of-a-client-organisation-from-stackiq-req-cos-002
		 */
		async chooseClient(clientId) {
			this.clientId = this.organisations.some((org) => org.id === clientId)
				? clientId
				: ''
			await this.onClientChange()
		},

		/**
		 * Reload the environments and contacts of the chosen client.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-without-an-environment-from-stackiq-no-handover-is-sent-req-cos-002b
		 */
		async onClientChange() {
			this.environments = []
			this.environmentsLoaded = false
			this.environmentRef = ''
			this.contacts = []
			this.recipients = []
			if (!this.clientId) {
				return
			}
			const clientId = this.clientId
			try {
				const [environments, contacts] = await Promise.all([
					handoverApi.environments(clientId),
					handoverApi.contacts(clientId),
				])
				if (clientId !== this.clientId) {
					return
				}
				this.environments = environments.results ?? []
				this.contacts = contacts.results ?? []
				if (this.environments.length === 1) {
					this.environmentRef = this.environments[0].ref
				}
			} catch (e) {
				this.submitError = errorMessage(
					e,
					t(
						'keepiq',
						'The environments and contacts of this client could not be loaded.',
					),
				)
			} finally {
				this.environmentsLoaded = true
			}
		},

		/**
		 * Search again shortly after typing stops.
		 *
		 * @return {void}
		 * @spec exclude Debounce wiring only.
		 */
		onSearchInput() {
			clearTimeout(this.searchTimer)
			this.searchTimer = setTimeout(() => this.searchVault(), SEARCH_DELAY_MS)
		},

		/**
		 * Search the vault for secrets of the eligible types only.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-v1-hands-over-only-api-keys-client-secrets-passwords-and-logins-req-pho-012
		 */
		async searchVault() {
			const typeIds = Object.keys(this.vaultTypes)
			const found = []
			for (const typeId of typeIds) {
				const params = { typeId, page: 1, limit: 20 }
				if (this.search.trim() !== '') {
					params.search = this.search.trim()
				}
				const response = await axios.get(
					generateUrl('/apps/keepiq/api/v1/secrets'),
					{ params },
				)
				for (const secret of response.data?.items ?? []) {
					if (this.vaultTypes[secret.typeId]) {
						found.push(secret)
					}
				}
			}
			this.results = found
			this.searched = true
		},

		/**
		 * Decrypt a vault secret in this browser and add it as an item.
		 *
		 * @param {string} secretId The secret id.
		 * @param {{label?: string, type?: string}} preset Label and type from a prefill.
		 * @return {Promise<void>}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
		 */
		async addSecret(secretId, preset = {}) {
			if (this.items.some((item) => item.secretId === secretId)) {
				return
			}
			this.adding = secretId
			this.addError = ''
			try {
				const secret = await useSecretStore().fetchSecret(secretId)
				const choices = this.vaultTypes[secret.typeId]
				if (!choices) {
					this.addError = t(
						'keepiq',
						'Only API keys, client secrets, passwords and logins can be handed over.',
					)
					return
				}
				const type = choices.includes(preset.type)
					? preset.type
					: defaultType(choices, secret)
				this.items.push({
					secretId,
					name: secret.name,
					label: preset.label || secret.name,
					typeChoices: choices,
					type,
					secret,
					fields: fieldsOf(secret, type),
				})
			} catch (e) {
				this.addError = errorMessage(
					e,
					e?.message || t('keepiq', 'The secret could not be opened.'),
				)
			} finally {
				this.adding = ''
			}
		},

		/**
		 * Rebuild an item's fields for its new type, keeping the choices made.
		 *
		 * @param {object} item The item.
		 * @return {void}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-v1-hands-over-only-api-keys-client-secrets-passwords-and-logins-req-pho-012
		 */
		onTypeChange(item) {
			const included = Object.fromEntries(
				item.fields.map((field) => [field.name, field.include]),
			)
			item.fields = fieldsOf(item.secret, item.type).map((field) => ({
				...field,
				include: included[field.name] ?? field.include,
			}))
		},

		/**
		 * Take an item out of the handover.
		 *
		 * @param {number} index The item's index.
		 * @return {void}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
		 */
		removeItem(index) {
			this.items.splice(index, 1)
		},

		/**
		 * What is missing before the handover can go, or ''.
		 *
		 * @return {string}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
		 */
		missing() {
			if (!this.clientId) {
				return t('keepiq', 'Choose a client organisation.')
			}
			if (!this.environmentRef) {
				return t(
					'keepiq',
					'Choose an environment. Without one nothing can be handed over.',
				)
			}
			if (this.recipients.length === 0) {
				return t(
					'keepiq',
					'Choose at least one contact with the administrator role.',
				)
			}
			if (this.items.length === 0) {
				return t('keepiq', 'Add at least one secret.')
			}
			for (const item of this.items) {
				const problem = this.itemProblem(item)
				if (problem) {
					return problem
				}
			}
			if (this.noteHasSecret) {
				return t(
					'keepiq',
					'The note contains a value of a secret in this handover. Remove it before you hand over.',
				)
			}
			return ''
		},

		/**
		 * What is wrong with one item of the handover, or ''.
		 *
		 * @param {object} item The item.
		 * @return {string}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
		 */
		itemProblem(item) {
			if (item.label.trim() === '') {
				return t('keepiq', 'Give every secret a label for the client.')
			}
			if (!item.fields.some((field) => field.include)) {
				return t('keepiq', 'Choose at least one field of {name}.', {
					name: item.name,
				})
			}
			return item.type === ENVIRONMENT_LOGIN ? this.loginProblem(item) : ''
		},

		/**
		 * What is wrong with an environment login item, or '' for a valid one.
		 *
		 * @param {object} item The item.
		 * @return {string}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
		 */
		loginProblem(item) {
			const login = String(item.secret?.login ?? '')
			const valid =
				login !== '' && item.secret?.url && login.toLowerCase() !== 'admin'
			if (valid) {
				return ''
			}
			return t(
				'keepiq',
				'An environment login needs a user name other than admin and a URL: {name}.',
				{ name: item.name },
			)
		},

		/**
		 * The user name and URL an environment login shows before the reveal; nothing for other types.
		 *
		 * @param {object} item The item.
		 * @return {object}
		 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-an-environment-login-has-stricter-handover-rules-req-elh-002
		 */
		clearFieldsOf(item) {
			if (item.type !== ENVIRONMENT_LOGIN) {
				return {}
			}
			return {
				username: String(item.secret.login),
				url: String(item.secret.url),
			}
		},

		/**
		 * Seal every item in this browser and create the handover.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-note-never-carries-a-secret-req-pho-011
		 */
		async submit() {
			if (this.submitting) {
				return
			}
			this.submitError = this.missing()
			if (this.submitError) {
				return
			}
			this.submitting = true
			try {
				const sealedItems = []
				for (const item of this.items) {
					sealedItems.push(await this.sealItem(item))
				}
				this.created = await handoverApi.create(
					this.handoverBody(sealedItems),
				)
				this.forgetValues()
			} catch (e) {
				this.submitError = this.submitFailure(e)
			} finally {
				this.submitting = false
			}
		},

		/**
		 * Seal the chosen fields of one item in this browser.
		 *
		 * @param {object} item The item.
		 * @return {Promise<object>} The item as the create call takes it.
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
		 */
		async sealItem(item) {
			const id = newItemId()
			const chosen = item.fields.filter((field) => field.include)
			const values = chosen.map(({ label, value }) => ({ label, value }))
			const sealed = await sealFields(values, id, this.clientId)
			return {
				...this.clearFieldsOf(item),
				id,
				secretId: item.secretId,
				label: item.label.trim(),
				type: item.type,
				fieldLabels: chosen.map((field) => field.label),
				...sealed,
			}
		},

		/**
		 * The request body of the create call.
		 *
		 * @param {Array<object>} sealedItems The sealed items.
		 * @return {object}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
		 */
		handoverBody(sealedItems) {
			const login = this.hasEnvironmentLogin
			return {
				clientOrganisationId: this.clientId,
				environmentRef: this.environmentRef,
				recipients: [...this.recipients],
				items: sealedItems,
				expiryHours: Math.min(this.expiryHours, login ? 168 : Infinity),
				confirmationRequired: login || this.confirmationRequired,
				rotationAllowed: this.rotationAllowed,
				note: this.note.trim(),
				resendOf: this.resendOf || undefined,
				rotationRequestId: this.rotationRequestId || undefined,
			}
		},

		/**
		 * The message for a handover that could not be created.
		 *
		 * @param {Error} e What went wrong.
		 * @return {string}
		 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
		 */
		submitFailure(e) {
			if (e instanceof PayloadTooLargeError) {
				return t(
					'keepiq',
					'A secret is larger than 16 KiB with the chosen fields. Leave out a field.',
				)
			}
			return errorMessage(e, t('keepiq', 'The handover could not be created.'))
		},

		/**
		 * Drop the decrypted values held by the form.
		 *
		 * @return {void}
		 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-content-key-is-handled-so-no-copy-outlives-the-item-req-hhd-004
		 */
		forgetValues() {
			for (const item of this.items) {
				item.secret = null
				for (const field of item.fields) {
					field.value = ''
				}
			}
		},

		/**
		 * Go to the list of handovers.
		 *
		 * @return {void}
		 * @spec exclude Navigation only.
		 */
		toList() {
			this.$router?.push({ name: 'Handovers' })
		},

		/**
		 * A contact's initials.
		 *
		 * @param {string} name The name.
		 * @return {string}
		 * @spec exclude Presentation-only.
		 */
		initials(name) {
			return String(name ?? '')
				.split(/\s+/)
				.filter(Boolean)
				.map((part) => part[0])
				.filter((letter) => letter === letter.toUpperCase())
				.slice(0, 2)
				.join('')
		},

		/**
		 * A contact's last activity line.
		 *
		 * @param {object} contact The contact.
		 * @return {string}
		 * @spec exclude Presentation-only.
		 */
		lastActive(contact) {
			return contact.lastActive
				? t('keepiq', 'last active {when}', {
						when: day(contact.lastActive),
					})
				: ''
		},
	},
}
</script>

<style scoped lang="scss">
.kq-handover {
	padding: 20px;
	max-width: 1200px;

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

	&__grid {
		display: grid;
		grid-template-columns: minmax(0, 1fr) 320px;
		gap: 20px;

		@media (max-width: 1024px) {
			grid-template-columns: minmax(0, 1fr);
		}
	}

	&__main,
	&__aside {
		display: flex;
		flex-direction: column;
		gap: 16px;
	}

	&__card {
		padding: 16px 20px;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);
		background: var(--color-main-background);

		&--tint {
			background: var(--color-background-hover);
		}
	}

	&__section {
		margin: 0 0 4px;
		font-size: 1.1em;
	}

	&__row {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
		gap: 12px;
		margin: 12px 0;
	}

	&__label {
		display: flex;
		flex-direction: column;
		gap: 6px;
		font-weight: bold;

		select,
		input[type='text'],
		input[type='search'],
		textarea {
			width: 100%;
			font-weight: normal;
		}
	}

	&__help {
		display: block;
		font-weight: normal;
		font-size: 0.9em;
		color: var(--color-text-maxcontrast);

		&--warning {
			color: var(--color-warning-text);
		}
	}

	&__muted {
		color: var(--color-text-maxcontrast);
		margin: 0;
	}

	&__people,
	&__options,
	&__fields {
		border: 0;
		padding: 0;
		margin: 12px 0;
		display: flex;
		flex-direction: column;
		gap: 8px;
	}

	&__person,
	&__option {
		display: grid;
		grid-template-columns: auto auto 1fr auto;
		gap: 12px;
		align-items: center;
		padding: 10px 14px;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);

		&--on {
			border-color: var(--color-primary-element);
			background: var(--color-primary-element-light);
		}

		&--off {
			opacity: 0.7;
		}
	}

	&__option {
		grid-template-columns: auto 1fr;
	}

	&__initials {
		display: inline-flex;
		align-items: center;
		justify-content: center;
		width: 32px;
		height: 32px;
		border-radius: 50%;
		background: var(--color-primary-element-light);
		font-weight: bold;
	}

	&__results {
		margin: 8px 0;
		padding: 0;
		list-style: none;

		li {
			display: flex;
			justify-content: space-between;
			align-items: center;
			padding: 4px 0;
			border-bottom: 1px solid var(--color-border);
		}
	}

	&__item {
		margin-top: 12px;
		padding: 12px 14px;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);
	}

	&__item-head {
		display: flex;
		justify-content: space-between;
		align-items: center;
	}

	&__check {
		display: flex;
		gap: 10px;
		align-items: flex-start;
		margin: 8px 0;
	}

	&__fixed {
		margin: 12px 0;
	}

	&__aside-line {
		margin-top: 16px;
		padding: 10px 14px;
		border-inline-start: 4px solid var(--color-primary-element);
		background: var(--color-background-hover);
	}

	&__list {
		margin: 0;
		padding-inline-start: 18px;

		li {
			margin: 6px 0;
		}
	}

	&__created {
		margin: 8px 0;
	}
}
</style>
