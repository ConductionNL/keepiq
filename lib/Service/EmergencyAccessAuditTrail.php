<?php

/**
 * Keepiq Emergency Access Audit Trail
 *
 * The single writer of break-glass audit entries (add-emergency-access,
 * design D8). Every emergency-access transition is recorded through this
 * class with a non-sensitive actor/object reference only — the recovery
 * envelope and any key material NEVER enter an audit entry, and keeping the
 * event shapes in one file is what makes that guarantee checkable.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use OCA\Keepiq\Db\EmergencyContact;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * Emits the typed audit events of the emergency-access lifecycle.
 */
class EmergencyAccessAuditTrail {
	/**
	 * The object type used in audit entries for the emergency-access relation.
	 *
	 * @var string
	 */
	public const OBJECT_TYPE = 'emergency_access';

	/**
	 * Constructor for EmergencyAccessAuditTrail.
	 *
	 * @param IEventDispatcher $eventDispatcher The typed-event dispatcher (audit)
	 * @param AuditEventFactory $auditEvents The audit-event factory
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only — no domain logic.
	 */
	public function __construct(
		private IEventDispatcher $eventDispatcher,
		private AuditEventFactory $auditEvents = new AuditEventFactory(),
	) {
	}//end __construct()

	/**
	 * Record that a grantor designated (or re-established) a grantee.
	 *
	 * @param EmergencyContact $contact The saved relationship: its grantor, grantee, id, access level and wait period
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-emergency-access/specs/emergency-access/spec.md#requirement-designate-emergency-contact
	 */
	public function recordGranted(EmergencyContact $contact): void {
		$this->eventDispatcher->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $contact->getGrantorUserId(),
				objectType: self::OBJECT_TYPE,
				objectId: (string)$contact->getId(),
				objectName: $contact->getGranteeUserId(),
				eventType: AuditEventTypes::EMERGENCY_ACCESS_GRANTED,
				metadata: [
					...$this->relationOf(contact: $contact),
					'accessLevel' => $contact->getAccessLevel(),
					'waitPeriodDays' => $contact->getWaitPeriodDays(),
				],
			)
		);
	}//end recordGranted()

	/**
	 * Record that a granted contact was carried to the new key in a rotation.
	 *
	 * @param EmergencyContact $contact     The carried contact: its grantor (the rotating owner), grantee, id, and the suite its new envelope escrows
	 * @param string           $fromSuiteId The suite rotated away from
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-emergency-access/specs/emergency-access/spec.md#requirement-designate-emergency-contact
	 */
	public function recordCarried(EmergencyContact $contact, string $fromSuiteId): void {
		$this->eventDispatcher->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $contact->getGrantorUserId(),
				objectType: self::OBJECT_TYPE,
				objectId: (string)$contact->getId(),
				objectName: $contact->getGranteeUserId(),
				eventType: AuditEventTypes::EMERGENCY_ACCESS_CARRIED,
				metadata: [...$this->relationOf(contact: $contact), 'fromSuiteId' => $fromSuiteId, 'toSuiteId' => $contact->getGrantorSuiteId()],
			)
		);
	}//end recordCarried()

	/**
	 * Record that a grantor revoked an emergency contact.
	 *
	 * @param EmergencyContact $contact The relationship: its grantor, grantee and id
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-emergency-access/specs/emergency-access/spec.md#requirement-revoke-emergency-contact
	 */
	public function recordRevoked(EmergencyContact $contact): void {
		$this->eventDispatcher->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $contact->getGrantorUserId(),
				objectType: self::OBJECT_TYPE,
				objectId: (string)$contact->getId(),
				objectName: $contact->getGranteeUserId(),
				eventType: AuditEventTypes::EMERGENCY_ACCESS_REVOKED,
				metadata: $this->relationOf(contact: $contact),
			)
		);
	}//end recordRevoked()

	/**
	 * Record that a grantee initiated a break-glass request; the wait period now runs.
	 *
	 * @param EmergencyContact $contact The requested relationship: its grantor, grantee, id and wait period
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-emergency-access/specs/emergency-access/spec.md#requirement-break-glass-request-and-wait-timer
	 */
	public function recordRequested(EmergencyContact $contact): void {
		$this->eventDispatcher->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $contact->getGranteeUserId(),
				objectType: self::OBJECT_TYPE,
				objectId: (string)$contact->getId(),
				objectName: $contact->getGranteeUserId(),
				eventType: AuditEventTypes::EMERGENCY_ACCESS_REQUESTED,
				metadata: [...$this->relationOf(contact: $contact), 'waitPeriodDays' => $contact->getWaitPeriodDays()],
			)
		);
	}//end recordRequested()

	/**
	 * Record that a grantor vetoed a pending break-glass request.
	 *
	 * @param EmergencyContact $contact The relationship: its grantor, grantee and id
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-emergency-access/specs/emergency-access/spec.md#requirement-grantor-decline-veto
	 */
	public function recordDeclined(EmergencyContact $contact): void {
		$this->eventDispatcher->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $contact->getGrantorUserId(),
				objectType: self::OBJECT_TYPE,
				objectId: (string)$contact->getId(),
				objectName: $contact->getGranteeUserId(),
				eventType: AuditEventTypes::EMERGENCY_ACCESS_DECLINED,
				metadata: $this->relationOf(contact: $contact),
			)
		);
	}//end recordDeclined()

	/**
	 * Record that a grantee actually fetched the recovery envelope.
	 *
	 * @param EmergencyContact $contact The relationship: its grantor, grantee and id
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-emergency-access/specs/emergency-access/spec.md#requirement-approval-by-timeout-and-grantee-view-access
	 */
	public function recordAccessed(EmergencyContact $contact): void {
		$this->eventDispatcher->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $contact->getGranteeUserId(),
				objectType: self::OBJECT_TYPE,
				objectId: (string)$contact->getId(),
				objectName: $contact->getGranteeUserId(),
				eventType: AuditEventTypes::EMERGENCY_ACCESS_ACCESSED,
				metadata: $this->relationOf(contact: $contact),
			)
		);
	}//end recordAccessed()

	/**
	 * Record the system-actor approval of a request whose wait period elapsed.
	 *
	 * @param EmergencyContact $contact The relationship: its grantor, grantee and id
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-emergency-access/specs/emergency-access/spec.md#requirement-approval-by-timeout-and-grantee-view-access
	 */
	public function recordApproved(EmergencyContact $contact): void {
		$this->eventDispatcher->dispatchTyped(
			$this->auditEvents->forSystem(
				objectType: self::OBJECT_TYPE,
				objectId: (string)$contact->getId(),
				objectName: $contact->getGranteeUserId(),
				eventType: AuditEventTypes::EMERGENCY_ACCESS_APPROVED,
				metadata: $this->relationOf(contact: $contact),
			)
		);
	}//end recordApproved()

	/**
	 * Record that an envelope was invalidated or cleared by a key change.
	 *
	 * @param EmergencyContact $contact The relationship: its grantor, grantee and id
	 * @param string           $reason  The invalidation reason tag
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-emergency-access/specs/emergency-access/spec.md#requirement-envelope-invalidation-on-key-change
	 */
	public function recordInvalidated(EmergencyContact $contact, string $reason): void {
		$this->eventDispatcher->dispatchTyped(
			$this->auditEvents->forSystem(
				objectType: self::OBJECT_TYPE,
				objectId: (string)$contact->getId(),
				objectName: $contact->getGranteeUserId(),
				eventType: AuditEventTypes::EMERGENCY_ACCESS_INVALIDATED,
				metadata: [...$this->relationOf(contact: $contact), 'reason' => $reason],
			)
		);
	}//end recordInvalidated()

	/**
	 * The two parties of a relationship, the metadata every entry carries.
	 *
	 * @param EmergencyContact $contact The relationship
	 *
	 * @return array{grantorUserId: string, granteeUserId: string}
	 *
	 * @spec openspec/changes/add-emergency-access/specs/emergency-access/spec.md#requirement-designate-emergency-contact
	 */
	private function relationOf(EmergencyContact $contact): array {
		return [
			'grantorUserId' => $contact->getGrantorUserId(),
			'granteeUserId' => $contact->getGranteeUserId(),
		];
	}//end relationOf()
}//end class
