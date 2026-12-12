<?php

/**
 * Keepiq PortalItemScope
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
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Portal\PortalSubject;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Finds an item only when it belongs to a handover to the subject's client
 * and names the subject as a recipient. Any other item gets the same 404 as
 * an id that does not exist.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-a-portal-request-reaches-only-items-of-its-own-client-and-recipient-req-pho-005b
 */
class PortalItemScope {
	/**
	 * Constructor.
	 *
	 * @param HandoverItemMapper $items     The item mapper
	 * @param HandoverMapper     $handovers The handover mapper
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverItemMapper $items,
		private HandoverMapper $handovers,
	) {
	}//end __construct()

	/**
	 * The item and its handover, within the subject's scope.
	 *
	 * @param PortalSubject $subject The verified subject
	 * @param string        $itemId  The item id
	 *
	 * @return array{0: HandoverItem, 1: Handover}
	 *
	 * @throws HandoverException 404
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-a-portal-request-reaches-only-items-of-its-own-client-and-recipient-req-pho-005b
	 */
	public function find(PortalSubject $subject, string $itemId): array {
		[$item, $handover] = $this->load(itemId: $itemId);
		if ($handover->getClientOrganisationId() !== $subject->clientOrganisationId
			|| $this->names(handover: $handover, subjectRef: $subject->subjectRef) === false
		) {
			throw new HandoverException(message: 'Not found', check: 'scope');
		}

		return [$item, $handover];
	}//end find()

	/**
	 * The item and its handover, without a scope check (staff and jobs).
	 *
	 * @param string $itemId The item id
	 *
	 * @return array{0: HandoverItem, 1: Handover}
	 *
	 * @throws HandoverException 404
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-a-portal-request-reaches-only-items-of-its-own-client-and-recipient-req-pho-005b
	 */
	public function load(string $itemId): array {
		if ($itemId === '') {
			throw new HandoverException(message: 'Not found', check: 'scope');
		}

		try {
			$item     = $this->items->findById(id: $itemId);
			$handover = $this->handovers->findById(id: $item->getHandoverId());
		} catch (DoesNotExistException) {
			throw new HandoverException(message: 'Not found', check: 'scope');
		}

		return [$item, $handover];
	}//end load()

	/**
	 * Whether a handover names a subject as recipient.
	 *
	 * @param Handover $handover   The handover
	 * @param string   $subjectRef The subject ref
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-a-portal-request-reaches-only-items-of-its-own-client-and-recipient-req-pho-005b
	 */
	public function names(Handover $handover, string $subjectRef): bool {
		foreach ($handover->getRecipientsList() as $recipient) {
			if (is_array($recipient) === true && ($recipient['subjectRef'] ?? null) === $subjectRef) {
				return true;
			}
		}

		return false;
	}//end names()

	/**
	 * Change an item only while it is in one of the given statuses.
	 *
	 * @param string               $itemId The item id
	 * @param array<int, string>   $from   The statuses it must be in
	 * @param array<string, mixed> $set    The columns
	 *
	 * @return integer 1 when this call changed it
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-a-handover-item-moves-only-along-the-allowed-transitions-req-hst-001
	 */
	public function updateWhereStatus(string $itemId, array $from, array $set): int {
		return $this->items->updateWhereStatus(id: $itemId, from: $from, set: $set);
	}//end updateWhereStatus()

	/**
	 * Save an item's non-status columns.
	 *
	 * @param HandoverItem $item The item
	 *
	 * @return void
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-a-handover-item-moves-only-along-the-allowed-transitions-req-hst-001
	 */
	public function save(HandoverItem $item): void {
		$this->items->update($item);
	}//end save()
}//end class
