import { translate as t } from '@nextcloud/l10n'

/**
 * Human-readable, translatable labels for audit event types
 * (add-secret-audit-trail §5.6). Keyed by the dot-namespaced event_type the
 * backend records. English source strings are the i18n keys.
 *
 * @param {string} eventType The dot-namespaced event type.
 * @return {string} A human-readable, localized label.
 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-5.6
 */
export function auditEventLabel(eventType) {
	const labels = {
		...secretAndShareEventLabels(),
		...federatedShareEventLabels(),
		...federatedCopyEventLabels(),
		...requestAndSuiteEventLabels(),
		...applicationAndVaultEventLabels(),
		...handoverEventLabels(),
	}
	return labels[eventType] || eventType
}

/**
 * The labels of secret, folder, share and link share events.
 *
 * @return {object} Event type to localized label.
 */
function secretAndShareEventLabels() {
	return {
		...secretEventLabels(),
		...secretUseEventLabels(),
		...shareEventLabels(),
		...linkShareEventLabels(),
	}
}

/**
 * The labels of secret events.
 *
 * @return {object} Event type to localized label.
 */
function secretEventLabels() {
	return {
		'secret.created': t('keepiq', 'Secret created'),
		'secret.updated': t('keepiq', 'Secret updated'),
		'secret.read': t('keepiq', 'Secret read'),
		'secret.deleted': t('keepiq', 'Secret deleted'),
		'secret.trashed': t('keepiq', 'Secret moved to the trash'),
		'secret.restored': t('keepiq', 'Secret restored from the trash'),
		'secret.purged': t('keepiq', 'Secret deleted for good'),
		'secret.archived': t('keepiq', 'Secret archived'),
		'secret.unarchived': t('keepiq', 'Secret unarchived'),
		'secret.rotation_flagged': t('keepiq', 'Secret flagged for rotation'),
		'secret.rotation_dismissed': t('keepiq', 'Rotation flag dismissed'),
	}
}

/**
 * The label of the use of a use-only login.
 *
 * @return {object} Event type to localized label.
 */
function secretUseEventLabels() {
	return {
		'secret.used': t('keepiq', 'Secret used'),
	}
}

/**
 * The labels of folder and share events.
 *
 * @return {object} Event type to localized label.
 */
function shareEventLabels() {
	return {
		'folder.deleted_cascade': t('keepiq', 'Folder deleted with contents'),
		'share.granted': t('keepiq', 'Share granted'),
		'share.revoked': t('keepiq', 'Share revoked'),
		'share.quarantined': t('keepiq', 'Share quarantined'),
		'share.quarantine_released': t('keepiq', 'Quarantined share released'),
		'share.quarantine_dropped': t('keepiq', 'Quarantined share dropped'),
		'share.delegated': t('keepiq', 'Ownership delegated'),
		'share.delegation_reclaimed': t('keepiq', 'Delegation reclaimed'),
	}
}

/**
 * The labels of link share events.
 *
 * @return {object} Event type to localized label.
 */
function linkShareEventLabels() {
	return {
		...linkShareLifecycleLabels(),
		...linkShareDeliveryLabels(),
	}
}

/**
 * The labels of a link share's own lifecycle: created, used, revoked, deleted.
 *
 * @return {object} Event type to localized label.
 */
function linkShareLifecycleLabels() {
	return {
		'link_share.created': t('keepiq', 'Link share created'),
		'link_share.accessed': t('keepiq', 'Link share accessed'),
		'link_share.access_failed': t('keepiq', 'Link share access failed'),
		'link_share.revoked': t('keepiq', 'Link share revoked'),
		'link_share.auto_deleted': t('keepiq', 'Link share auto-deleted'),
	}
}

/**
 * The labels of delivering a link share to its recipient.
 *
 * @return {object} Event type to localized label.
 */
function linkShareDeliveryLabels() {
	return {
		'link_share.opened': t('keepiq', 'Link page opened'),
		'link_share.confirmed': t('keepiq', 'Receipt confirmed'),
		'link_share.resent': t('keepiq', 'Mail sent again'),
		'link_share.reminded': t('keepiq', 'Reminder sent'),
		'link_share.passphrase_read_out': t(
			'keepiq',
			'Passphrase read out by phone',
		),
	}
}

/**
 * The labels of events on secrets sent to or received from another organisation.
 *
 * @return {object} Event type to localized label.
 */
function federatedShareEventLabels() {
	return {
		...sentFederatedShareEventLabels(),
		...stoppedFederatedShareEventLabels(),
		...receivedFederatedShareEventLabels(),
	}
}

/**
 * The labels of events on secrets sent to another organisation.
 *
 * @return {object} Event type to localized label.
 */
function sentFederatedShareEventLabels() {
	return {
		'federated_share.sent': t('keepiq', 'Shared with another organisation'),
		'federated_share.updated': t(
			'keepiq',
			'Change sent to another organisation',
		),
		'federated_share.revoked': t(
			'keepiq',
			'Share with another organisation revoked',
		),
	}
}

