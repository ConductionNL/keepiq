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

use OCA\Keepiq\Exception\ConflictException;

/**
 * The statuses of a portal handover item and the transitions between them
 * (handover-receipt-and-status design D1, REQ-HST-001). Every write of an
 * item's status asks this table first; anything it does not list is refused
 * and the item is left as it was.
 *
 * `rotation_requested` ends in one of two ways. The follow-up item is
 * confirmed, and the old item becomes `confirmed`. Or staff decline the
 * request, and the item returns to the status it had before the request.
 * That status was `shown`, `confirmed` or `expired`, so those three are the
 * targets from `rotation_requested`, all by the system.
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
	 * Every status, in the order the boards list them.
	 *
	 * @var string[]
	 */
	public const ALL = [
		self::SENT,
		self::SHOWN,
		self::CONFIRMED,
		self::EXPIRED,
		self::ROTATION_REQUESTED,
		self::REVOKED,
	];

	public const BY_RECIPIENT = 'recipient';
	public const BY_STAFF = 'staff';
	public const BY_SYSTEM = 'system';

	/**
	 * The allowed transitions: from => to => who may make it (design D1).
	 *
	 * @var array<string, array<string, string>>
	 */
	public const TRANSITIONS = [
		self::SENT => [
			self::SHOWN => self::BY_RECIPIENT,
			self::REVOKED => self::BY_STAFF,
			self::EXPIRED => self::BY_SYSTEM,
		],
		self::SHOWN => [
			self::CONFIRMED => self::BY_RECIPIENT,
			self::ROTATION_REQUESTED => self::BY_RECIPIENT,
		],
		self::CONFIRMED => [
			self::ROTATION_REQUESTED => self::BY_RECIPIENT,
		],
		self::EXPIRED => [
			self::ROTATION_REQUESTED => self::BY_RECIPIENT,
		],
		self::ROTATION_REQUESTED => [
			self::CONFIRMED => self::BY_SYSTEM,
			self::SHOWN => self::BY_SYSTEM,
			self::EXPIRED => self::BY_SYSTEM,
		],
		self::REVOKED => [],
	];

	/**
	 * Whether `$by` may move an item from `$from` to `$to`.
	 *
	 * When the handover does not require confirmation, `shown` is the end
	 * state for confirming: `shown` to `confirmed` by the recipient is refused.
	 *
	 * @param string $from                 The item's current status
	 * @param string $to                   The status asked for
	 * @param string $by                   Who asks: recipient, staff or system
	 * @param bool   $confirmationRequired Whether the handover asks for a confirm
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-a-handover-item-moves-only-along-the-allowed-transitions-req-hst-001
	 */
	public static function allows(string $from, string $to, string $by, bool $confirmationRequired = true): bool {
		if ((self::TRANSITIONS[$from][$to] ?? null) !== $by) {
			return false;
		}

		if ($from === self::SHOWN && $to === self::CONFIRMED && $confirmationRequired === false) {
			return false;
		}

		return true;
	}//end allows()

	/**
	 * Refuse a transition the table does not allow.
	 *
	 * @param string $from                 The item's current status
	 * @param string $to                   The status asked for
	 * @param string $by                   Who asks: recipient, staff or system
	 * @param bool   $confirmationRequired Whether the handover asks for a confirm
	 *
	 * @return void
	 *
	 * @throws ConflictException When the transition is not allowed
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-a-handover-item-moves-only-along-the-allowed-transitions-req-hst-001
	 */
	public static function assertAllowed(string $from, string $to, string $by, bool $confirmationRequired = true): void {
		if (self::allows(from: $from, to: $to, by: $by, confirmationRequired: $confirmationRequired) === false) {
			throw new ConflictException(message: sprintf('A handover item cannot move from %s to %s by %s.', $from, $to, $by));
		}
	}//end assertAllowed()

	/**
	 * Whether a status is one of the six.
	 *
	 * @param string $status The status
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-a-handover-item-moves-only-along-the-allowed-transitions-req-hst-001
	 */
	public static function isKnown(string $status): bool {
		return in_array($status, self::ALL, true);
	}//end isKnown()
}//end class
