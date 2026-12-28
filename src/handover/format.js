/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Words and times of the handover screens: type and status labels, the
 * detail and due line of a list row, durations and rotation reasons. The
 * server answers codes and ISO times; only this module turns them into text.
 *
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-see-every-handover-item-with-the-action-its-status-allows-req-hst-006
 */

import { translate as t } from '@nextcloud/l10n'

/** The V1 item types (REQ-PHO-012), in board order. */
export const HANDOVER_TYPES = ['api_key', 'client_secret', 'password', 'login']

/** The expiry choices in hours, default 7 days. */
export const EXPIRY_HOURS = [24, 168, 720]
export const DEFAULT_EXPIRY_HOURS = 168

/** Hours after a reveal before staff are reminded of a missing confirmation. */
export const STAFF_REMINDER_HOURS = 48

/**
 * The label of a handover item type.
 *
 * @param {string} type The type code.
 * @return {string}
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-v1-hands-over-only-api-keys-client-secrets-passwords-and-logins-req-pho-012
 */
export function typeLabel(type) {
	switch (type) {
		case 'api_key':
			return t('keepiq', 'API key')
		case 'client_secret':
			return t('keepiq', 'Client secret')
		case 'password':
			return t('keepiq', 'Password')
		case 'login':
			return t('keepiq', 'Login')
		case 'environment-login':
			return t('keepiq', 'Environment login')
		default:
			return String(type ?? '')
	}
}

/**
 * The label of a handover item status.
 *
 * @param {string} status The status code.
 * @return {string}
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-a-handover-item-moves-only-along-the-allowed-transitions-req-hst-001
 */
export function statusLabel(status) {
	switch (status) {
		case 'sent':
			return t('keepiq', 'Sent')
		case 'shown':
			return t('keepiq', 'Shown, not confirmed')
		case 'confirmed':
			return t('keepiq', 'Confirmed')
		case 'expired':
			return t('keepiq', 'Expired')
		case 'rotation_requested':
			return t('keepiq', 'Rotation requested')
		case 'revoked':
			return t('keepiq', 'Revoked')
		default:
			return String(status ?? '')
	}
}

/**
 * The badge variant of a status.
 *
 * @param {string} status The status code.
 * @return {string}
 * @spec exclude Presentation-only: maps a status to a badge colour.
 */
export function statusVariant(status) {
	switch (status) {
		case 'confirmed':
			return 'success'
		case 'expired':
		case 'rotation_requested':
			return 'warning'
		case 'shown':
			return 'info'
		default:
			return 'default'
	}
}

/**
 * An ISO time as short local date and time, or ''.
 *
 * @param {string|null|undefined} iso The ISO time.
 * @return {string}
 * @spec exclude Presentation-only formatter.
 */
export function when(iso) {
	if (!iso) {
		return ''
	}
	const date = new Date(iso)
	if (Number.isNaN(date.getTime())) {
		return String(iso)
	}
	return date.toLocaleString(undefined, {
		day: 'numeric',
		month: 'short',
		hour: '2-digit',
		minute: '2-digit',
	})
}

/**
 * An ISO time as a short local date, or ''.
 *
 * @param {string|null|undefined} iso The ISO time.
 * @return {string}
 * @spec exclude Presentation-only formatter.
 */
export function day(iso) {
	if (!iso) {
		return ''
	}
	const date = new Date(iso)
	if (Number.isNaN(date.getTime())) {
		return String(iso)
	}
	return date.toLocaleDateString(undefined, { day: 'numeric', month: 'short' })
}

/**
 * A duration as "x hours and y minutes", or "y minutes" under an hour.
 *
 * @param {number|null} seconds The duration in seconds.
 * @return {string} '' when there is no duration.
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-key-figures-cover-the-last-90-days-req-hst-007
 */
export function duration(seconds) {
	if (seconds === null || seconds === undefined || Number.isNaN(Number(seconds))) {
		return ''
	}
	const total = Math.max(0, Math.round(Number(seconds) / 60))
	const hours = Math.floor(total / 60)
	const minutes = total % 60
	if (hours === 0) {
		return t('keepiq', '{minutes} minutes', { minutes })
	}
	return t('keepiq', '{hours} hours and {minutes} minutes', { hours, minutes })
}

/**
 * The detail line of a list row: what happened last.
 *
 * @param {object} row The list row.
 * @return {string}
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-see-every-handover-item-with-the-action-its-status-allows-req-hst-006
 */
export function rowDetail(row) {
	switch (row.status) {
		case 'sent':
			return t('keepiq', 'not opened yet')
		case 'shown':
			return shownDetail(row)
		case 'confirmed':
			return confirmedDetail(row)
		case 'expired':
			return expiredDetail(row)
		case 'rotation_requested':
			return t('keepiq', 'the client asked for a new one')
		case 'revoked':
			return revokedDetail(row)
		default:
			return ''
	}
}

/**
 * The detail line of a shown row.
 *
 * @param {object} row The list row.
 * @return {string}
 */
