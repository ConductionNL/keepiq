<?php

/**
 * Keepiq HandoverRetentionJob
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
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Daily: delete handover rows older than the audit retention window.
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
 */
class HandoverRetentionJob extends TimedJob {
	/**
	 * Constructor.
	 *
	 * @param ITimeFactory    $time   The clock
	 * @param HandoverRetention $retention The service
	 * @param LoggerInterface $logger The logger
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		ITimeFactory $time,
		private HandoverRetention $retention,
		private LoggerInterface $logger,
	) {
		parent::__construct(time: $time);
		$this->setInterval(seconds: 86400);
	}//end __construct()

	/**
	 * Run once.
	 *
	 * @param mixed $argument Unused
	 *
	 * @return void
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	protected function run($argument): void {
		try {
			$this->retention->purge(now: new DateTime());
		} catch (Throwable $exception) {
			$this->logger->error('Keepiq: handover retention purge failed', ['app' => 'keepiq', 'exception' => $exception]);
		}
	}//end run()
}//end class
