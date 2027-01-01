<?php

/**
 * Keepiq Team Folder Auditor
 *
 * The audit vocabulary of the team-folder lifecycle. Every team-folder event
 * this app records is named by a method here, which knows the event type, the
 * object shape and the exact metadata whitelist that goes with it. Callers
 * state WHAT happened; they never touch the event factory, the event class or
 * the dispatcher, and they cannot invent a new metadata key by accident.
 *
 * Dispatch is fail-soft: an instance without an event dispatcher records
 * nothing rather than breaking the operation being audited.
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

use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * Records the audit events of the team-folder lifecycle.
 */
class TeamFolderAuditor {
	/**
	 * The audited object type of every event recorded here.
	 *
	 * @var string
	 */
	private const OBJECT_TYPE = 'team_folder';

	/**
	 * Constructor for TeamFolderAuditor.
	 *
	 * @param IEventDispatcher|null $eventDispatcher The audit event dispatcher
	 * @param AuditEventFactory $auditEvents The audit-event factory
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private ?IEventDispatcher $eventDispatcher = null,
		private AuditEventFactory $auditEvents = new AuditEventFactory(),
	) {
	}//end __construct()

	/**
	 * Dispatch an audit event when a dispatcher is wired.
	 *
	 * @param AuditEvent $event The audit event
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3
	 */
	private function dispatch(AuditEvent $event): void {
		$this->eventDispatcher?->dispatchTyped($event);
	}//end dispatch()

	/**
	 * Record a shared team folder.
	 *
	 * @param string $actorId The acting user
	 * @param string $teamFolderId The TeamFolder UUID
	 * @param string $folderName The shared folder's display name
	 * @param string $folderId The underlying Folder UUID
	 *
	 * @return void
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.1
	 */
	public function folderShared(string $actorId, string $teamFolderId, string $folderName, string $folderId): void {
		$this->dispatch(
			event: $this->auditEvents->forUser(
				actorId: $actorId,
				eventType: AuditEventTypes::TEAM_FOLDER_SHARED,
				objectType: self::OBJECT_TYPE,
				objectId: $teamFolderId,
				objectName: $folderName,
				metadata: ['folderId' => $folderId],
			)
		);
	}//end folderShared()

	/**
	 * Record an unshared team folder and the size of its cascade.
	 *
	 * @param string $actorId The acting user
	 * @param string $teamFolderId The TeamFolder UUID
	 * @param string $folderId The underlying Folder UUID
	 * @param int $revoked The number of derived shares revoked
	 *
	 * @return void
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.4
	 */
	public function folderUnshared(string $actorId, string $teamFolderId, string $folderId, int $revoked): void {
		$this->dispatch(
			event: $this->auditEvents->forUser(
				actorId: $actorId,
				eventType: AuditEventTypes::TEAM_FOLDER_UNSHARED,
				objectType: self::OBJECT_TYPE,
				objectId: $teamFolderId,
				objectName: '',
				metadata: [
					'folderId' => $folderId,
					'revokedCount' => $revoked,
				],
			)
		);
	}//end folderUnshared()

	/**
	 * Record a membership added to a team folder.
	 *
	 * @param string           $actorId    The acting user
	 * @param TeamFolderMember $membership The saved membership: its team folder, member type and member id
	 *
	 * @return void
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.2
	 */
	public function memberAdded(string $actorId, TeamFolderMember $membership): void {
		$this->dispatch(
			event: $this->auditEvents->forUser(
				actorId: $actorId,
				eventType: AuditEventTypes::TEAM_FOLDER_MEMBER_ADDED,
				objectType: self::OBJECT_TYPE,
				objectId: (string)$membership->getTeamFolderId(),
				objectName: '',
				metadata: [
					'memberType' => $membership->getMemberType(),
					'memberId' => $membership->getMemberId(),
				],
			)
		);
	}//end memberAdded()

	/**
	 * Record a membership removed from a team folder and its revocations.
	 *
	 * @param TeamFolderMember $membership The removed membership: its team folder, member type (`user`|`group`) and member
	 * @param string           $actorId    The acting user
	 * @param int              $revoked    The number of derived shares revoked
	 *
	 * @return void
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.2
	 */
	public function memberRemoved(TeamFolderMember $membership, string $actorId, int $revoked): void {
		$this->dispatch(
			event: $this->auditEvents->forUser(
				actorId: $actorId,
				eventType: AuditEventTypes::TEAM_FOLDER_MEMBER_REMOVED,
				objectType: self::OBJECT_TYPE,
				objectId: (string)$membership->getTeamFolderId(),
				objectName: '',
				metadata: $this->removalMetadata(membership: $membership, revoked: $revoked),
			)
		);
	}//end memberRemoved()

