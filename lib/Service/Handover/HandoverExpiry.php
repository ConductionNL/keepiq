<?php

/**
 * Keepiq HandoverExpiry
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
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Ends sent items: at expiry (checked at access and by an hourly job), or
 * when the instance secret changed and the key cannot be unwrapped. The
 * status change and the deletion of the sealed material are one statement.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-an-item-expires-unseen-and-leaves-nothing-behind-req-pho-008
 */
class HandoverExpiry {
	public const REASON_UNSEEN = 'unseen';
	public const REASON_KEY_UNAVAILABLE = 'key_unavailable';

	/**
	 * Constructor.
	 *
	 * @param HandoverItemMapper $items     The item mapper
	 * @param HandoverMapper     $handovers The handover mapper
	 * @param HandoverAudit      $audit     The audit writer
	 * @param HandoverNotices    $notices   The notices
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverItemMapper $items,
		private HandoverMapper $handovers,
		private HandoverAudit $audit,
		private HandoverNotices $notices,
	) {
	}//end __construct()

	/**
	 * Expire every sent item whose expiry has passed.
	 *
	 * @param DateTime $now The current time
	 *
	 * @return integer The number of items expired
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-an-item-expires-unseen-and-leaves-nothing-behind-req-pho-008
	 */
	public function expireDue(DateTime $now): int {
		$expired = 0;
		foreach ($this->items->findExpiringBetween(statuses: [HandoverStatus::SENT], from: null, until: $now) as $item) {
			try {
				$handover = $this->handovers->findById(id: $item->getHandoverId());
			} catch (DoesNotExistException) {
				continue;
			}

			if ($this->expire(item: $item, handover: $handover, reason: self::REASON_UNSEEN, now: $now) === true) {
				$expired++;
			}
		}

		return $expired;
	}//end expireDue()

	/**
	 * Expire one sent item and delete its sealed material in the same statement.
	 *
	 * @param HandoverItem $item     The item
	 * @param Handover     $handover Its handover
	 * @param string       $reason   self::REASON_UNSEEN or self::REASON_KEY_UNAVAILABLE
	 * @param DateTime     $now      The current time
	 *
	 * @return boolean Whether this call expired it
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-content-key-is-handled-so-no-copy-outlives-the-item-req-hhd-004
	 */
	public function expire(HandoverItem $item, Handover $handover, string $reason, DateTime $now): bool {
		$changed = $this->items->updateWhereStatus(
			id: $item->getId(),
			from: [HandoverStatus::SENT],
			set: [
				'status' => HandoverStatus::EXPIRED,
				'ciphertext' => null,
				'wrapped_key' => null,
				'nonce' => null,
				'expired_at' => $now,
				'expire_reason' => $reason,
			]
		);
		if ($changed !== 1) {
			return false;
		}

		$this->mirrorExpiry(item: $item, reason: $reason, now: $now);
		$this->audit->item(
			eventType: AuditEventTypes::HANDOVER_ITEM_EXPIRED,
			handed: new HandedItem(item: $item, handover: $handover),
			actor: ['kind' => HandoverAudit::ACTOR_SYSTEM, 'name' => ''],
			extra: ['reason' => $reason]
		);
		if ($reason === self::REASON_KEY_UNAVAILABLE) {
			$this->noticeKeyUnavailable(item: $item, handover: $handover);
		}

		return true;
	}//end expire()

	/**
	 * Show the in-memory item as the statement left it: expired, the sealed material gone.
	 *
	 * @param HandoverItem $item   The item
	 * @param string       $reason Why it expired
	 * @param DateTime     $now    The current time
	 *
	 * @return void
	 */
	private function mirrorExpiry(HandoverItem $item, string $reason, DateTime $now): void {
		$item->setStatus(HandoverStatus::EXPIRED);
		$item->setCiphertext(null);
		$item->setWrappedKey(null);
		$item->setExpiredAt($now);
		$item->setExpireReason($reason);
	}//end mirrorExpiry()

	/**
	 * Tell the staff member who sent the handover that its key was unavailable.
	 *
	 * @param HandoverItem $item     The expired item
	 * @param Handover     $handover Its handover
	 *
	 * @return void
	 */
	private function noticeKeyUnavailable(HandoverItem $item, Handover $handover): void {
		$this->notices->staff(
			uid: $handover->getCreatedBy(),
			subject: 'handover_key_unavailable',
			params: ['label' => $item->getLabel(), 'client' => $handover->getClientOrganisationName()],
			object: new NoticeObject(id: $item->getId())
		);
	}//end noticeKeyUnavailable()
}//end class
