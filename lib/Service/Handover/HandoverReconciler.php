<?php

/**
 * Keepiq handover audit reconciliation
 *
 * Every night the recorded state changes of each handover item are compared
 * with its audit entries (handover-hardening REQ-HHD-006). The audit is
 * fail-soft, so a listener failure can leave a state change without its
 * entry; this finds it and tells the administrators which items.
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

/**
 * Finds handover state changes without their audit entry.
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-audit-is-checked-against-the-handover-states-every-night-req-hhd-006
 */
class HandoverReconciler {
	/**
	 * How far back the reconciliation looks, in days (the staff list window).
	 */
	public const WINDOW_DAYS = 365;

	/**
	 * Constructor.
	 *
	 * @param HandoverMapper        $handovers The handover mapper
	 * @param HandoverItemMapper    $items     The item mapper
	 * @param AuditServiceInterface $audit     The audit trail
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverMapper $handovers,
		private HandoverItemMapper $items,
		private AuditServiceInterface $audit,
	) {
	}//end __construct()

	/**
	 * The items whose recorded state changes lack an audit entry.
	 *
	 * @param DateTime $now The current time
	 *
	 * @return array<string, array<int, string>> Item id (or handover id for a
	 *                                           missing create) => missing event types
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-audit-is-checked-against-the-handover-states-every-night-req-hhd-006
	 */
	public function missing(DateTime $now): array {
		$since     = (clone $now)->sub(new DateInterval('P' . self::WINDOW_DAYS . 'D'));
		$handovers = [];
		foreach ($this->handovers->findCreatedSince(since: $since) as $handover) {
			$handovers[$handover->getId()] = $handover;
		}

		return $this->withItemGaps(handovers: $handovers, missing: $this->missingCreates(handovers: $handovers));
	}//end missing()

	/**
	 * The handovers whose audit holds no create entry.
	 *
	 * @param array<string, Handover> $handovers The recent handovers by id
	 *
	 * @return array<string, array<int, string>> Handover id => missing event types
	 */
	private function missingCreates(array $handovers): array {
		$missing = [];
		foreach ($handovers as $handover) {
			if ($this->hasCreatedEntry(handover: $handover) === false) {
				$missing[$handover->getId()] = [AuditEventTypes::HANDOVER_CREATED];
			}
		}

		return $missing;
	}//end missingCreates()

	/**
	 * Add, for every item of the handovers, the events its state requires and the audit lacks.
	 *
	 * @param array<string, Handover>           $handovers The recent handovers by id
	 * @param array<string, array<int, string>> $missing   The gaps found so far
	 *
	 * @return array<string, array<int, string>> The gaps, item gaps added
	 */
	private function withItemGaps(array $handovers, array $missing): array {
		$recorded = [];
		foreach ($this->items->findByHandoverIds(handoverIds: array_keys($handovers)) as $item) {
			$secretId = $item->getSecretId();
			if (isset($recorded[$secretId]) === false) {
				$recorded[$secretId] = $this->recordedBySecret(secretId: $secretId);
			}

			$gaps = array_values(array_diff($this->expected(item: $item), ($recorded[$secretId][$item->getId()] ?? [])));
			if ($gaps !== []) {
				$missing[$item->getId()] = $gaps;
			}
		}

		return $missing;
	}//end withItemGaps()

	/**
	 * The audit events an item's recorded state requires.
	 *
	 * @param HandoverItem $item The item
	 *
	 * @return array<int, string>
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-audit-is-checked-against-the-handover-states-every-night-req-hhd-006
	 */
	public function expected(HandoverItem $item): array {
		$expected = [];
		$marks    = [
			AuditEventTypes::HANDOVER_ITEM_REVEALED => $item->getRevealedAt(),
			AuditEventTypes::HANDOVER_ITEM_CONFIRMED => $item->getConfirmedAt(),
			AuditEventTypes::HANDOVER_ITEM_REVOKED => $item->getRevokedAt(),
			AuditEventTypes::HANDOVER_ITEM_EXPIRED => $item->getExpiredAt(),
		];
		foreach ($marks as $eventType => $markedAt) {
			if ($markedAt !== null) {
				$expected[] = $eventType;
			}
		}

		return $expected;
	}//end expected()

	/**
	 * Whether the handover's create entry is in the audit.
	 *
	 * @param Handover $handover The handover
	 *
	 * @return bool
	 */
	private function hasCreatedEntry(Handover $handover): bool {
		foreach ($this->audit->listForObject('handover', $handover->getId(), 50) as $entry) {
			if ($entry->getEventType() === AuditEventTypes::HANDOVER_CREATED) {
				return true;
			}
		}

		return false;
	}//end hasCreatedEntry()

	/**
	 * The handover event types recorded per item id on one secret.
	 *
	 * @param string $secretId The secret id
	 *
	 * @return array<string, array<int, string>>
	 */
	private function recordedBySecret(string $secretId): array {
		$recorded = [];
		foreach ($this->audit->listForObject('secret', $secretId, 1000) as $entry) {
			$itemId = $entry->getMetadataArray()['itemId'] ?? null;
			if (is_string($itemId) === true) {
				$recorded[$itemId][] = $entry->getEventType();
			}
		}

		return $recorded;
	}//end recordedBySecret()
}//end class
