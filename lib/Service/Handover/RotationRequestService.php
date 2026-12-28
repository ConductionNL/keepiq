<?php

/**
 * Keepiq RotationRequestService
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
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\Handover\ClientSupportTermsRequestedEvent;
use OCA\Keepiq\Event\Handover\PortalHandoverNoticeEvent;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Kernel\Contracts\RotationPolicyServiceInterface;
use OCA\Keepiq\Portal\PortalSubject;
use OCP\EventDispatcher\IEventDispatcher;
use Throwable;

/**
 * A client administrator asks for a new secret through the portal, and the
 * request closes when the follow-up item is confirmed (client-rotation-request).
 * The request never carries a value: only a reason, an urgency, the client's
 * note and the administrators to tell.
 *
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-client-administrator-requests-rotation-of-a-received-item-req-crr-001
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) A rotation request checks scope and eligibility, asks the support terms, flags the
 *   secret, audits and alerts in one transaction-shaped step.
 */
class RotationRequestService {
	public const REASONS = ['suspected_misuse', 'person_left', 'lost', 'periodic', 'viewed_too_late', 'other'];
	public const URGENCIES = ['today', 'maintenance_window'];
	public const MAX_NOTE = 2000;

	/**
	 * Constructor.
	 *
	 * @param RotationRequestMapper          $requests   The request mapper
	 * @param HandoverItemMapper             $items      The item mapper
	 * @param PortalItemScope                $scope      Finds an item within a subject's scope
	 * @param ClientDirectory                $directory  The client directory
	 * @param IEventDispatcher               $dispatcher The event dispatcher
	 * @param RotationPolicyServiceInterface $rotation   Rotation flags
	 * @param HandoverAudit                  $audit      The audit writer
	 * @param RotationAlerts                 $alerts     Staff and client notices for requests
	 * @param HandoverIds $ids Makes row ids
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private RotationRequestMapper $requests,
		private HandoverItemMapper $items,
		private PortalItemScope $scope,
		private ClientDirectory $directory,
		private IEventDispatcher $dispatcher,
		private RotationPolicyServiceInterface $rotation,
		private HandoverAudit $audit,
		private RotationAlerts $alerts,
		private HandoverIds $ids = new HandoverIds(),
	) {
	}//end __construct()

	/**
	 * Create a request from the portal, or add to the open one for the item.
	 *
	 * @param PortalSubject        $subject The verified subject
	 * @param string               $itemId  The item
	 * @param array<string, mixed> $input   reason, urgency, note, notify (subject refs)
	 *
	 * @return RotationRequest
	 *
	 * @throws HandoverException 404 when the item or a notified contact is out of scope, 422 on a bad reason or urgency
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-client-administrator-requests-rotation-of-a-received-item-req-crr-001
	 */
	public function create(PortalSubject $subject, string $itemId, array $input): RotationRequest {
		[$item, $handover] = $this->scope->find(subject: $subject, itemId: $itemId);
		$reason  = $this->choice(value: ($input['reason'] ?? null), allowed: self::REASONS, field: 'reason');
		$urgency = $this->choice(value: ($input['urgency'] ?? null), allowed: self::URGENCIES, field: 'urgency');
		$actor   = ['kind' => HandoverAudit::ACTOR_PORTAL, 'id' => $subject->subjectRef, 'name' => $subject->name];

		if ($item->getStatus() === HandoverStatus::ROTATION_REQUESTED) {
			return $this->addToOpen(item: $item, handover: $handover, actor: $actor, reason: $reason);
		}

		$this->assertEligible(item: $item, handover: $handover, reason: $reason);
		$notify  = $this->notify(subject: $subject, refs: ($input['notify'] ?? []));
		$request = $this->newRequest(subject: $subject, item: $item, choice: ['reason' => $reason, 'urgency' => $urgency]);
		$request->setNote(mb_substr(trim((string)($input['note'] ?? '')), 0, self::MAX_NOTE));
		$request->setNotify((string)json_encode($notify));
		$this->terms(request: $request);

		$this->moveToRotationRequested(item: $item);
		$this->requests->insert($request);
		$this->rotation->flag(secretId: $item->getSecretId(), reason: 'client_requested');
		$this->announce(created: ['request' => $request, 'actor' => $actor, 'notify' => $notify], handed: new HandedItem(item: $item, handover: $handover));

		return $request;
	}//end create()

