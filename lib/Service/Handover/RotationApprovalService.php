<?php

/**
 * Keepiq RotationApprovalService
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

use DateTime;
use DateTimeInterface;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretVersionMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\Handover\PortalHandoverNoticeEvent;
use OCA\Keepiq\Exception\HandoverException;
use OCP\AppFramework\Db\DoesNotExistException;
use Throwable;

/**
 * Staff handle a client rotation request in three recorded steps, or decline
 * it with a reason the client reads (client-rotation-request D3). Step 1 is
 * proven by the secret's key changing after the request; step 2 is a
 * statement; step 3 is a follow-up handover from the new version. For an
 * item that expired unseen, steps 1 and 2 may be skipped.
 *
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The three approval steps read the vault (secret, versions), the item scope, the audit and
 *   the notices.
 */
class RotationApprovalService {

	/**
	 * The three approval steps, in order, for the page's step progress.
	 */
	private const STEPS = [
		['id' => 'vault', 'name' => 'Rotate in the vault'],
		['id' => 'target', 'name' => 'Change on the target'],
		['id' => 'handover', 'name' => 'Hand over the new item'],
	];
	private const RUNNING = ['open', 'in_progress'];

	/**
	 * Constructor.
	 *
	 * @param RotationRequestMapper $requests The request mapper
	 * @param PortalItemScope       $scope    Loads items
	 * @param SecretMapper          $secrets  The secret mapper
	 * @param SecretVersionMapper   $versions The secret version mapper
	 * @param HandoverAudit         $audit    The audit writer
	 * @param RotationAlerts        $alerts   Client notices for requests
	 * @param HandoverLog           $log      The item log
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private RotationRequestMapper $requests,
		private PortalItemScope $scope,
		private SecretMapper $secrets,
		private SecretVersionMapper $versions,
		private HandoverAudit $audit,
		private RotationAlerts $alerts,
		private HandoverLog $log,
	) {
	}//end __construct()

	/**
	 * The requests that wait on staff or on the client, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	public function listOpen(): array {
		$rows = [];
		foreach ($this->requests->findByStates(states: RotationRequestMapper::OPEN_STATES) as $request) {
			try {
				[$item, $handover] = $this->scope->load(itemId: $request->getItemId());
			} catch (HandoverException) {
				continue;
			}

			$rows[] = $this->summary(request: $request, label: $item->getLabel(), handover: $handover);
		}

		return $rows;
	}//end listOpen()

	/**
	 * One request with its item, the secret's vault state and the timeline.
	 *
	 * @param string $requestId The request
	 *
	 * @return array<string, mixed>
	 *
	 * @throws HandoverException 404
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	public function detail(string $requestId): array {
		$request = $this->find(requestId: $requestId);
		[$item, $handover] = $this->scope->load(itemId: $request->getItemId());
		return $this->summary(request: $request, label: $item->getLabel(), handover: $handover) + [
			'note' => $request->getNote(),
			'notify' => $request->getNotifyList(),
			'item' => [
				'id' => $item->getId(),
				'type' => $item->getType(),
				'status' => $item->getStatus(),
				'statusBefore' => $item->getStatusBefore(),
				'secretVersion' => $item->getSecretVersion()
			],
			'secret' => $this->secretFacts(request: $request),
			'canSkipSteps' => $item->getStatusBefore() === HandoverStatus::EXPIRED,
			'timeline' => $this->log->lines(item: $item, handover: $handover),
		];
	}//end detail()

	/**
	 * The vault secret behind a request, or null when it cannot be read.
	 *
	 * @param RotationRequest $request The request
	 *
	 * @return array<string, mixed>|null
	 */
	private function secretFacts(RotationRequest $request): ?array {
		try {
			$found = $this->secrets->findById($request->getSecretId());
			return [
				'id' => $found->getId(),
				'ownerId' => $found->getOwnerId(),
				'keyUpdatedAt' => $this->iso(moment: $found->getKeyUpdatedAt()),
				'version' => $this->versions->nextVersionNumber($request->getSecretId()),
				'rotatedSinceRequest' => $this->rotatedSince(request: $request),
			];
		} catch (Throwable) {
			return null;
		}
	}//end secretFacts()

