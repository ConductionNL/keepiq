<?php

/**
 * Keepiq handover reminders
 *
 * The two reminders of handover-receipt-and-status D3, each sent once: the
 * recipients when an item is still waiting two days before it expires, and
 * the creator when an item that needs confirmation was shown 48 hours ago
 * and is still not confirmed. Neither names a value.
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
use OCA\Keepiq\Event\Handover\PortalHandoverNoticeEvent;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Sends the client and staff reminders, once each.
 *
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-unconfirmed-and-unseen-items-are-reminded-once-req-hst-004
 */
class HandoverReminders {
	/**
	 * The client is reminded when this much time remains before expiry.
	 */
	public const CLIENT_LEAD_HOURS = 48;

	/**
	 * Staff are reminded when an item is shown this long without confirmation.
	 */
	public const STAFF_AFTER_HOURS = 48;

	/**
	 * Constructor.
	 *
	 * @param HandoverItemMapper $items     The item mapper
	 * @param HandoverMapper     $handovers The handover mapper
	 * @param HandoverNotices    $notices   Portal and staff notices
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverItemMapper $items,
		private HandoverMapper $handovers,
		private HandoverNotices $notices,
	) {
	}//end __construct()

	/**
	 * Remind the recipients of items still waiting two days before expiry.
	 * A handover with a 24 hour expiry gets no reminder.
	 *
	 * @param DateTime $now The current time
	 *
	 * @return integer The number of handovers reminded
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-unconfirmed-and-unseen-items-are-reminded-once-req-hst-004
	 */
	public function remindClients(DateTime $now): int {
		$waiting = $this->waitingByHandover(now: $now);
		$reminded = 0;
		foreach ($waiting as $entry) {
			foreach ($entry['items'] as $item) {
				$item->setClientRemindedAt($now);
				$this->items->update($item);
			}

			$this->notices->portal(kind: PortalHandoverNoticeEvent::KIND_REMINDER, handover: $entry['handover'], waiting: count($entry['items']));
			$reminded++;
		}

		return $reminded;
	}//end remindClients()

	/**
	 * The sent items about to expire that were not reminded yet, grouped by their handover.
	 *
	 * Handovers whose whole lifetime is no longer than the client lead time are left out.
	 *
	 * @param DateTime $now The current time
	 *
	 * @return array<string, array{handover: Handover, items: array<int, HandoverItem>}> By handover id
	 */
	private function waitingByHandover(DateTime $now): array {
		$until   = (clone $now)->add(new DateInterval('PT' . self::CLIENT_LEAD_HOURS . 'H'));
		$waiting = [];
		foreach ($this->items->findExpiringBetween(statuses: [HandoverStatus::SENT], from: $now, until: $until) as $item) {
			$handover = $this->waitingHandover(item: $item);
			if ($handover === null) {
				continue;
			}

			$waiting[$handover->getId()]['handover'] = $handover;
			$waiting[$handover->getId()]['items'][]  = $item;
		}

		return $waiting;
	}//end waitingByHandover()

	/**
	 * The handover of an item that still waits for its client reminder, or null when it needs none.
	 *
	 * @param HandoverItem $item An item about to expire
	 *
	 * @return Handover|null Null when the item was reminded, has no handover, or its handover is too short-lived
	 */
	private function waitingHandover(HandoverItem $item): ?Handover {
		if ($item->getClientRemindedAt() !== null) {
			return null;
		}

		$handover = $this->handover(id: $item->getHandoverId());
		if ($handover === null || $this->lifetimeHours(handover: $handover) <= self::CLIENT_LEAD_HOURS) {
			return null;
		}

		return $handover;
	}//end waitingHandover()

	/**
	 * Remind the creator of items shown 48 hours ago and still not confirmed.
	 *
	 * @param DateTime $now The current time
	 *
	 * @return integer The number of items reminded
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-unconfirmed-and-unseen-items-are-reminded-once-req-hst-004
	 */
	public function remindStaff(DateTime $now): int {
		$before   = (clone $now)->sub(new DateInterval('PT' . self::STAFF_AFTER_HOURS . 'H'));
		$reminded = 0;
		foreach ($this->items->findShownBefore(shownBefore: $before) as $item) {
			$handover = $this->handover(id: $item->getHandoverId());
			if ($handover === null || $handover->getConfirmationRequired() !== true) {
				continue;
			}

			$item->setStaffRemindedAt($now);
			$this->items->update($item);
			$this->notices->staff(
				uid: $handover->getCreatedBy(),
				subject: 'handover_unconfirmed',
				params: [
					'label' => $item->getLabel(),
					'client' => $handover->getClientOrganisationName(),
					'contact' => (string)$item->getRevealedByName(),
					'at' => $item->getRevealedAt()?->format(DATE_ATOM),
				],
				object: new NoticeObject(id: $item->getId())
			);
			$reminded++;
		}

		return $reminded;
	}//end remindStaff()

	/**
	 * The handover, or null when it is gone.
	 *
	 * @param string $id The handover id
	 *
	 * @return Handover|null
	 */
	private function handover(string $id): ?Handover {
		try {
			return $this->handovers->findById(id: $id);
		} catch (DoesNotExistException) {
			return null;
		}
	}//end handover()

	/**
	 * How long the handover's items were given, in hours.
	 *
	 * @param Handover $handover The handover
	 *
	 * @return integer
	 */
	private function lifetimeHours(Handover $handover): int {
		$created = $handover->getCreatedAt();
		$expires = $handover->getExpiresAt();
		if ($created === null || $expires === null) {
			return 0;
		}

		return (int)round(($expires->getTimestamp() - $created->getTimestamp()) / 3600);
	}//end lifetimeHours()
}//end class
