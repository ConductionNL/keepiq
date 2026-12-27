<?php

/**
 * Keepiq PortalHandoverList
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
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Portal\PortalSubject;

/**
 * What the client portal reads: the items of the subject's client where the
 * subject is a recipient, and one item's log. Labels, statuses, names and
 * times only: never a value, a vault name, a folder, the secret id or the
 * version (REQ-PHO-006b).
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-client-lists-the-items-of-their-environment-req-pho-006
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The client list joins handovers, items, rotation requests, expiry, scope and the item log
 *   into the one answer portaliq renders.
 */
class PortalHandoverList {
	/**
	 * Constructor.
	 *
	 * @param HandoverMapper        $handovers The handover mapper
	 * @param HandoverItemMapper    $items     The item mapper
	 * @param RotationRequestMapper $requests  The rotation request mapper
	 * @param PortalItemScope       $scope     Finds items within a subject's scope
	 * @param HandoverExpiry        $expiry    Ends expired items at access
	 * @param HandoverLog           $log       The item log
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverMapper $handovers,
		private HandoverItemMapper $items,
		private RotationRequestMapper $requests,
		private PortalItemScope $scope,
		private HandoverExpiry $expiry,
		private HandoverLog $log,
	) {
	}//end __construct()

	/**
	 * The subject's items, optionally for one environment, with a summary.
	 *
	 * @param PortalSubject $subject        The verified subject
	 * @param string        $environmentRef The environment ref, or '' for all
	 *
	 * @return array{summary: array<string, int>, results: array<int, array<string, mixed>>}
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-client-lists-the-items-of-their-environment-req-pho-006
	 */
	public function list(PortalSubject $subject, string $environmentRef): array {
		$this->expiry->expireDue(now: new DateTime());
		$byId = $this->namedHandovers(subject: $subject, environmentRef: $environmentRef);

		$items    = $this->items->findByHandoverIds(handoverIds: array_keys($byId));
		$requests = $this->requestsByItem(items: $items);
		$summary  = array_fill_keys(HandoverStatus::ALL, 0);
		$rows     = [];
		foreach ($items as $item) {
			$summary[$item->getStatus()]++;
			$rows[] = $this->row(
				item: $item,
				handover: $byId[$item->getHandoverId()],
				subject: $subject,
				request: ($requests[$item->getId()] ?? null)
			);
		}

		return ['summary' => $summary, 'results' => $rows];
	}//end list()

	/**
	 * The client's handovers in this environment that name the subject, keyed by id.
	 *
	 * @param PortalSubject $subject        The verified subject
	 * @param string        $environmentRef The environment ref, or '' for all
	 *
	 * @return array<string, mixed>
	 */
	private function namedHandovers(PortalSubject $subject, string $environmentRef): array {
		$byId = [];
		foreach ($this->handovers->findByClient(clientOrganisationId: $subject->clientOrganisationId) as $handover) {
			$inScope = $environmentRef === '' || $handover->getEnvironmentRef() === $environmentRef;
			if ($inScope === true && $this->scope->names(handover: $handover, subjectRef: $subject->subjectRef) === true) {
				$byId[$handover->getId()] = $handover;
			}
		}

		return $byId;
	}//end namedHandovers()

	/**
	 * One item's log, the same lines staff read.
	 *
	 * @param PortalSubject $subject The verified subject
	 * @param string        $itemId  The item
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-and-client-read-the-same-item-log-req-hst-005
	 */
	public function log(PortalSubject $subject, string $itemId): array {
		[$item, $handover] = $this->scope->find(subject: $subject, itemId: $itemId);
		return $this->log->lines(item: $item, handover: $handover);
	}//end log()

	/**
	 * The newest request per item.
	 *
	 * @param array<int, HandoverItem> $items The items
	 *
	 * @return array<string, RotationRequest>
	 */
	private function requestsByItem(array $items): array {
		$byItem = [];
		foreach ($this->requests->findByItemIds(itemIds: array_map(static fn (HandoverItem $i): string => $i->getId(), $items)) as $request) {
			if (isset($byItem[$request->getItemId()]) === false) {
				$byItem[$request->getItemId()] = $request;
			}
		}

		return $byItem;
	}//end requestsByItem()