	/**
	 * Audit a new rotation request and alert the staff.
	 *
	 * @param array{request: RotationRequest, actor: array, notify: array} $created The stored request, the portal actor and the resolved
	 *        notify contacts
	 * @param HandedItem                                                    $handed  The item with its handover
	 *
	 * @return void
	 */
	private function announce(array $created, HandedItem $handed): void {
		$request = $created['request'];
		$notify = $created['notify'];
		$this->audit->item(
			eventType: AuditEventTypes::ROTATION_REQUEST_CREATED,
			handed: $handed,
			actor: $created['actor'],
			extra: $this->requestMeta(request: $request) + [
				'urgency' => $request->getUrgency(),
				'incident' => $request->getIncident(),
				'notifyNames' => array_column($notify, 'name'),
			]
		);
		$this->alerts->requested(request: $request, item: $handed->item, handover: $handed->handover);
	}//end announce()

	/**
	 * Move an item to rotation-requested, remembering the status it left.
	 *
	 * @param HandoverItem $item The item
	 *
	 * @return void
	 *
	 * @throws HandoverException 404 when the item changed status first
	 */
	private function moveToRotationRequested(HandoverItem $item): void {
		$moved = $this->items->updateWhereStatus(
			id: $item->getId(),
			from: [$item->getStatus()],
			set: ['status' => HandoverStatus::ROTATION_REQUESTED, 'status_before' => $item->getStatus()]
		);
		if ($moved !== 1) {
			throw new HandoverException(message: 'Not found', check: 'race');
		}
	}//end moveToRotationRequested()

	/**
	 * Close the request a confirmed follow-up item answers, and mark the
	 * original item replaced.
	 *
	 * @param Handover $followUp The follow-up handover whose item was confirmed
	 * @param DateTime $now      The current time
	 *
	 * @return RotationRequest|null The closed request, or null when there was none
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-closes-when-the-follow-up-is-confirmed-req-crr-005
	 */
	public function closeOnFollowUpConfirmed(Handover $followUp, DateTime $now): ?RotationRequest {
		$request = $this->requests->findHandedOverByFollowUp(handoverId: $followUp->getId());
		if ($request === null) {
			return null;
		}

		$request->setState('closed');
		$request->setClosedAt($now);
		$this->requests->update($request);
		$this->items->updateWhereStatus(
			id: $request->getItemId(),
			from: [HandoverStatus::ROTATION_REQUESTED],
			set: ['status' => HandoverStatus::CONFIRMED, 'replaced_at' => $now, 'status_before' => null]
		);

		try {
			[$item, $handover] = $this->scope->load(itemId: $request->getItemId());
		} catch (Throwable) {
			return $request;
		}

		$this->auditClosed(request: $request, handed: new HandedItem(item: $item, handover: $handover));
		$this->alerts->progress(request: $request, handover: $handover, kind: PortalHandoverNoticeEvent::KIND_ROTATION_PROGRESS);

		return $request;
	}//end closeOnFollowUpConfirmed()

	/**
	 * Audit a closed request and the item it replaced, as the system.
	 *
	 * @param RotationRequest $request The closed request
	 * @param HandedItem      $handed  The original item with its handover
	 *
	 * @return void
	 */
	private function auditClosed(RotationRequest $request, HandedItem $handed): void {
		$system = ['kind' => HandoverAudit::ACTOR_SYSTEM, 'name' => ''];
		$this->audit->item(
			eventType: AuditEventTypes::ROTATION_REQUEST_CLOSED,
			handed: $handed,
			actor: $system,
			extra: $this->requestMeta(request: $request)
		);
		$this->audit->item(
			eventType: AuditEventTypes::HANDOVER_ITEM_REPLACED,
			handed: $handed,
			actor: $system,
			extra: ['reference' => $request->getReference()]
		);
	}//end auditClosed()

	/**
	 * The audit metadata naming a request.
	 *
	 * @param RotationRequest $request The request
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	public function requestMeta(RotationRequest $request): array {
		return ['requestId' => $request->getId(), 'reference' => $request->getReference(), 'reason' => $request->getReason()];
	}//end requestMeta()

	/**
	 * A second request for an item with one open adds to the open one's log.
	 *
	 * @param HandoverItem         $item     The item
	 * @param Handover             $handover Its handover
	 * @param array<string, mixed> $actor    The acting subject
	 * @param string               $reason   The reason given
	 *
	 * @return RotationRequest
	 *
	 * @throws HandoverException 404 when no open request exists
	 */
	private function addToOpen(HandoverItem $item, Handover $handover, array $actor, string $reason): RotationRequest {
		$open = $this->requests->findOpenByItemIds(itemIds: [$item->getId()]);
		if ($open === []) {
			throw new HandoverException(message: 'Not found', check: 'eligibility');
		}

		$request = $open[0];
		$this->audit->item(
			eventType: AuditEventTypes::ROTATION_REQUEST_ADDED,
			handed: new HandedItem(item: $item, handover: $handover),
			actor: $actor,
			extra: ['requestId' => $request->getId(), 'reference' => $request->getReference(), 'reason' => $reason]
		);

		return $request;
	}//end addToOpen()

