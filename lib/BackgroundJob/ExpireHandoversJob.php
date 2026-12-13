<?php

/**
 * Keepiq ExpireHandoversJob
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
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Kernel\AppIdentity;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Hourly expiry of portal handover items nobody revealed in time: each is set
 * to `expired` and its ciphertext and wrapped key are deleted (REQ-PHO-008).
 * Expiry at access time is the portal controller's part (task 3.2).
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-an-item-expires-unseen-and-leaves-nothing-behind-req-pho-008
 */
class ExpireHandoversJob extends HourlyJob {
	/**
	 * Constructor for ExpireHandoversJob.
	 *
	 * @param ITimeFactory       $time   The time factory
	 * @param HandoverItemMapper $items  The handover items
	 * @param LoggerInterface    $logger The logger
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		ITimeFactory $time,
		private HandoverItemMapper $items,
		private LoggerInterface $logger,
	) {
		parent::__construct(time: $time, logger: $logger, failure: 'Keepiq: handover expiry failed: ');
	}//end __construct()

	/**
	 * Expire the overdue items.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-an-item-expires-unseen-and-leaves-nothing-behind-req-pho-008
	 */
	protected function runHourly(): void {
		$expired = $this->items->expireDue(now: new DateTime());
		if ($expired > 0) {
			$this->logger->info('Keepiq: expired ' . $expired . ' handover items', ['app' => AppIdentity::APP_ID]);
		}
	}//end runHourly()
}//end class
