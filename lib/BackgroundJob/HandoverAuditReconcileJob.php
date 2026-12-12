<?php

/**
 * Keepiq HandoverAuditReconcileJob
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
use OCA\Keepiq\Service\Handover\HandoverAuditReconciler;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Nightly: check every handover item's state changes against its audit entries.
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-audit-is-checked-against-the-handover-states-every-night-req-hhd-006
 */
class HandoverAuditReconcileJob extends TimedJob {
	/**
	 * Constructor.
	 *
	 * @param ITimeFactory    $time   The clock
	 * @param HandoverAuditReconciler $reconciler The service
	 * @param LoggerInterface $logger The logger
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		ITimeFactory $time,
		private HandoverAuditReconciler $reconciler,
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
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-audit-is-checked-against-the-handover-states-every-night-req-hhd-006
	 */
	protected function run($argument): void {
		try {
			$this->reconciler->reconcile(now: new DateTime());
		} catch (Throwable $exception) {
			$this->logger->error('Keepiq: audit reconciliation failed', ['app' => 'keepiq', 'exception' => $exception]);
		}
	}//end run()
}//end class
