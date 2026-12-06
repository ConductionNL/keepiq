<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  Team-folder sharing dialog (team-folder-sharing §5.1/§5.2). Shares the
  selected folder as a team folder, manages its user/group membership,
  and runs the client fan-out with a cancellable progress bar. All
  encryption happens in the browser; the idempotent server upsert makes
  a cancelled run resumable via the "needs re-share" reconcile pass.

  @spec openspec/changes/team-folder-sharing/tasks.md#5.1
-->
<template>
	<CnDialog
		:name="t('keepiq', 'Team folder sharing')"
		:open="open"
		size="normal"
		@update:open="onUpdateOpen">
		<div class="team-folder-dialog" data-testid="team-folder-dialog">
			<NcNoteCard v-if="error" type="error" data-testid="team-folder-error">
				{{ error }}
			</NcNoteCard>

			<!-- Not shared yet: offer to share the folder. -->
			<div v-if="!teamFolder" class="team-folder-dialog__share">
				<p>
					{{
						t(
							'keepiq',
							'Share the folder "{name}" and every secret in it with your team. Members receive their own encrypted copies — no plaintext ever reaches the server.',
							{ name: folderName },
						)
					}}
				</p>
				<NcButton
					variant="primary"
					:disabled="busy"
					data-testid="team-folder-share"
					@click="onShareFolder">
					{{ t('keepiq', 'Share this folder') }}
				</NcButton>
			</div>

			<!-- Shared: membership management + fan-out state. -->
			<div v-else class="team-folder-dialog__members">
				<h4>{{ t('keepiq', 'Members') }}</h4>
				<ul
					v-if="members.length"
					class="team-folder-dialog__member-list"
					data-testid="team-folder-members">
					<li
						v-for="member in members"
						:key="member.id"
						class="team-folder-dialog__member">
						<component
							:is="
								member.memberType === 'group'
									? 'AccountGroup'
									: 'Account'
							"
							:size="18" />
						<span class="team-folder-dialog__member-name">{{
							member.memberId
						}}</span>
						<span
							v-if="member.useOnly"
							class="team-folder-dialog__badge"
							:data-testid="`team-folder-use-only-${member.memberId}`">
							{{ t('keepiq', 'Use only') }}
						</span>
						<span
							v-if="member.expiresAt"
							class="team-folder-dialog__badge"
							:data-testid="`team-folder-ends-${member.memberId}`">
							{{
								t('keepiq', 'Until {date}', {
									date: formatEndDate(member.expiresAt),
								})
							}}
						</span>
						<span
							v-if="member.addedBy"
							class="team-folder-dialog__added-by"
							:data-testid="`team-folder-added-by-${member.memberId}`">
							{{
								t('keepiq', 'Added by {user}', {
									user: member.addedBy,
								})
							}}
						</span>
						<!-- Permission grade (folder-permission-grades;
						     sharing-team-folder-manager-role D5): Viewer, Editor,
						     Manager. Only the owner makes or changes a manager, or
						     a membership that covers a manager (ownerOnlyMemberIds);
						     a manager sees those rows read-only, with the reason. -->
						<select
							class="team-folder-dialog__grade"
							:value="member.grade || 'read'"
							:disabled="busy || !canChangeMember(member)"
							:title="
								canChangeMember(member) ? undefined : ownerOnlyReason
							"
							:aria-label="
								t('keepiq', 'Role of {member}', {
									member: member.memberId,
								})
							"
							:aria-describedby="
								canChangeMember(member)
									? undefined
									: `team-folder-owner-only-${member.id}`
							"
							:data-testid="`team-folder-grade-${member.memberId}`"
							@change="onGradeChange(member, $event.target.value)">
							<option value="read">{{ t('keepiq', 'Viewer') }}</option>
							<option value="write">
								{{ t('keepiq', 'Editor') }}
							</option>
							<option
								v-if="isOwner || member.grade === 'manage'"
								value="manage">
								{{ t('keepiq', 'Manager') }}
							</option>
						</select>
						<span
							v-if="!canChangeMember(member)"
							:id="`team-folder-owner-only-${member.id}`"
							class="hidden-visually"
							:data-testid="`team-folder-owner-only-${member.memberId}`">
							{{ ownerOnlyReason }}
						</span>
						<NcButton
							v-if="canRemoveMember(member)"
							variant="tertiary"
							:aria-label="t('keepiq', 'Remove member')"
							:disabled="busy"
							:data-testid="`team-folder-remove-${member.memberId}`"
							@click="onRemoveMember(member)">
							<template #icon>
								<Close :size="18" />
							</template>
						</NcButton>
					</li>
				</ul>
				<p v-else class="team-folder-dialog__empty">
					{{ t('keepiq', 'No members yet — add a user or group below.') }}
				</p>

				<!-- Automatic confirmation (admin-auto-confirm-members §3.3):
				     who handed a member their copies when it was not the owner. -->
				<ul
					v-if="confirmations.length"
					class="team-folder-dialog__confirmed"
					data-testid="team-folder-confirmed">
					<li v-for="row in confirmations" :key="row.memberId">
						{{
							t('keepiq', '{member} got access from {confirmer}.', {
								member: row.memberId,
								confirmer: row.confirmerId,
							})
						}}
					</li>
				</ul>

				<div class="team-folder-dialog__add">
					<NcSelect
						v-model="newMemberType"
						class="team-folder-dialog__member-type"
						:options="memberTypeOptions"
						:reduce="(opt) => opt.value"
						:inputLabel="t('keepiq', 'Member type')"
						:clearable="false" />
					<!--
					  A picker with no free-text form, empty list included.
					  This is DELIBERATELY narrower than the server: membership
					  itself is not a file share, and assertMemberAddable asks
					  only that the user exists and is not the owner. The point
					  of the list is the narrowing — a member with no active
					  suite has no public key to encrypt their copies to, so
					  offering ids the instance's own sharee search does not
					  vouch for would defeat what the picker is for. On a
					  hardened instance (user enumeration off,
					  share-with-group-members-only) that set is small, and
					  small is the intent.

					  Both lists come from the SERVER's own directory, one
					  request per keystroke-burst, because neither is small
					  enough to hold locally: groups from the provisioning API,
					  users from Nextcloud's sharee search narrowed by keepiq's
					  shareability probe.
					-->
					<NcSelect
						class="team-folder-dialog__member-input"
						:modelValue="newMemberId === '' ? null : newMemberId"
						:options="memberCandidates"
						label="label"
						:reduce="(option) => option.id"
						:inputLabel="memberIdLabel"
						:loading="candidatesLoading"
						:disabled="busy"
						:error="candidatesError !== null"
						:helperText="candidatesError ?? ''"
						data-testid="team-folder-member-select"
						@update:modelValue="newMemberId = $event ?? ''"
						@search="onCandidateSearch" />
					<NcButton
						class="team-folder-dialog__add-button"
						variant="secondary"
						:disabled="busy || newMemberId === ''"
						data-testid="team-folder-add-member"
						@click="onAddMember">
						{{ t('keepiq', 'Add member') }}
					</NcButton>
				</div>
				<ShareRestrictionFields
					v-model="newRestriction"
					data-testid="team-folder-new-restriction" />

				<NcNoteCard
					v-if="skippedSecrets.length > 0"
					type="warning"
					data-testid="team-folder-skipped">
					{{
						t(
							'keepiq',
							'You hold no copy of these secrets, so the new members did not get them yet. The owner can share them: {names}',
							{ names: skippedSecrets.join(', ') },
						)
					}}
				</NcNoteCard>
				<NcNoteCard
					v-if="refusedSecrets.length > 0"
					type="warning"
					data-testid="team-folder-refused">
					{{
						t(
							'keepiq',
							'These secrets hold a one-time code or passkeys that this version of Keepiq cannot copy yet, so the new members did not get them: {names}',
							{ names: refusedSecrets.join(', ') },
						)
					}}
				</NcNoteCard>

				<!-- Fan-out progress (§5.1): chunked, cancellable, resumable. -->
				<div
					v-if="fanOut.running || pendingCount > 0"
					class="team-folder-dialog__fanout">
					<NcNoteCard
						v-if="!fanOut.running && pendingCount > 0 && autoConfirm"
						type="info"
						data-testid="team-folder-waiting-confirmer">
						{{
							t(
								'keepiq',
								'Waiting for a member with write access to open Keepiq. You can also share now.',
							)
						}}
					</NcNoteCard>
					<NcNoteCard
						v-if="!fanOut.running && pendingCount > 0"
						type="warning"
						data-testid="team-folder-needs-reshare">
						{{
							n(
								'keepiq',
								'%n secret copy still needs to be encrypted and shared.',
								'%n secret copies still need to be encrypted and shared.',
								pendingCount,
							)
						}}
					</NcNoteCard>
					<!-- Per-member approval (keepiq#747): share with one waiting
					     member and hold the others back; "Encrypt and share
					     now" below still shares with everyone. -->
					<ul
						v-if="!fanOut.running && pendingMembers.length > 0"
						class="team-folder-dialog__pending"
						data-testid="team-folder-pending-members">
						<li v-for="memberId in pendingMembers" :key="memberId">
							<span class="team-folder-dialog__member-name">{{
								memberId
							}}</span>
							<NcButton
								v-if="canApprove(memberId)"
								variant="secondary"
								:aria-label="
									t('keepiq', 'Approve {member}', {
										member: memberId,
									})
								"
								:disabled="busy"
								:data-testid="`team-folder-approve-${memberId}`"
								@click="onApproveMember(memberId)">
								{{ t('keepiq', 'Approve') }}
							</NcButton>
						</li>
					</ul>
					<NcProgressBar
						v-if="fanOut.running"
						:value="progressPercent"
						size="medium"
						data-testid="team-folder-progress" />
					<div class="team-folder-dialog__fanout-actions">
						<NcButton
							v-if="fanOut.running"
							variant="tertiary"
							data-testid="team-folder-cancel-fanout"
							@click="store.cancelFanOut()">
							{{ t('keepiq', 'Cancel') }}
						</NcButton>
						<NcButton
							v-else
							variant="primary"
							:disabled="busy"
							data-testid="team-folder-run-fanout"
							@click="onRunFanOut">
							{{ t('keepiq', 'Encrypt and share now') }}
						</NcButton>
					</div>
				</div>

				<div v-if="isOwner" class="team-folder-dialog__danger">
					<NcButton
						variant="error"
						:disabled="busy"
						data-testid="team-folder-unshare"
						@click="onUnshare">
						{{ t('keepiq', 'Stop sharing this folder') }}
					</NcButton>
				</div>
			</div>
		</div>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { getCurrentUser } from '@nextcloud/auth'
import {
	NcButton,
	NcNoteCard,
	NcProgressBar,
	NcSelect,
} from '@nextcloud/vue'
import Account from 'vue-material-design-icons/Account.vue'
import AccountGroup from 'vue-material-design-icons/AccountGroup.vue'
import Close from 'vue-material-design-icons/Close.vue'
import ShareRestrictionFields from '../components/share/ShareRestrictionFields.vue'
import { fetchPolicy } from '../policy/policy.js'
import { useGroupStore } from '../store/modules/group.js'
import { useShareStore } from '../store/modules/share.js'
import { useTeamFolderStore } from '../store/modules/teamFolder.js'
import { restrictionPayload } from '../utils/shareRestriction.js'
import {
	isShareScanPending,
	shareScanPendingText,
} from '../utils/shareScanPending.js'

/**
 * How long a candidate search waits after the last keystroke.
 *
 * Every term is a real server round-trip — two of them for users, whose
 * shareability is probed after the sharee search — and the picker filters what
 * it already has in the meantime, so there is nothing to gain from querying
 * every character.
 *
 * @type {number}
 */
const CANDIDATE_SEARCH_DEBOUNCE_MS = 300

export default {
	name: 'TeamFolderDialog',
	components: {
		NcButton,
		CnDialog,
		NcNoteCard,
		NcProgressBar,
		NcSelect,
		Account,
		AccountGroup,
		Close,
		ShareRestrictionFields,
	},

	props: {
		open: {
			type: Boolean,
			default: false,
		},

		folderId: {
			type: String,
			default: null,
		},

		folderName: {
			type: String,
			default: '',
		},
	},

	emits: ['update:open'],
	data() {
		return {
			busy: false,
			error: null,
			newMemberType: 'user',
			newMemberId: '',
			/** Use-only and end date for the member being added. */
			newRestriction: { useOnly: false, endDate: '' },
			/** Folder secrets the last fan-out skipped: this user holds no copy. */
			skippedSecrets: [],
			/** Folder secrets the server would not copy: their one-time code or passkeys cannot be copied yet. */
			refusedSecrets: [],
			pendingCount: 0,
			/** Members still waiting for their copies, one Approve button each (keepiq#747). */
			pendingMembers: [],
			/** Member user id to the colleague who confirmed them (admin-auto-confirm-members §3.3). */
			confirmedBy: {},
			/** Whether the admin switched automatic confirmation on. */
			autoConfirm: false,
			/** Pending candidate search, so keystrokes coalesce into one call. */
			candidateSearchTimer: null,
		}
	},

	computed: {
		/**
		 * @spec exclude Store-ref passthrough: returns a Pinia store with no domain logic.
		 */
		store() {
			return useTeamFolderStore()
		},

		/**
		 * Members confirmed by a colleague, for the dialog list.
		 *
		 * @return {Array<{memberId: string, confirmerId: string}>}
		 * @spec openspec/specs/team-folder-auto-confirm/spec.md#requirement-an-unlocked-confirmers-browser-confirms-without-a-click
		 */
		confirmations() {
			return Object.entries(this.confirmedBy ?? {}).map(
				([memberId, confirmerId]) => ({ memberId, confirmerId }),
			)
		},

		/**
		 * @spec exclude Trivial lookup: resolves the folder id to its team-folder record in the store.
		 */
		teamFolder() {
			return this.folderId ? this.store.byFolderId(this.folderId) : null
		},

		/**
		 * Whether the current user owns this team folder.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
		 */
		isOwner() {
			const uid = getCurrentUser()?.uid ?? null
			return (
				this.teamFolder !== null && (this.teamFolder.ownerId ?? uid) === uid
			)
		},

		/**
		 * @spec exclude Presentation getter: reads the member list off the team folder for rendering.
		 */
		members() {
			return this.teamFolder?.members ?? []
		},

		/**
		 * Why a manager sees a membership's role read-only.
		 *
		 * @return {string}
		 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
		 */
		ownerOnlyReason() {
			return this.t(
				'keepiq',
				'Only the owner can change a manager, or a membership that covers a manager.',
			)
		},

		/**
		 * @spec exclude Store-state passthrough: exposes the fan-out progress object for display.
		 */
		fanOut() {
			return this.store.fanOut
		},

		/**
		 * @spec exclude Presentation-only: turns fan-out done/total into a progress-bar percentage.
		 */
		progressPercent() {
			if (this.fanOut.total === 0) {
				return 0
			}
			return Math.round((this.fanOut.done / this.fanOut.total) * 100)
		},

		/**
		 * The two membership kinds a team folder accepts: a Nextcloud user or
		 * a Nextcloud group.
		 *
		 * @return {Array<{label: string, value: string}>}
		 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-share-a-folder-as-a-team-folder
		 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-membership-propagation-with-group-membership
		 */
		memberTypeOptions() {
			return [
				{ label: this.t('keepiq', 'User'), value: 'user' },
				{ label: this.t('keepiq', 'Group'), value: 'group' },
			]
		},

		/**
		 * The label for the member-id control, which names whichever kind of
		 * member the type selector is on.
		 *
		 * @return {string}
		 * @spec exclude Presentation — a control label; the membership it
		 *   labels is specified on onAddMember().
		 */
		memberIdLabel() {
			return this.newMemberType === 'group'
				? this.t('keepiq', 'Group ID')
				: this.t('keepiq', 'User ID')
		},

		/**
		 * The members the control can offer, as `{ id, label }` options.
		 *
		 * The label is what a picker has to show and the id is what is
		 * submitted: on an LDAP or SSO instance a user id is a GUID, so a list
		 * of raw ids would be a list nobody can read. Groups have no display
		 * name and carry their id as the label.
		 *
		 * The two kinds come from different places because they ARE different:
		 * a user must hold an active encryption suite before a secret can be
		 * encrypted to them, so those are the sharee search narrowed by the
		 * shareability probe (share.searchShareableRecipients); a group holds
		 * no key of its own — its members are resolved and key-checked when
		 * the fan-out runs — so those are simply the server's groups.
		 *
		 * Existing members are removed: re-adding one is at best a no-op, and
		 * a list that offers it invites the attempt.
		 *
		 * @return {Array<{id: string, label: string}>} Selectable members.
		 *
		 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-share-a-folder-as-a-team-folder
		 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-membership-propagation-with-group-membership
		 */
		memberCandidates() {
			const isGroup = this.newMemberType === 'group'
			const taken = new Set(
				this.members
					.filter((member) => (member.memberType === 'group') === isGroup)
					.map((member) => member.memberId),
			)
			const candidates = isGroup
				? useGroupStore().groups
				: useShareStore().shareableRecipients

			return candidates.filter((candidate) => !taken.has(candidate.id))
		},

		/**
		 * Whether a candidate lookup is in flight, so the picker can say so
		 * rather than looking momentarily empty.
		 *
		 * @return {boolean}
		 * @spec exclude Presentation — a spinner flag read off the stores that
		 *   own the lookups.
		 */
		candidatesLoading() {
			return this.newMemberType === 'group'
				? useGroupStore().loading
				: useShareStore().candidatesLoading
		},

		/**
		 * The text under the picker when the lookup itself failed, or `null`.
		 *
		 * An empty picker has three meanings — the directory said "nobody
		 * matches", the request 500'd, or the OCS call was refused — and the
		 * first is the only one the picker can say by itself. This is the
		 * quiet channel for the other two: the membership list on screen is
		 * still correct, so this must not become an error card that replaces
		 * it. The store's own message is not shown; it is untranslated and
		 * says nothing the user can act on.
		 *
		 * @return {string|null}
		 * @spec exclude Presentation — a helper line read off the stores that
		 *   own the lookups.
		 */
		candidatesError() {
			const failed =
				this.newMemberType === 'group'
					? useGroupStore().candidatesError
					: useShareStore().candidatesError

			return failed === null
				? null
				: this.t('keepiq', 'Could not reach the directory')
		},
	},

	watch: {
		/**
		 * @param {boolean} isOpen Whether the dialog is open.
		 *
		 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-share-a-folder-as-a-team-folder
		 */
		open(isOpen) {
			if (isOpen) {
				this.error = null
				this.refresh()
			}
		},

		/**
		 * A user id is not a group id. Keeping the old value across a type
		 * switch offered to add "bob" as a group — accepted by the field,
		 * refused by the server, and confusing in between.
		 *
		 * @spec exclude Input hygiene — which pair may be added is specified
		 *   on onAddMember(), and the server validates it regardless.
		 */
		newMemberType() {
			this.newMemberId = ''
		},
	},

	/**
	 * Drop the pending candidate search, so one that lands after the dialog is
	 * gone cannot write into a store nothing is reading — or hold this
	 * component alive until it does.
	 *
	 * @spec exclude Lifecycle teardown — clears one timer; the search it would
	 *   have run is specified on onCandidateSearch().
	 */
	beforeUnmount() {
		clearTimeout(this.candidateSearchTimer)
	},

	methods: {
		/**
		 * Hand the dialog's own close back to the host that owns `open`.
		 *
		 * @param {boolean} value The requested open state.
		 *
		 * @spec exclude Presentation — re-emits one prop; what the dialog does
		 *   while open is specified on refresh().
		 */
		onUpdateOpen(value) {
			this.$emit('update:open', value)
		},

		/**
		 * Refresh the team-folder list, the pending reconcile count, who
		 * confirmed whom and whether automatic confirmation is on.
		 *
		 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-share-a-folder-as-a-team-folder
		 * @spec openspec/specs/team-folder-auto-confirm/spec.md#requirement-an-unlocked-confirmers-browser-confirms-without-a-click
		 */
		async refresh() {
			// Best-effort and deliberately not awaited into the error path: who
			// can be offered as a member is a convenience, while the team
			// folder itself is the dialog's subject. A failure in either must
			// not replace the membership list with an error — the stores record
			// it, and the picker's own helper line says so.
			useShareStore()
				.searchShareableRecipients()
				.catch(() => {})
			useGroupStore()
				.fetchGroups()
				.catch(() => {})

			try {
				await this.store.fetchTeamFolders()
				if (this.teamFolder) {
					const state = await this.store.reconcile(this.teamFolder.id)
					this.pendingCount = (state.missing ?? []).length
					this.pendingMembers = [
						...new Set((state.missing ?? []).map((pair) => pair.userId)),
					]
					this.confirmedBy = state.confirmedBy ?? {}
					this.autoConfirm =
						(await fetchPolicy())?.team_folder_auto_confirm === true
				}
			} catch (e) {
				this.error =
					e?.message || this.t('keepiq', 'Failed to load team folder')
			}
		},

		/**
		 * Share this folder as a team folder — the step that has to happen
		 * before there is any membership to manage.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-share-a-folder-as-a-team-folder
		 */
		async onShareFolder() {
			this.busy = true
			this.error = null
			try {
				await this.store.shareFolder(this.folderId)
			} catch (e) {
				this.error = e?.response?.data?.message || e?.message
			} finally {
				this.busy = false
			}
		},

		/**
		 * Re-run the candidate search as the user types in the picker.
		 *
		 * Both directories page — the provisioning API by GROUP_PAGE_SIZE, the
		 * sharee search by the instance's own autocomplete limit — so on any
		 * sizeable instance the answer to "why is my colleague not in the
		 * list" has to be "keep typing" rather than "scroll". Which is also
		 * why this cannot be a local filter over one initial fetch.
		 *
		 * @param {string} term The current search term.
		 *
		 * @return {void}
		 *
		 * @spec openspec/specs/user-sharing/spec.md#requirement-recipient-shareability-lookup
		 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-membership-propagation-with-group-membership
		 */
		onCandidateSearch(term) {
			clearTimeout(this.candidateSearchTimer)

			// vue-select clears its search text when an option is picked and
			// re-emits `search` with '', so without this the list resets to
			// page 1 about 300 ms after every member added.
			if (term === '') {
				return
			}

			const isGroup = this.newMemberType === 'group'

			this.candidateSearchTimer = setTimeout(() => {
				const search = isGroup
					? useGroupStore().fetchGroups(term)
					: useShareStore().searchShareableRecipients(term)
				search.catch(() => {})
			}, CANDIDATE_SEARCH_DEBOUNCE_MS)
		},

		/**
		 * Add a member with its use-only flag and end date, then run the
		 * fan-out for the new member.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-10-04-sharing-use-only-and-expiring-shares/tasks.md#task-2.2
		 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-inherited-access-on-add-revoked-on-removal
		 */
		async onAddMember() {
			this.busy = true
			this.error = null
			try {
				await this.store.addMember(
					this.teamFolder.id,
					this.newMemberType,
					this.newMemberId,
					restrictionPayload(this.newRestriction),
				)
				this.newMemberId = ''
				this.newRestriction = { useOnly: false, endDate: '' }
				await this.refresh()
				// New members mean new missing pairs — run the fan-out now.
				await this.onRunFanOut()
			} catch (e) {
				this.error = e?.response?.data?.message || e?.message
			} finally {
				this.busy = false
			}
		},

		/**
		 * A member's end date as a local date.
		 *
		 * @param {string} iso The end date (ISO 8601).
		 * @return {string}
		 * @spec openspec/changes/archive/2026-10-04-sharing-use-only-and-expiring-shares/tasks.md#task-2.3
		 */
		formatEndDate(iso) {
			const date = new Date(iso)
			return Number.isNaN(date.getTime()) ? iso : date.toLocaleDateString()
		},

		/**
		 * Whether the current user may change this member's role: the owner
		 * any member, a manager anyone below manager, except a row the server
		 * lists as the owner's to set (one that covers a manager).
		 *
		 * @param {object} member The membership row.
		 * @return {boolean}
		 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
		 */
		canChangeMember(member) {
			if (this.isOwner) {
				return true
			}
			const ownerOnly = this.teamFolder?.ownerOnlyMemberIds ?? []
			return member.grade !== 'manage' && !ownerOnly.includes(member.id)
		},

		/**
		 * Whether the current user may approve a waiting member: anyone who
		 * manages the folder, except a manager approving themselves, which
		 * the owner does (the server refuses it too).
		 *
		 * @param {string} memberId The waiting member's user id.
		 * @return {boolean}
		 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
		 */
		canApprove(memberId) {
			if (this.isOwner) {
				return true
			}
			const uid = getCurrentUser()?.uid ?? ''
			return memberId.toLowerCase() !== uid.toLowerCase()
		},

		/**
		 * Whether the current user may remove this member: the owner any
		 * member, a manager anyone below manager (removing only narrows
		 * access, so a row that covers a manager may go) and themselves
		 * (leaving).
		 *
		 * @param {object} member The membership row.
		 * @return {boolean}
		 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
		 */
		canRemoveMember(member) {
			if (this.isOwner || member.grade !== 'manage') {
				return true
			}
			return (
				member.memberType === 'user'
				&& member.memberId === (getCurrentUser()?.uid ?? null)
			)
		},

		/**
		 * @param {object} member The member row.
		 *
		 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-inherited-access-on-add-revoked-on-removal
		 */
		async onRemoveMember(member) {
			this.busy = true
			this.error = null
			try {
				await this.store.removeMember(this.teamFolder.id, member.id)
				await this.refresh()
			} catch (e) {
				this.error = this.failureText(e)
			} finally {
				this.busy = false
			}
		},

		/**
		 * Change a membership's permission grade (owner-only; no
		 * ciphertext is touched — folder-permission-grades §4.1).
		 *
		 * @param {object} member The membership row.
		 * @param {string} grade The new grade ('read'|'write').
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-team-folder-membership-carries-a-read-write-or-manage-grade
		 */
		async onGradeChange(member, grade) {
			this.busy = true
			this.error = null
			try {
				await this.store.setMemberGrade(this.teamFolder.id, member.id, grade)
				await this.refresh()
			} catch (e) {
				this.error = e?.response?.data?.message || e?.message
			} finally {
				this.busy = false
			}
		},

		/**
		 * Approve one waiting member: share their copies and hold the other
		 * waiting members back (keepiq#747).
		 *
		 * @param {string} memberId The member to approve.
		 * @return {Promise<void>}
		 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-approve-one-waiting-member
		 */
		async onApproveMember(memberId) {
			this.busy = true
			this.error = null
			this.refusedSecrets = []
			try {
				const result = await this.store.approveMember(
					this.teamFolder.id,
					memberId,
				)
				this.refusedSecrets = result?.refused ?? []
				await this.refresh()
			} catch (e) {
				this.error = e?.response?.data?.message || e?.message
			} finally {
				this.busy = false
			}
		},

		/**
		 * Encrypt and share the copies the reconcile pass found missing.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-inherited-access-on-add-revoked-on-removal
		 */
		async onRunFanOut() {
			this.error = null
			this.skippedSecrets = []
			this.refusedSecrets = []
			try {
				const result = await this.store.runFanOut(this.teamFolder.id)
				this.skippedSecrets = result?.skipped ?? []
				this.refusedSecrets = result?.refused ?? []
				await this.refresh()
			} catch (e) {
				this.error = e?.response?.data?.message || e?.message
			}
		},

		/**
		 * The text for a failed removal or unshare: the translated
		 * share-scan-pending text for a 409 that waits for the share
		 * quarantine scan, else the server's message.
		 *
		 * @param {Error|object} e The thrown error.
		 * @return {string|undefined}
		 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
		 */
		failureText(e) {
			if (isShareScanPending(e)) {
				return shareScanPendingText()
			}
			return e?.response?.data?.message || e?.message
		},

		/**
		 * Stop sharing the folder, which revokes every derived copy with it.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-share-a-folder-as-a-team-folder
		 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-inherited-access-on-add-revoked-on-removal
		 */
		async onUnshare() {
			this.busy = true
			this.error = null
			try {
				await this.store.unshareFolder(this.teamFolder.id)
				this.$emit('update:open', false)
			} catch (e) {
				this.error = this.failureText(e)
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.team-folder-dialog {
	display: flex;
	flex-direction: column;
	gap: 16px;
	padding: 4px 0 12px;
}

.team-folder-dialog__member-list {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.team-folder-dialog__member {
	display: flex;
	align-items: center;
	gap: 8px;
}

.team-folder-dialog__member-name {
	flex: 1;
}

.team-folder-dialog__added-by {
	color: var(--color-text-maxcontrast);
	font-size: 12px;
}

.team-folder-dialog__badge {
	padding: 0 8px;
	border-radius: var(--border-radius-pill, 12px);
	background: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
	font-size: 12px;
}

/*
 * One row: type, member, Add. It still WRAPS — below ~512px the dialog goes
 * full-width and there is no room for three — but it no longer wraps on a
 * desktop dialog, where it used to leave the button stranded on its own line
 * under two half-width pickers.
 */
.team-folder-dialog__add {
	display: flex;
	align-items: flex-end;
	gap: 8px;
	flex-wrap: wrap;
}

/*
 * NcSelect ships `min-width: 260px`, so two of them could not share a 600px
 * dialog with a button. Neither holds anything long — "User"/"Group" and an
 * id — so the row's own flex sizing decides instead. The selector carries the
 * library's three classes because that is what its rule has, and a single
 * scoped class would lose the cascade to it.
 */
.team-folder-dialog__add :deep(.nc-select.v-select.select) {
	min-width: 0;
}

/* Wide enough for the floating label, which sits INSIDE the control (NcSelect
   passes inputLabel to the search field, not to an external label). */
.team-folder-dialog__member-type {
	flex: 0 0 10rem;
}

.team-folder-dialog__member-input {
	flex: 1 1 10rem;
	min-width: 0;
}

/*
 * NcSelect carries its own bottom margin, so a bottom-aligned row puts the
 * pickers' control boxes one grid baseline above the row's edge. The button
 * takes the same offset, which is what actually lines the three bottoms up.
 */
.team-folder-dialog__add-button {
	flex: 0 0 auto;
	margin-block-end: var(--default-grid-baseline, 4px);
}

.team-folder-dialog__fanout {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.team-folder-dialog__pending {
	display: flex;
	flex-direction: column;
	gap: 4px;
	margin: 0;
	padding: 0;
	list-style: none;
}

.team-folder-dialog__pending li {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 8px;
}

.team-folder-dialog__fanout-actions {
	display: flex;
	justify-content: flex-end;
}

.team-folder-dialog__danger {
	border-top: 1px solid var(--color-border, #ddd);
	padding-top: 12px;
	display: flex;
	justify-content: flex-end;
}

.team-folder-dialog__empty {
	color: var(--color-text-maxcontrast, #777);
}
</style>