	/**
	 * What the audit event of a removed member records: who, and how many shares went.
	 *
	 * @param TeamFolderMember $membership The removed membership
	 * @param int              $revoked    The number of derived shares revoked
	 *
	 * @return array<string,mixed>
	 */
	private function removalMetadata(TeamFolderMember $membership, int $revoked): array {
		return [
			'memberType' => $membership->getMemberType(),
			'memberId' => $membership->getMemberId(),
			'revokedCount' => $revoked,
		];
	}//end removalMetadata()

	/**
	 * Record a membership's grade, use-only flag and end date after a change
	 * (identifiers and dates only).
	 *
	 * @param string           $actorId    The user who made the change (the owner or a manager)
	 * @param TeamFolderMember $membership The membership row as stored
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-grade-changes-and-non-owner-writes-are-audited
	 */
	public function membershipChanged(string $actorId, TeamFolderMember $membership): void {
		$this->dispatch(
			event: $this->auditEvents->forUser(
				actorId: $actorId,
				eventType: AuditEventTypes::TEAM_FOLDER_GRADE_CHANGED,
				objectType: self::OBJECT_TYPE,
				objectId: $membership->getTeamFolderId(),
				objectName: '',
				metadata: $this->membershipFacts(membership: $membership),
			)
		);
	}//end membershipChanged()

	/**
	 * The audited facts of a membership: who, the effective grade, the
	 * use-only flag and the end date.
	 *
	 * @param TeamFolderMember $membership The membership row as stored
	 *
	 * @return array<string,mixed>
	 */
	private function membershipFacts(TeamFolderMember $membership): array {
		return [
			'memberType' => $membership->getMemberType(),
			'memberId' => $membership->getMemberId(),
			'grade' => $membership->effectiveGrade(),
			'useOnly' => (bool)$membership->getUseOnly(),
			'expiresAt' => $membership->getExpiresAt()?->format('c'),
		];
	}//end membershipFacts()

	/**
	 * Record a completed offboarding run against the leaving user.
	 *
	 * The outcome holds the leaving and successor user, the number of derived
	 * shares revoked, secrets transferred, link shares handed to the successor
	 * with them, direct team-folder memberships removed, and the groups whose
	 * membership rows still cover the leaver.
	 *
	 * @param string $adminId The admin who ran the offboarding
	 * @param array<string,mixed> $outcome The run's outcome: leavingUserId, successorUserId, revokedCount,
	 *   transferredCount, linkSharesTransferredCount, membershipsRemovedCount, coveringGroupIds
	 *
	 * @return void
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.5
	 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-offboarding-removes-the-leavers-direct-team-folder-memberships
	 */
	public function offboarded(string $adminId, array $outcome): void {
		$this->dispatch(
			event: $this->auditEvents->forUser(
				actorId: $adminId,
				eventType: AuditEventTypes::TEAM_FOLDER_OFFBOARDED,
				objectType: self::OBJECT_TYPE,
				objectId: (string)$outcome['leavingUserId'],
				objectName: '',
				metadata: $outcome,
			)
		);
	}//end offboarded()

	/**
	 * Record an automatic confirmation run: the confirmer is the actor.
	 *
	 * @param string $actorId The confirmer (owner or write-grade member)
	 * @param string $teamFolderId The team folder
	 * @param int $confirmedCount The number of copies created
	 * @param int $memberCount The number of members who received copies
	 *
	 * @return void
	 *
	 * @spec openspec/specs/team-folder-auto-confirm/spec.md#requirement-the-server-accepts-a-confirmers-row-only-when-it-is-safe
	 */
	public function membersConfirmed(string $actorId, string $teamFolderId, int $confirmedCount, int $memberCount): void {
		$this->dispatch(
			event: $this->auditEvents->forUser(
				actorId: $actorId,
				eventType: AuditEventTypes::TEAM_FOLDER_MEMBERS_CONFIRMED,
				objectType: self::OBJECT_TYPE,
				objectId: $teamFolderId,
				objectName: '',
				metadata: [
					'confirmedCount' => $confirmedCount,
					'memberCount' => $memberCount,
				],
			)
		);
	}//end membersConfirmed()
}//end class
