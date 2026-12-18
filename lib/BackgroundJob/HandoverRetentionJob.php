<?php

/**
 * Keepiq HandoverRetentionJob
 *
 * Every day: purge handover and item rows older than the audit retention
 * window (handover-hardening REQ-HHD-007). Sealed material is gone long
 * before: it is deleted at reveal, revoke or expiry.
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
use OCA\Keepiq\Service\Handover\HandoverRetention;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Daily retention purge of handovers.
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
 */
class HandoverRetentionJob extends TimedJob {
	/**
	 * Constructor.
	 *
	 * @param ITimeFactory      $time      The time factory
	 * @param HandoverRetention $retention The retention
	 * @param LoggerInterface   $logger    The logger
	 */
	public function __construct(
		ITimeFactory $time,
		private HandoverRetention $retention,
		private LoggerInterface $logger,
	) {
		parent::__construct(time: $time);
		$this->setInterval(seconds: 86400);
		$this->setTimeSensitivity(sensitivity: IJob::TIME_INSENSITIVE);
	}//end __construct()

	/**
	 * Purge what is older than the window.
	 *
	 * @param mixed $argument Unused
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) $argument is mandated by TimedJob::run().
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	protected function run($argument): void {
		try {
			$purged = $this->retention->purge(now: new DateTime());
			if ($purged > 0) {
				$this->logger->info('Keepiq: purged ' . $purged . ' handover(s) past the retention window', ['app' => 'keepiq']);
			}
		} catch (Throwable $exception) {
			$this->logger->error('Keepiq: handover retention purge failed', ['app' => 'keepiq', 'exception' => $exception]);
		}
	}//end run()
}//end class