function shownDetail(row) {
	return t('keepiq', 'shown {when} by {name}', {
		when: when(row.revealedAt),
		name: row.revealedByName || '',
	})
}

/**
 * The detail line of a confirmed row; a replaced one says so instead.
 *
 * @param {object} row The list row.
 * @return {string}
 */
function confirmedDetail(row) {
	if (row.replacedAt) {
		return t('keepiq', 'replaced on {day}', { day: day(row.replacedAt) })
	}
	return t('keepiq', 'confirmed {when} by {name}', {
		when: when(row.confirmedAt),
		name: row.confirmedByName || '',
	})
}

/**
 * The detail line of an expired row.
 *
 * @param {object} row The list row.
 * @return {string}
 */
function expiredDetail(row) {
	if (row.expireReason === 'key_unavailable') {
		return t('keepiq', 'the key could not be opened, send it again')
	}
	return t('keepiq', 'not opened in time')
}

/**
 * The detail line of a revoked row.
 *
 * @param {object} row The list row.
 * @return {string}
 */
function revokedDetail(row) {
	return t('keepiq', 'revoked {day}: {reason}', {
		day: day(row.revokedAt),
		reason: row.revokeReason || '',
	})
}

/**
 * The due line of a list row: what happens next, and when; '' when nothing does.
 *
 * @param {object} row The list row.
 * @return {string}
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-unconfirmed-and-unseen-items-are-reminded-once-req-hst-004
 */
export function rowDue(row) {
	if (row.status === 'sent') {
		return t('keepiq', 'expires {day}', { day: day(row.expiresAt) })
	}
	if (row.status === 'expired') {
		return t('keepiq', 'expired {day}', { day: day(row.expiresAt) })
	}
	if (row.status === 'shown' && row.confirmationRequired) {
		if (row.staffRemindedAt) {
			return t('keepiq', 'reminder sent {when}', {
				when: when(row.staffRemindedAt),
			})
		}
		const shown = Date.parse(row.revealedAt ?? '')
		if (!Number.isNaN(shown)) {
			const due = new Date(
				shown + STAFF_REMINDER_HOURS * 3600 * 1000,
			).toISOString()
			return t('keepiq', 'reminder {when}', { when: when(due) })
		}
	}
	return ''
}

/**
 * Whether a row's due line needs attention (expired, or a reminder within a day).
 *
 * @param {object} row The list row.
 * @param {number} now The current time in ms.
 * @return {boolean}
 * @spec exclude Presentation-only: emphasis of the due line.
 */
export function rowDueSoon(row, now = Date.now()) {
	if (row.status === 'expired') {
		return true
	}
	if (row.status === 'sent') {
		const expires = Date.parse(row.expiresAt ?? '')
		return !Number.isNaN(expires) && expires - now < 24 * 3600 * 1000
	}
	return false
}

/**
 * A rotation reason in words.
 *
 * @param {string} reason The reason code.
 * @return {string}
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-client-administrator-requests-rotation-of-a-received-item-req-crr-001
 */
export function reasonLabel(reason) {
	switch (reason) {
		case 'suspected_misuse':
			return t('keepiq', 'Suspected misuse')
		case 'person_left':
			return t('keepiq', 'Someone left')
		case 'lost':
			return t('keepiq', 'Lost')
		case 'periodic':
			return t('keepiq', 'Periodic replacement')
		case 'viewed_too_late':
			return t('keepiq', 'Viewed too late or expired')
		case 'other':
			return t('keepiq', 'Other')
		default:
			return String(reason ?? '')
	}
}

/**
 * A rotation urgency in words.
 *
 * @param {string} urgency The urgency code.
 * @return {string}
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-client-administrator-requests-rotation-of-a-received-item-req-crr-001
 */
export function urgencyLabel(urgency) {
	switch (urgency) {
		case 'today':
			return t('keepiq', 'Today, a short interruption is fine')
		case 'maintenance_window':
			return t('keepiq', 'In the next maintenance window')
		default:
			return String(urgency ?? '')
	}
}

/**
 * A rotation request state in words.
 *
 * @param {string} state The state code.
 * @return {string}
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
 */
export function requestStateLabel(state) {
	switch (state) {
		case 'open':
			return t('keepiq', 'Waiting for you')
		case 'in_progress':
			return t('keepiq', 'In progress')
		case 'handed_over':
			return t('keepiq', 'Handed over, waiting for confirmation')
		case 'declined':
			return t('keepiq', 'Declined')
		case 'closed':
			return t('keepiq', 'Closed')
		default:
			return String(state ?? '')
	}
}

/**
 * A remaining time until a deadline, as a duration; '' when past or none.
 *
 * @param {string|null} deadlineIso The deadline.
 * @param {number} now The current time in ms.
 * @return {string}
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-gets-a-deadline-from-the-clients-agreement-or-none-req-crr-003
 */
export function remaining(deadlineIso, now = Date.now()) {
	const deadline = Date.parse(deadlineIso ?? '')
	if (Number.isNaN(deadline) || deadline <= now) {
		return ''
	}
	return duration((deadline - now) / 1000)
}