/**
 * The labels of a share with another organisation that stopped, or a change it did not get.
 *
 * @return {object} Event type to localized label.
 */
function stoppedFederatedShareEventLabels() {
	return {
		'federated_share.suspended': t(
			'keepiq',
			'Sharing with another organisation stopped',
		),
		'federated_share.resumed': t(
			'keepiq',
			'Sharing with another organisation resumed',
		),
		'federated_share.failed': t(
			'keepiq',
			'Another organisation did not get a change',
		),
	}
}

/**
 * The labels of events on secrets received from another organisation.
 *
 * @return {object} Event type to localized label.
 */
function receivedFederatedShareEventLabels() {
	return {
		'federated_share.received': t(
			'keepiq',
			'Secret received from another organisation',
		),
		'federated_share.accepted': t(
			'keepiq',
			'Secret from another organisation accepted',
		),
	}
}

/**
 * The labels of events on the copies either side holds, and partner changes.
 *
 * @return {object} Event type to localized label.
 */
function federatedCopyEventLabels() {
	return {
		...heldFederatedCopyEventLabels(),
		...removedFederatedCopyEventLabels(),
		...partnerEventLabels(),
	}
}

/**
 * The labels of a secret from another organisation declined here, or its copy here updated.
 *
 * @return {object} Event type to localized label.
 */
function heldFederatedCopyEventLabels() {
	return {
		'federated_share.declined': t(
			'keepiq',
			'Secret from another organisation declined',
		),
		'federated_share.copy_updated': t(
			'keepiq',
			'Copy from another organisation updated',
		),
	}
}

/**
 * The labels of a copy removed: ours of another organisation's secret, or theirs of ours.
 *
 * @return {object} Event type to localized label.
 */
function removedFederatedCopyEventLabels() {
	return {
		'federated_share.copy_removed': t(
			'keepiq',
			'Copy from another organisation removed',
		),
		'federated_share.recipient_declined': t(
			'keepiq',
			'Recipient at another organisation removed their copy',
		),
	}
}

/**
 * The labels of events a partner organisation causes.
 *
 * @return {object} Event type to localized label.
 */
function partnerEventLabels() {
	return {
		'federated_share.recipient_resumed': t(
			'keepiq',
			'Recipient at another organisation restored their copy',
		),
		'federation_partner.value_fields_changed': t(
			'keepiq',
			'Another organisation changed the fields it stores',
		),
		'federation_partner.repinned': t(
			'keepiq',
			"Another organisation's root re-pinned",
		),
	}
}

/**
 * The labels of request and encryption suite events.
 *
 * @return {object} Event type to localized label.
 */
function requestAndSuiteEventLabels() {
	return {
		...requestEventLabels(),
		...suiteEventLabels(),
	}
}

/**
 * The labels of secret request events.
 *
 * @return {object} Event type to localized label.
 */
function requestEventLabels() {
	return {
		'request.created': t('keepiq', 'Secret request created'),
		'request.fulfilled': t('keepiq', 'Secret request fulfilled'),
		'request.re_requested': t('keepiq', 'Secret request re-requested'),
		'request.revoked': t('keepiq', 'Secret request revoked'),
	}
}

/**
 * The labels of encryption suite events.
 *
 * @return {object} Event type to localized label.
 */
function suiteEventLabels() {
	return {
		'suite.revoked': t('keepiq', 'Encryption suite revoked'),
		'suite.reinstated': t('keepiq', 'Encryption suite reinstated'),
		'suite.recovery_started': t('keepiq', 'Compromise recovery started'),
		'suite.recovery_completed': t('keepiq', 'Compromise recovery completed'),
		'suite.recovery_aborted': t('keepiq', 'Compromise recovery aborted'),
		'suite.migration_terminated': t(
			'keepiq',
			'Key rotation ended by a compromise revoke',
		),
		'suite.revoke_refused': t('keepiq', 'Encryption suite revoke refused'),
		'suite.compromise_contained': t('keepiq', 'Compromise containment recorded'),
	}
}

/**
 * The labels of key proof, application and vault events.
 *
 * @return {object} Event type to localized label.
 */
function applicationAndVaultEventLabels() {
	return {
		'key_proof.refused': t('keepiq', 'Master password proof refused'),
		'application.registered': t('keepiq', 'Application registered'),
		'application.approved': t('keepiq', 'Application approved'),
		'application.rejected': t('keepiq', 'Application rejected'),
		'application.deleted': t('keepiq', 'Application deleted'),
		'application.token_issued': t('keepiq', 'Application token issued'),
		'application.secret_retrieved': t('keepiq', 'Application secret retrieved'),
		'vault.exported': t('keepiq', 'Vault exported'),
		'vault.gdpr_exported': t('keepiq', 'GDPR data exported'),
		'vault.account_deleted': t('keepiq', 'Account data deleted'),
	}
}

/**
 * The labels of client credential handover events (portal-handover,
 * handover-receipt-and-status, client-rotation-request, handover-hardening;
 * lib/Event/Audit/AuditEventTypes.php).
 *
 * @return {object} Event type to localized label.
 */