	/**
	 * Step 1: a new version of the secret exists since the request.
	 *
	 * @param string $requestId The request
	 * @param string $uid       The staff member
	 *
	 * @return RotationRequest
	 *
	 * @throws HandoverException 409 while the vault still holds the old version
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	public function markVault(string $requestId, string $uid): RotationRequest {
		$request = $this->running(requestId: $requestId);
		if ($this->rotatedSince(request: $request) === false) {
			$version = $this->versions->nextVersionNumber($request->getSecretId());
			throw new HandoverException(
				message: 'The vault still holds version ' . $version . '. Write a new version first.',
				status: 409,
				check: 'vault_step'
			);
		}

		$request->setStepVaultAt(new DateTime());
		$request->setStepVaultBy($uid);
		return $this->saveStep(request: $request, uid: $uid, step: 'vault');
	}//end markVault()

	/**
	 * Step 2: staff state that the old value no longer works and the test passed.
	 *
	 * @param string $requestId The request
	 * @param string $uid       The staff member
	 *
	 * @return RotationRequest
	 *
	 * @throws HandoverException 409 before step 1
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	public function markTarget(string $requestId, string $uid): RotationRequest {
		$request = $this->running(requestId: $requestId);
		if ($request->getStepVaultAt() === null) {
			throw new HandoverException(message: 'Finish step 1 first', status: 409, check: 'target_step');
		}

		$request->setStepTargetAt(new DateTime());
		$request->setStepTargetBy($uid);
		return $this->saveStep(request: $request, uid: $uid, step: 'target');
	}//end markTarget()

	/**
	 * Skip steps 1 and 2 for an item that expired unseen.
	 *
	 * @param string $requestId The request
	 * @param string $uid       The staff member
	 *
	 * @return RotationRequest
	 *
	 * @throws HandoverException 409 when the item was seen
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-recipient-asks-again-for-an-item-seen-too-late-or-expired-req-crr-001b
	 */
	public function skipSteps(string $requestId, string $uid): RotationRequest {
		$request = $this->running(requestId: $requestId);
		[$item] = $this->scope->load(itemId: $request->getItemId());
		if ($item->getStatusBefore() !== HandoverStatus::EXPIRED) {
			throw new HandoverException(message: 'Only an item that expired unseen skips these steps', status: 409, check: 'skip');
		}

		$request->setStepsSkipped(true);
		return $this->saveStep(request: $request, uid: $uid, step: 'skipped');
	}//end skipSteps()

