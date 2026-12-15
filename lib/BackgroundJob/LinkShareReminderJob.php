<?php

/**
 * Keepiq LinkShareReminderJob
 *
 * @category BackgroundJob
 * @package  OCA\Keepiq\BackgroundJob
 * @author   Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version  GIT: <git_id>
 * @link     https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\BackgroundJob;

use OCA\Keepiq\Service\LinkShareReminders;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Hourly: one reminder for each link share not opened after the configured delay.
 *
 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
 */
class LinkShareReminderJob extends HourlyJob {
	/**
	 * Constructor for LinkShareReminderJob.
	 *
	 * @param ITimeFactory       $time      The time factory
	 * @param LinkShareReminders $reminders Sends the reminders that are due
	 * @param LoggerInterface    $logger    The logger
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only; no behaviour.
	 */
	public function __construct(
		ITimeFactory $time,
		private LinkShareReminders $reminders,
		LoggerInterface $logger,
	) {
		parent::__construct(time: $time, logger: $logger, failure: 'Keepiq: link share reminders failed: ');
	}//end __construct()

	/**
	 * Send the reminders that are due.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
	 */
	protected function runHourly(): void {
		$this->reminders->remindUnopened(now: $this->time->getDateTime());
	}//end runHourly()
}//end class
