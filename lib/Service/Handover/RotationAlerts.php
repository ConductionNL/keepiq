<?php

/**
 * Keepiq RotationAlerts
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Handover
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

namespace OCA\Keepiq\Service\Handover;

use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Event\Handover\PortalHandoverNoticeEvent;
use Throwable;

/**
 * Who hears about a rotation request. Staff: the handover's creator at once,
 * and for suspected misuse also the secret's owner, as an incident (a risky
 * event). Clients: the notified administrators, through the portal notice.
 * No value in any of it.
 *
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-suspected-misuse-alerts-at-once-req-crr-006
 */
class RotationAlerts {
	/**
	 * Constructor.
	 *
	 * @param HandoverNotices $notices The notices
	 * @param SecretMapper    $secrets The secret mapper
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverNotices $notices,
		private SecretMapper $secrets,
	) {
	}//end __construct()

	/**
	 * A new request: tell staff (as an incident for suspected misuse) and the notified administrators.
	 *
	 * @param RotationRequest $request  The request
	 * @param HandoverItem    $item     The item
	 * @param Handover        $handover Its handover
	 *
	 * @return void
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-suspected-misuse-alerts-at-once-req-crr-006
	 */
	public function requested(RotationRequest $request, HandoverItem $item, Handover $handover): void {
		$params = [
			'reference' => $request->getReference(),
			'label' => $item->getLabel(),
			'client' => $handover->getClientOrganisationName(),
			'contact' => $request->getRequestedByName(),
			'reason' => $request->getReason(),
		];
		[$subject, $people] = ['rotation_requested', [$handover->getCreatedBy()]];
		if ($request->getIncident() === true) {
			$subject  = 'rotation_incident';
			$people[] = $this->owner(secretId: $item->getSecretId());
		}

		$object = new NoticeObject(id: $request->getId(), type: HandoverNotices::OBJECT_REQUEST);
		foreach (array_unique(array_filter($people)) as $uid) {
			$this->notices->staff(uid: $uid, subject: $subject, params: $params, object: $object);
		}

		$this->progress(request: $request, handover: $handover, kind: PortalHandoverNoticeEvent::KIND_ROTATION_PROGRESS);
	}//end requested()

	/**
	 * Tell the notified administrators that a request moved.
	 *
	 * @param RotationRequest $request  The request
	 * @param Handover        $handover The handover of the original item
	 * @param string          $kind     The notice kind
	 *
	 * @return void
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-closes-when-the-follow-up-is-confirmed-req-crr-005
	 */
	public function progress(RotationRequest $request, Handover $handover, string $kind): void {
		$refs = array_values(array_filter(array_map(static fn (mixed $r): string => (string)($r['subjectRef'] ?? ''), $request->getNotifyList())));
		$this->notices->portal(kind: $kind, handover: $handover, waiting: 0, refs: $refs);
	}//end progress()

	/**
	 * The uid of a secret's owner when it is a user, or ''.
	 *
	 * @param string $secretId The secret
	 *
	 * @return string
	 */
	private function owner(string $secretId): string {
		try {
			$secret = $this->secrets->findById($secretId);
		} catch (Throwable) {
			return '';
		}

		if ($secret->getOwnerType() !== 'user') {
			return '';
		}

		return $secret->getOwnerId();
	}//end owner()
}//end class