function handoverEventLabels() {
	return {
		'handover.created': t('keepiq', 'Handover created'),
		'handover_item.revealed': t('keepiq', 'Handover item revealed'),
		'handover_item.reveal_failed': t('keepiq', 'Handover item reveal failed'),
		'handover_item.reveal_throttled': t(
			'keepiq',
			'Handover item reveal throttled',
		),
		'handover_item.confirmed': t('keepiq', 'Handover item receipt confirmed'),
		'handover_item.revoked': t('keepiq', 'Handover item revoked'),
		'handover_item.expired': t('keepiq', 'Handover item expired'),
		'handover_item.reminded': t('keepiq', 'Handover reminder sent'),
		'handover_item.resent': t('keepiq', 'Handover item sent again'),
		'handover_item.replaced': t('keepiq', 'Handover item replaced'),
		'rotation_request.created': t('keepiq', 'Rotation request created'),
		'rotation_request.added': t('keepiq', 'Secret added to a rotation request'),
		'rotation_request.step_recorded': t(
			'keepiq',
			'Rotation request step recorded',
		),
		'rotation_request.handed_over': t('keepiq', 'Rotation request handed over'),
		'rotation_request.declined': t('keepiq', 'Rotation request declined'),
		'rotation_request.closed': t('keepiq', 'Rotation request closed'),
		'handover_gate.changed': t('keepiq', 'Handover release gate changed'),
	}
}

/**
 * Every audit event type the admin filter offers.
 */
const AUDIT_EVENT_TYPES = [
	'secret.created',
	'secret.updated',
	'secret.read',
	'secret.deleted',
	'secret.trashed',
	'secret.restored',
	'secret.purged',
	'secret.archived',
	'secret.unarchived',
	'secret.rotation_flagged',
	'secret.rotation_dismissed',
	'folder.deleted_cascade',
	'share.granted',
	'share.revoked',
	'share.quarantined',
	'share.quarantine_released',
	'share.quarantine_dropped',
	'share.delegated',
	'share.delegation_reclaimed',
	'link_share.created',
	'link_share.accessed',
	'link_share.access_failed',
	'link_share.revoked',
	'link_share.auto_deleted',
	'link_share.opened',
	'link_share.confirmed',
	'link_share.resent',
	'link_share.reminded',
	'link_share.passphrase_read_out',
	'federated_share.sent',
	'federated_share.updated',
	'federated_share.revoked',
	'federated_share.suspended',
	'federated_share.resumed',
	'federated_share.failed',
	'federated_share.received',
	'federated_share.accepted',
	'federated_share.declined',
	'federated_share.copy_updated',
	'federated_share.copy_removed',
	'federated_share.recipient_declined',
	'federated_share.recipient_resumed',
	'federation_partner.value_fields_changed',
	'federation_partner.repinned',
	'request.created',
	'request.fulfilled',
	'request.re_requested',
	'request.revoked',
	'suite.revoked',
	'suite.reinstated',
	'suite.recovery_started',
	'suite.recovery_completed',
	'suite.recovery_aborted',
	'suite.migration_terminated',
	'suite.revoke_refused',
	'suite.compromise_contained',
	'key_proof.refused',
	'application.registered',
	'application.approved',
	'application.rejected',
	'application.deleted',
	'application.token_issued',
	'application.secret_retrieved',
	'vault.exported',
	'vault.gdpr_exported',
	'vault.account_deleted',
	'handover.created',
	'handover_item.revealed',
	'handover_item.reveal_failed',
	'handover_item.reveal_throttled',
	'handover_item.confirmed',
	'handover_item.revoked',
	'handover_item.expired',
	'handover_item.reminded',
	'handover_item.resent',
	'handover_item.replaced',
	'rotation_request.created',
	'rotation_request.added',
	'rotation_request.step_recorded',
	'rotation_request.handed_over',
	'rotation_request.declined',
	'rotation_request.closed',
	'handover_gate.changed',
]

/**
 * The full list of event types, for the admin filter dropdown.
 *
 * @return {Array<{id: string, label: string}>} Options sorted by label.
 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-5.6
 */
export function auditEventOptions() {
	return AUDIT_EVENT_TYPES.map((id) => ({ id, label: auditEventLabel(id) })).sort(
		(a, b) => a.label.localeCompare(b.label),
	)
}

/**
 * Render an actor for display, honoring the deleted-account marker.
 *
 * @param {object} entry An audit entry (actorType / actorId).
 * @return {string} A human-readable actor label.
 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-5.6
 */
export function auditActorLabel(entry) {
	if (entry.actorType === 'link_visitor') {
		return t('keepiq', 'Anonymous visitor')
	}
	if (entry.actorType === 'system') {
		return t('keepiq', 'System')
	}
	if (entry.actorType === 'portal_subject') {
		return t('keepiq', 'Client (portal)')
	}
	if (entry.actorId === 'deleted-account' || entry.actorId === null) {
		return t('keepiq', 'Deleted account')
	}
	return entry.actorId
}
