<?php

/**
 * Keepiq HandoverReminderJob
 *
 * @category BackgroundJob
 * @package  OCA\Keepiq\BackgroundJob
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

namespace OCA\Keepiq\BackgroundJob;

use DateInterval;
use DateTime;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Event\Handover\PortalHandoverNoticeEvent;
use OCA\Keepiq\Service\Handover\HandoverNotices;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Hourly, each reminder once (handover-receipt-and-status D3): the
 * recipients when a sent item has two days left (none for a 24-hour
 * handover), and the creator when an item that needs confirmation has been
 * shown for 48 hours without it.
 *
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-unconfirmed-and-unseen-items-are-reminded-once-req-hst-004
 */
class HandoverReminderJob extends TimedJob {
	/**
	 * Constructor.
	 *
	 * @param ITimeFactory       $time      The clock
	 * @param HandoverItemMapper $items     The item mapper
	 * @param HandoverMapper     $handovers The handover mapper
	 * @param HandoverNotices    $notices   The notices
	 * @param LoggerInterface    $logger    The logger
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		ITimeFactory $time,
		private HandoverItemMapper $items,
		private HandoverMapper $handovers,
		private HandoverNotices $notices,
		private LoggerInterface $logger,
	) {
		parent::__construct(time: $time);
		$this->setInterval(seconds: 3600);
	}//end __construct()

	/**
	 * Send the due reminders.
	 *
	 * @param mixed $argument Unused
	 *
	 * @return void
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-unconfirmed-and-unseen-items-are-reminded-once-req-hst-004
	 */
	protected function run($argument): void {
		try {
			$this->remindClients(now: new DateTime());
			$this->remindStaff(now: new DateTime());
		} catch (Throwable $exception) {
			$this->logger->error('Keepiq: handover reminders failed', ['app' => 'keepiq', 'exception' => $exception]);
		}
	}//end run()

	/**
	 * Remind recipients of sent items with two days left, once.
	 *
	 * @param DateTime $now The current time
	 *
	 * @return integer Reminders sent
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-unconfirmed-and-unseen-items-are-reminded-once-req-hst-004
	 */
	public function remindClients(DateTime $now): int {
		$until = (clone $now)->add(new DateInterval('P2D'));
		$sent  = 0;
		foreach ($this->items->findExpiringBetween(statuses: [HandoverStatus::SENT], from: $now, until: $until) as $item) {
			$window = ($item->getExpiresAt()?->getTimestamp() - $item->getCreatedAt()?->getTimestamp());
			if ($item->getClientRemindedAt() !== null || $window <= 172800) {
				continue;
			}

			$changed = $this->items->updateWhereStatus(id: $item->getId(), from: [HandoverStatus::SENT], set: ['client_reminded_at' => $now]);
			if ($changed !== 1) {
				continue;
			}

			try {
				$handover = $this->handovers->findById(id: $item->getHandoverId());
			} catch (DoesNotExistException) {
				continue;
			}

			$this->notices->portal(kind: PortalHandoverNoticeEvent::KIND_REMINDER, handover: $handover, waiting: 1);
			$sent++;
		}

		return $sent;
	}//end remindClients()

	/**
	 * Remind creators of items shown 48 hours ago without confirmation, once.
	 *
	 * @param DateTime $now The current time
	 *
	 * @return integer Reminders sent
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-unconfirmed-and-unseen-items-are-reminded-once-req-hst-004
	 */
	public function remindStaff(DateTime $now): int {
		$sent = 0;
		foreach ($this->items->findShownBefore(shownBefore: (clone $now)->sub(new DateInterval('PT48H'))) as $item) {
			try {
				$handover = $this->handovers->findById(id: $item->getHandoverId());
			} catch (DoesNotExistException) {
				continue;
			}

			if ($handover->getConfirmationRequired() !== true) {
				continue;
			}

			$changed = $this->items->updateWhereStatus(id: $item->getId(), from: [HandoverStatus::SHOWN], set: ['staff_reminded_at' => $now]);
			if ($changed !== 1) {
				continue;
			}

			$this->notices->staff(
				uid: $handover->getCreatedBy(),
				subject: 'handover_unconfirmed',
				params: ['label' => $item->getLabel(), 'client' => $handover->getClientOrganisationName(), 'contact' => (string)$item->getRevealedByName()],
				objectId: $item->getId()
			);
			$sent++;
		}

		return $sent;
	}//end remindStaff()
}//end class
