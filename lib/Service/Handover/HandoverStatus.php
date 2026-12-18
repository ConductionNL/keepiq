<?php

/**
 * Keepiq HandoverStatus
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

use OCA\Keepiq\Exception\HandoverException;

/**
 * The statuses of a handover item and the only transitions between them
 * (handover-receipt-and-status design D1). Every write asks this table.
 *
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-a-handover-item-moves-only-along-the-allowed-transitions-req-hst-001
 */
final class HandoverStatus {
	public const SENT = 'sent';
	public const SHOWN = 'shown';
	public const CONFIRMED = 'confirmed';
	public const EXPIRED = 'expired';
	public const ROTATION_REQUESTED = 'rotation_requested';
	public const REVOKED = 'revoked';

	/**
	 * Every status.
	 *
	 * @var array<int, string>
	 */
	public const ALL = [self::SENT, self::SHOWN, self::CONFIRMED, self::EXPIRED, self::ROTATION_REQUESTED, self::REVOKED];

	/**
	 * From => allowed targets. A declined rotation request returns the item to
	 * the status it had, so rotation_requested may go back to shown,
	 * confirmed or expired.
	 *
	 * @var array<string, array<int, string>>
	 */
	public const TRANSITIONS = [
		self::SENT => [self::SHOWN, self::REVOKED, self::EXPIRED],
		self::SHOWN => [self::CONFIRMED, self::ROTATION_REQUESTED],
		self::CONFIRMED => [self::ROTATION_REQUESTED],
		self::EXPIRED => [self::ROTATION_REQUESTED],
		self::ROTATION_REQUESTED => [self::CONFIRMED, self::SHOWN, self::EXPIRED],
		self::REVOKED => [],
	];

	/**
	 * Whether a transition is allowed.
	 *
	 * @param string $from The current status
	 * @param string $to   The target status
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-a-handover-item-moves-only-along-the-allowed-transitions-req-hst-001
	 */
	public function allows(string $from, string $to): bool {
		return in_array($to, (self::TRANSITIONS[$from] ?? []), true);
	}//end allows()

	/**
	 * Refuse a transition that is not allowed.
	 *
	 * @param string $from The current status
	 * @param string $to   The target status
	 *
	 * @return void
	 *
	 * @throws HandoverException 409 when the transition is not allowed
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-a-handover-item-moves-only-along-the-allowed-transitions-req-hst-001
	 */
	public function assert(string $from, string $to): void {
		if ($this->allows(from: $from, to: $to) === false) {
			throw new HandoverException(
				message: 'This item cannot move from ' . $from . ' to ' . $to,
				status: 409,
				check: 'transition'
			);
		}
	}//end assert()

	/**
	 * The statuses from which a target status can be reached.
	 *
	 * @param string $to The target status
	 *
	 * @return array<int, string>
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-a-handover-item-moves-only-along-the-allowed-transitions-req-hst-001
	 */
	public function sourcesOf(string $to): array {
		$sources = [];
		foreach (self::TRANSITIONS as $from => $targets) {
			if (in_array($to, $targets, true) === true) {
				$sources[] = $from;
			}
		}

		return $sources;
	}//end sourcesOf()
}//end class
