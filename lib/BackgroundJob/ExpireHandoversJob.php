<?php

/**
 * Keepiq ExpireHandoversJob
 *
 * Every hour: expire handover items that were not shown in time, deleting
 * their sealed material (portal-handover REQ-PHO-008), and send the two
 * one-time reminders (handover-receipt-and-status REQ-HST-004).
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

use DateTime;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverReminders;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Hourly expiry and reminders of handover items.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-an-item-expires-unseen-and-leaves-nothing-behind-req-pho-008
 */
class ExpireHandoversJob extends TimedJob {
	/**
	 * Constructor.
	 *
	 * @param ITimeFactory      $time      The time factory
	 * @param HandoverExpiry    $expiry    Expiry
	 * @param HandoverReminders $reminders The reminders
	 * @param LoggerInterface   $logger    The logger
	 */
	public function __construct(
		ITimeFactory $time,
		private HandoverExpiry $expiry,
		private HandoverReminders $reminders,
		private LoggerInterface $logger,
	) {
		parent::__construct(time: $time);
		$this->setInterval(seconds: 3600);
	}//end __construct()

	/**
	 * Expire, then remind. One failing step does not stop the other.
	 *
	 * @param mixed $argument Unused
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) $argument is mandated by TimedJob::run().
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-an-item-expires-unseen-and-leaves-nothing-behind-req-pho-008
	 */
	protected function run($argument): void {
		$steps = [
			'expiry' => fn (DateTime $now): int => $this->expiry->expireDue(now: $now),
			'client reminders' => fn (DateTime $now): int => $this->reminders->remindClients(now: $now),
			'staff reminders' => fn (DateTime $now): int => $this->reminders->remindStaff(now: $now),
		];
		foreach ($steps as $name => $step) {
			try {
				$count = $step(new DateTime());
				if ($count > 0) {
					$this->logger->info('Keepiq: handover ' . $name . ': ' . $count, ['app' => 'keepiq']);
				}
			} catch (Throwable $exception) {
				$this->logger->error('Keepiq: handover ' . $name . ' failed', ['app' => 'keepiq', 'exception' => $exception]);
			}
		}
	}//end run()
}//end class