	/**
	 * Decline with a reason the client reads; the item returns to its earlier status.
	 *
	 * @param string $requestId The request
	 * @param string $uid       The staff member
	 * @param string $name      The staff member's name
	 * @param string $reason    The reason
	 *
	 * @return RotationRequest
	 *
	 * @throws HandoverException 422 without a reason
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	public function decline(string $requestId, string $uid, string $name, string $reason): RotationRequest {
		$request = $this->running(requestId: $requestId);
		if (trim($reason) === '') {
			throw new HandoverException(message: 'Give the client a reason', status: 422, check: 'decline');
		}

		[$item, $handover] = $this->scope->load(itemId: $request->getItemId());
		$request->setState('declined');
		$request->setDeclineReason(mb_substr(trim($reason), 0, 1000));
		$request->setDeclinedBy($uid);
		$request->setClosedAt(new DateTime());
		$this->requests->update($request);
		$this->scope->updateWhereStatus(
			itemId: $item->getId(),
			from: [HandoverStatus::ROTATION_REQUESTED],
			set: ['status' => ($item->getStatusBefore() ?? HandoverStatus::SHOWN), 'status_before' => null]
		);
		$this->audit->item(
			eventType: AuditEventTypes::ROTATION_REQUEST_DECLINED,
			handed: new HandedItem(item: $item, handover: $handover),
			actor: ['kind' => HandoverAudit::ACTOR_STAFF, 'id' => $uid, 'name' => $name],
			extra: ['requestId' => $request->getId(), 'reference' => $request->getReference(), 'reason' => (string)$request->getDeclineReason()]
		);
		$this->alerts->progress(request: $request, handover: $handover, kind: PortalHandoverNoticeEvent::KIND_ROTATION_PROGRESS);

		return $request;
	}//end decline()

	/**
	 * Before step 3: steps 1 and 2 are done or skipped, and the follow-up
	 * hands over the request's secret.
	 *
	 * @param string             $requestId The request
	 * @param array<int, string> $secretIds The secrets of the follow-up
	 *
	 * @return RotationRequest
	 *
	 * @throws HandoverException 409 before steps 1 and 2, 422 for another secret
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	public function assertFollowUpAllowed(string $requestId, array $secretIds): RotationRequest {
		$request = $this->running(requestId: $requestId);
		$done    = $request->getStepVaultAt() !== null && $request->getStepTargetAt() !== null;
		if ($done === false && $request->getStepsSkipped() !== true) {
			throw new HandoverException(message: 'Finish steps 1 and 2 first', status: 409, check: 'handover_step');
		}

		if (in_array($request->getSecretId(), $secretIds, true) === false) {
			throw new HandoverException(message: 'The follow-up must hand over the requested secret', status: 422, check: 'handover_step');
		}

		return $request;
	}//end assertFollowUpAllowed()

	/**
	 * Step 3 done: the follow-up handover is sent.
	 *
	 * @param RotationRequest $request  The request
	 * @param Handover        $handover The follow-up handover
	 * @param string          $uid      The staff member
	 *
	 * @return void
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	public function recordFollowUp(RotationRequest $request, Handover $handover, string $uid): void {
		$request->setStepHandoverAt(new DateTime());
		$request->setFollowUpHandoverId($handover->getId());
		$request->setState('handed_over');
		$this->requests->update($request);
		try {
			[$item, $original] = $this->scope->load(itemId: $request->getItemId());
		} catch (HandoverException) {
			return;
		}

		$this->audit->item(
			eventType: AuditEventTypes::ROTATION_REQUEST_HANDED_OVER,
			handed: new HandedItem(item: $item, handover: $original),
			actor: ['kind' => HandoverAudit::ACTOR_STAFF, 'id' => $uid, 'name' => $handover->getCreatedByName()],
			extra: ['requestId' => $request->getId(), 'reference' => $request->getReference(), 'newHandoverId' => $handover->getId()]
		);
	}//end recordFollowUp()

	/**
	 * A running request, or 404/409.
	 *
	 * @param string $requestId The request
	 *
	 * @return RotationRequest
	 *
	 * @throws HandoverException
	 */
	private function running(string $requestId): RotationRequest {
		$request = $this->find(requestId: $requestId);
		if (in_array($request->getState(), self::RUNNING, true) === false) {
			throw new HandoverException(message: 'This request is no longer open', status: 409, check: 'state');
		}

		return $request;
	}//end running()

	/**
	 * A request by id, or 404.
	 *
	 * @param string $requestId The request
	 *
	 * @return RotationRequest
	 *
	 * @throws HandoverException
	 */
	private function find(string $requestId): RotationRequest {
		try {
			return $this->requests->findById(id: $requestId);
		} catch (DoesNotExistException) {
			throw new HandoverException(message: 'Not found', check: 'request');
		}
	}//end find()

