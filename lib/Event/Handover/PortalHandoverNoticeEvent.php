<?php

/**
 * Keepiq PortalHandoverNoticeEvent
 *
 * @category Event
 * @package  OCA\Keepiq\Event\Handover
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Event\Handover;

use OCP\EventDispatcher\Event;

/**
 * Tells the client portal that something waits for a client's recipients,
 * so it can mail them under their own notification preferences. It says
 * that something waits, never what: no value, no field label, no item label.
 * The listener acknowledges the notice; an unacknowledged notice is logged
 * as not delivered.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-notices-say-that-something-waits-never-what-req-pho-010
 */
class PortalHandoverNoticeEvent extends Event {
	public const KIND_WAITING = 'waiting';
	public const KIND_REMINDER = 'reminder';
	public const KIND_CONFIRMED = 'confirmed';
	public const KIND_ROTATION_PROGRESS = 'rotation_progress';

	/**
	 * Whether a listener took the notice.
	 *
	 * @var boolean
	 */
	private bool $acknowledged = false;

	/**
	 * Constructor.
	 *
	 * @param string             $kind                 One of the KIND_ constants
	 * @param string             $clientOrganisationId The pipelinq client uuid
	 * @param string             $environmentLabel     The environment label, as stackiq answered it
	 * @param array<int, string> $recipientRefs        The portal subject refs to notify
	 * @param integer            $waitingCount         How many items wait for them
	 * @param string             $portalPath           The portal path of the credentials tab
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private string $kind,
		private string $clientOrganisationId,
		private string $environmentLabel,
		private array $recipientRefs,
		private int $waitingCount,
		private string $portalPath,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The kind of notice.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-notices-say-that-something-waits-never-what-req-pho-010
	 */
	public function getKind(): string {
		return $this->kind;
	}//end getKind()

	/**
	 * The client organisation.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-notices-say-that-something-waits-never-what-req-pho-010
	 */
	public function getClientOrganisationId(): string {
		return $this->clientOrganisationId;
	}//end getClientOrganisationId()

	/**
	 * The environment label.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-notices-say-that-something-waits-never-what-req-pho-010
	 */
	public function getEnvironmentLabel(): string {
		return $this->environmentLabel;
	}//end getEnvironmentLabel()

	/**
	 * The portal subjects to notify.
	 *
	 * @return array<int, string>
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-notices-say-that-something-waits-never-what-req-pho-010
	 */
	public function getRecipientRefs(): array {
		return $this->recipientRefs;
	}//end getRecipientRefs()

	/**
	 * How many items wait.
	 *
	 * @return integer
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-notices-say-that-something-waits-never-what-req-pho-010
	 */
	public function getWaitingCount(): int {
		return $this->waitingCount;
	}//end getWaitingCount()

	/**
	 * The portal path of the credentials tab.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-notices-say-that-something-waits-never-what-req-pho-010
	 */
	public function getPortalPath(): string {
		return $this->portalPath;
	}//end getPortalPath()

	/**
	 * Called by the listener that sends the notice.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-notices-say-that-something-waits-never-what-req-pho-010
	 */
	public function acknowledge(): void {
		$this->acknowledged = true;
	}//end acknowledge()

	/**
	 * Whether a listener took the notice.
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-notices-say-that-something-waits-never-what-req-pho-010
	 */
	public function isAcknowledged(): bool {
		return $this->acknowledged;
	}//end isAcknowledged()
}//end class