	/**
	 * One list row.
	 *
	 * @param HandoverItem         $item     The item
	 * @param Handover             $handover Its handover
	 * @param PortalSubject        $subject  The subject
	 * @param RotationRequest|null $request  Its newest rotation request
	 *
	 * @return array<string, mixed>
	 */
	private function row(HandoverItem $item, Handover $handover, PortalSubject $subject, ?RotationRequest $request): array {
		$status = $item->getStatus();
		return [
			...$this->itemFields(item: $item),
			...$this->handoverFields(handover: $handover),
			'canReveal' => $status === HandoverStatus::SENT,
			'canConfirm' => ($status === HandoverStatus::SHOWN
				&& $item->getRevealedBy() === $subject->subjectRef
				&& $handover->getConfirmationRequired() === true),
			'canRequestRotation' => $this->canRequest(status: $status, handover: $handover),
			'rotationRequest' => $this->requestRow(request: $request),
		];
	}//end row()

	/**
	 * The item-owned fields of a portal row.
	 *
	 * @param HandoverItem $item The item
	 *
	 * @return array<string, mixed>
	 */
	private function itemFields(HandoverItem $item): array {
		return [
			'itemId' => $item->getId(),
			'label' => $item->getLabel(),
			'type' => $item->getType(),
			'fieldLabels' => $item->getFieldLabelsList(),
			'status' => $item->getStatus(),
		] + $this->itemTimeline(item: $item);
	}//end itemFields()

	/**
	 * The end, reveal, confirmation and replacement facts of a handover item.
	 *
	 * @param HandoverItem $item The item
	 *
	 * @return array<string, mixed>
	 */
	private function itemTimeline(HandoverItem $item): array {
		return [
			'expireReason' => $item->getExpireReason(),
			'expiresAt' => $this->iso(moment: $item->getExpiresAt()),
			'revealedByName' => $item->getRevealedByName(),
			'revealedAt' => $this->iso(moment: $item->getRevealedAt()),
			'confirmedByName' => $item->getConfirmedByName(),
			'confirmedAt' => $this->iso(moment: $item->getConfirmedAt()),
			'replacedAt' => $this->iso(moment: $item->getReplacedAt()),
		];
	}//end itemTimeline()

	/**
	 * The handover-owned fields of a portal row.
	 *
	 * @param Handover $handover The handover
	 *
	 * @return array<string, mixed>
	 */
	private function handoverFields(Handover $handover): array {
		return [
			'environmentRef' => $handover->getEnvironmentRef(),
			'environmentLabel' => $handover->getEnvironmentLabel(),
			'note' => $handover->getNote(),
			'sentAt' => $this->iso(moment: $handover->getCreatedAt()),
			'sentByName' => $handover->getCreatedByName(),
			'recipients' => array_map(static fn (mixed $r): string => (string)($r['name'] ?? ''), $handover->getRecipientsList()),
			'confirmationRequired' => $handover->getConfirmationRequired(),
			'rotationAllowed' => $handover->getRotationAllowed(),
		];
	}//end handoverFields()

	/**
	 * Whether the rotation form may be offered (client-rotation-request D5).
	 *
	 * @param string   $status   The item status
	 * @param Handover $handover Its handover
	 *
	 * @return boolean
	 */
	private function canRequest(string $status, Handover $handover): bool {
		if (in_array($status, [HandoverStatus::SHOWN, HandoverStatus::EXPIRED], true) === true) {
			return true;
		}

		return $status === HandoverStatus::CONFIRMED && $handover->getRotationAllowed() === true;
	}//end canRequest()

	/**
	 * A request as the client sees it.
	 *
	 * @param RotationRequest|null $request The request
	 *
	 * @return array<string, mixed>|null
	 */
	private function requestRow(?RotationRequest $request): ?array {
		if ($request === null) {
			return null;
		}

		return [
			'reference' => $request->getReference(),
			'state' => $request->getState(),
			'reason' => $request->getReason(),
			'requestedAt' => $this->iso(moment: $request->getCreatedAt()),
			'deadlineAt' => $this->iso(moment: $request->getDeadlineAt()),
			'agreementLabel' => $request->getAgreementLabel(),
			'declineReason' => $request->getDeclineReason(),
		];
	}//end requestRow()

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