	/**
	 * Save a recorded step and audit it.
	 *
	 * @param RotationRequest $request The request
	 * @param string          $uid     The staff member
	 * @param string          $step    vault, target or skipped
	 *
	 * @return RotationRequest
	 */
	private function saveStep(RotationRequest $request, string $uid, string $step): RotationRequest {
		$request->setState('in_progress');
		$this->requests->update($request);
		try {
			[$item, $handover] = $this->scope->load(itemId: $request->getItemId());
			$this->audit->item(
				eventType: AuditEventTypes::ROTATION_REQUEST_STEP,
				handed: new HandedItem(item: $item, handover: $handover),
				actor: ['kind' => HandoverAudit::ACTOR_STAFF, 'id' => $uid, 'name' => $uid],
				extra: ['requestId' => $request->getId(), 'reference' => $request->getReference(), 'step' => $step]
			);
		} catch (HandoverException) {
			return $request;
		}

		return $request;
	}//end saveStep()

	/**
	 * Whether the secret's key changed after the request (the rotation-flag proof).
	 *
	 * @param RotationRequest $request The request
	 *
	 * @return boolean
	 */
	private function rotatedSince(RotationRequest $request): bool {
		try {
			$secret = $this->secrets->findById($request->getSecretId());
		} catch (Throwable) {
			return false;
		}

		$changed = $secret->getKeyUpdatedAt();
		return $changed !== null && $request->getCreatedAt() !== null && $changed > $request->getCreatedAt();
	}//end rotatedSince()

	/**
	 * The fields both list and detail show.
	 *
	 * @param RotationRequest $request  The request
	 * @param string          $label    The item label
	 * @param Handover        $handover The original handover
	 *
	 * @return array<string, mixed>
	 */
	private function summary(RotationRequest $request, string $label, Handover $handover): array {
		return [
			'id' => $request->getId(),
			'reference' => $request->getReference(),
			'itemId' => $request->getItemId(),
			'label' => $label,
			'clientOrganisationId' => $handover->getClientOrganisationId(),
			'clientOrganisationName' => $handover->getClientOrganisationName(),
			'environmentLabel' => $handover->getEnvironmentLabel(),
			'requestedByName' => $request->getRequestedByName(),
			'reason' => $request->getReason(),
			'urgency' => $request->getUrgency(),
			'state' => $request->getState(),
			'incident' => $request->getIncident(),
			'createdAt' => $this->iso(moment: $request->getCreatedAt()),
			'deadlineAt' => $this->iso(moment: $request->getDeadlineAt()),
			'agreementLabel' => $request->getAgreementLabel(),
			'stepVaultAt' => $this->iso(moment: $request->getStepVaultAt()),
			'stepTargetAt' => $this->iso(moment: $request->getStepTargetAt()),
			'stepsSkipped' => $request->getStepsSkipped(),
			'stepHandoverAt' => $this->iso(moment: $request->getStepHandoverAt()),
			'declineReason' => $request->getDeclineReason(),
			'steps' => self::STEPS,
			'currentStep' => self::currentStep(request: $request),
		];
	}//end summary()

	/**
	 * The step the request waits on: vault, target, handover, or '' once all three are done.
	 *
	 * Skipped steps count as done, so a skipped request waits on the handover.
	 *
	 * @param RotationRequest $request The request
	 *
	 * @return string The step id
	 */
	private static function currentStep(RotationRequest $request): string {
		$skipped = $request->getStepsSkipped() === true;
		if ($skipped === false && $request->getStepVaultAt() === null) {
			return 'vault';
		}

		if ($skipped === false && $request->getStepTargetAt() === null) {
			return 'target';
		}

		if ($request->getStepHandoverAt() === null) {
			return 'handover';
		}

		return '';
	}//end currentStep()

	/**
	 * ISO 8601 or null.
	 *
	 * @param DateTimeInterface|null $moment The moment
	 *
	 * @return string|null
	 */
	private function iso(?DateTimeInterface $moment): ?string {
		return $moment?->format(DateTimeInterface::ATOM);
	}//end iso()
}//end class