	/**
	 * Who may request what (design D5).
	 *
	 * @param HandoverItem $item     The item
	 * @param Handover     $handover Its handover
	 * @param string       $reason   The reason
	 *
	 * @return void
	 *
	 * @throws HandoverException 404
	 */
	private function assertEligible(HandoverItem $item, Handover $handover, string $reason): void {
		$status = $item->getStatus();
		if ($reason === 'viewed_too_late' && in_array($status, [HandoverStatus::SHOWN, HandoverStatus::EXPIRED], true) === true) {
			return;
		}

		if ($handover->getRotationAllowed() === true && in_array($status, [HandoverStatus::SHOWN, HandoverStatus::CONFIRMED], true) === true) {
			return;
		}

		throw new HandoverException(message: 'Not found', check: 'eligibility');
	}//end assertEligible()

	/**
	 * The administrators to tell: a subset of the client's current
	 * administrators; the requester by default.
	 *
	 * @param PortalSubject $subject The requester
	 * @param mixed         $refs    The requested subject refs
	 *
	 * @return array<int, array{subjectRef: string, name: string}>
	 *
	 * @throws HandoverException 404 when any is not an administrator
	 */
	private function notify(PortalSubject $subject, mixed $refs): array {
		if (is_array($refs) === false || $refs === []) {
			$refs = [$subject->subjectRef];
		}

		$admins = $this->directory->administrators(clientOrganisationId: $subject->clientOrganisationId);
		$notify = [];
		foreach (array_unique(array_map('strval', $refs)) as $ref) {
			if (isset($admins[$ref]) === false) {
				throw new HandoverException(message: 'Not found', check: 'notify');
			}

			$notify[] = ['subjectRef' => $ref, 'name' => (string)$admins[$ref]['name']];
		}

		return $notify;
	}//end notify()

	/**
	 * A new open request row.
	 *
	 * @param PortalSubject         $subject The requester
	 * @param HandoverItem          $item    The item
	 * @param array<string, string> $choice  reason and urgency
	 *
	 * @return RotationRequest
	 */
	private function newRequest(PortalSubject $subject, HandoverItem $item, array $choice): RotationRequest {
		$now     = new DateTime();
		$request = new RotationRequest();
		$request->setId($this->ids->uuid());
		$request->setReference($this->reference(now: $now));
		$request->setItemId($item->getId());
		$request->setSecretId($item->getSecretId());
		$request->setClientOrganisationId($subject->clientOrganisationId);
		$request->setRequestedBy($subject->subjectRef);
		$request->setRequestedByName($subject->name);
		$request->setReason($choice['reason']);
		$request->setUrgency($choice['urgency']);
		$request->setState('open');
		$request->setIncident($choice['reason'] === 'suspected_misuse');
		$request->setStepsSkipped(false);
		$request->setCreatedAt($now);

		return $request;
	}//end newRequest()

	/**
	 * Ask the support agreement for a deadline; none when nobody answers.
	 *
	 * @param RotationRequest $request The request
	 *
	 * @return void
	 */
	private function terms(RotationRequest $request): void {
		$event = new ClientSupportTermsRequestedEvent(
			clientOrganisationId: $request->getClientOrganisationId(),
			reason: $request->getReason(),
			urgency: $request->getUrgency(),
			requestedAt: (string)$request->getCreatedAt()?->format(DATE_ATOM),
		);
		try {
			$this->dispatcher->dispatchTyped($event);
		} catch (Throwable) {
			// A failing listener means no deadline, never an invented one.
			return;
		}

		if ($event->getDeadlineAt() !== null) {
			$request->setDeadlineAt(new DateTime($event->getDeadlineAt()));
			$request->setAgreementLabel($event->getAgreementLabel());
		}
	}//end terms()

	/**
	 * A value from a fixed list.
	 *
	 * @param mixed              $value   The value
	 * @param array<int, string> $allowed The allowed values
	 * @param string             $field   The field name
	 *
	 * @return string
	 *
	 * @throws HandoverException 422
	 */
	private function choice(mixed $value, array $allowed, string $field): string {
		if (in_array($value, $allowed, true) === false) {
			throw new HandoverException(message: 'Choose a valid ' . $field, status: 422, check: $field);
		}

		return (string)$value;
	}//end choice()

	/**
	 * The next RV-<year>-<seq> reference.
	 *
	 * @param DateTime $now The current time
	 *
	 * @return string
	 */
	private function reference(DateTime $now): string {
		$prefix = 'RV-' . $now->format('Y') . '-';
		return $prefix . str_pad((string)($this->requests->countWithPrefix(prefix: $prefix) + 1), 3, '0', STR_PAD_LEFT);
	}//end reference()
}//end class
