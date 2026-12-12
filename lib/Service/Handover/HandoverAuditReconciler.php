<?php

/**
 * Keepiq HandoverAuditReconciler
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

use DateInterval;
use DateTime;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Kernel\Contracts\AuditServiceInterface;
use OCP\IGroupManager;

/**
 * Nightly: compares every handover item's recorded state changes with its
 * audit entries and tells the administrators which items miss an entry.
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-audit-is-checked-against-the-handover-states-every-night-req-hhd-006
 */
class HandoverAuditReconciler {
	private const WINDOW_DAYS = 365;

	/**
	 * Constructor.
	 *
	 * @param HandoverMapper        $handovers The handover mapper
	 * @param HandoverItemMapper    $items     The item mapper
	 * @param AuditServiceInterface $audit     The audit trail
	 * @param HandoverNotices       $notices   The notices
	 * @param IGroupManager         $groups    The group manager
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverMapper $handovers,
		private HandoverItemMapper $items,
		private AuditServiceInterface $audit,
		private HandoverNotices $notices,
		private IGroupManager $groups,
	) {
	}//end __construct()

	/**
	 * Find items whose state changes miss an audit entry, and alert the admins.
	 *
	 * @param DateTime $now The current time
	 *
	 * @return array<string, array<int, string>> Item id => missing event types
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-audit-is-checked-against-the-handover-states-every-night-req-hhd-006
	 */
	public function reconcile(DateTime $now): array {
		$since = (clone $now)->sub(new DateInterval('P' . self::WINDOW_DAYS . 'D'));
		$gaps  = [];
		foreach ($this->handovers->findCreatedSince(since: $since) as $handover) {
			$created = $this->hasCreated(handover: $handover);
			foreach ($this->items->findByHandoverIds(handoverIds: [$handover->getId()]) as $item) {
				$missing = $this->missing(item: $item);
				if ($created === false) {
					$missing[] = AuditEventTypes::HANDOVER_CREATED;
				}

				if ($missing !== []) {
					$gaps[$item->getId()] = $missing;
				}
			}
		}

		if ($gaps !== []) {
			$this->alert(itemIds: array_keys($gaps));
		}

		return $gaps;
	}//end reconcile()

	/**
	 * Whether the handover's created entry exists.
	 *
	 * @param Handover $handover The handover
	 *
	 * @return boolean
	 */
	private function hasCreated(Handover $handover): bool {
		foreach ($this->audit->listForObject('handover', $handover->getId(), 20) as $entry) {
			if ($entry->getEventType() === AuditEventTypes::HANDOVER_CREATED) {
				return true;
			}
		}

		return false;
	}//end hasCreated()

	/**
	 * The event types an item's recorded changes need but its audit lacks.
	 *
	 * @param HandoverItem $item The item
	 *
	 * @return array<int, string>
	 */
	private function missing(HandoverItem $item): array {
		$expected = array_keys(
			array_filter(
				[
					AuditEventTypes::HANDOVER_ITEM_REVEALED => $item->getRevealedAt() !== null,
					AuditEventTypes::HANDOVER_ITEM_CONFIRMED => $item->getConfirmedAt() !== null,
					AuditEventTypes::HANDOVER_ITEM_REVOKED => $item->getRevokedAt() !== null,
					AuditEventTypes::HANDOVER_ITEM_EXPIRED => $item->getExpiredAt() !== null,
				]
			)
		);
		if ($expected === []) {
			return [];
		}

		$found = [];
		foreach ($this->audit->listForObject('secret', $item->getSecretId(), 500) as $entry) {
			if (($entry->getMetadataArray()['itemId'] ?? null) === $item->getId()) {
				$found[] = $entry->getEventType();
			}
		}

		return array_values(array_diff($expected, $found));
	}//end missing()

	/**
	 * Notify every administrator with the item ids.
	 *
	 * @param array<int, string> $itemIds The items
	 *
	 * @return void
	 */
	private function alert(array $itemIds): void {
		$admins = $this->groups->get('admin');
		if ($admins === null) {
			return;
		}

		foreach ($admins->getUsers() as $admin) {
			$this->notices->staff(
				uid: $admin->getUID(),
				subject: 'handover_audit_gap',
				params: ['count' => count($itemIds), 'items' => implode(', ', array_slice($itemIds, 0, 20))],
				objectId: $itemIds[0]
			);
		}
	}//end alert()
}//end class
