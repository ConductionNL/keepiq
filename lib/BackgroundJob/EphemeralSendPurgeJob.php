<?php

/**
 * Keepiq Ephemeral Send Purge Job
 *
 * Hourly deletion of TTL-elapsed and fully-burned ephemeral sends
 * (ephemeral-send §3.1) so ciphertext never outlives its send.
 *
 * @category BackgroundJob
 * @package  OCA\Keepiq\BackgroundJob
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\BackgroundJob;

use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\EphemeralSendServiceInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Hourly purge of dead ephemeral sends.
 */
class EphemeralSendPurgeJob extends TimedJob {
	/**
	 * Constructor for EphemeralSendPurgeJob.
	 *
	 * @param ITimeFactory $time The time factory
	 * @param EphemeralSendServiceInterface $service The send service
	 * @param LoggerInterface $logger The logger
	 *
	 * @return void
	 */
	public function __construct(
		ITimeFactory $time,
		private EphemeralSendServiceInterface $service,
		private LoggerInterface $logger,
	) {
		parent::__construct(time: $time);
		$this->setInterval(seconds: 3600);
	}//end __construct()

	/**
	 * Run the purge (fail-soft).
	 *
	 * @param mixed $argument Unused job argument
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) $argument is mandated by
	 *   OCP\BackgroundJob\TimedJob::run(); this job carries no cron payload.
	 *
	 * @spec openspec/changes/ephemeral-send/specs/ephemeral-send/spec.md
	 */
	protected function run($argument): void {
		try {
			$this->logPurged(purged: $this->service->purge());
		} catch (Throwable $exception) {
			$this->logger->warning(
				'Keepiq: ephemeral-send purge failed: ' . $exception->getMessage(),
				['app' => AppIdentity::APP_ID]
			);
		}
	}//end run()

	/**
	 * Log how many dead sends were purged, when any were.
	 *
	 * @param int $purged The number purged.
	 *
	 * @return void
	 */
	private function logPurged(int $purged): void {
		if ($purged > 0) {
			$this->logger->info(
				'Keepiq: purged ' . $purged . ' dead ephemeral sends',
				['app' => AppIdentity::APP_ID]
			);
		}
	}//end logPurged()
}//end class
