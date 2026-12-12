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
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Hourly: expire sent handover items whose expiry passed, deleting their
 * sealed material. Expiry is also checked at every access.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-an-item-expires-unseen-and-leaves-nothing-behind-req-pho-008
 */
class ExpireHandoversJob extends TimedJob {
	/**
	 * Constructor.
	 *
	 * @param ITimeFactory    $time   The clock
	 * @param HandoverExpiry  $expiry Ends expired items
	 * @param LoggerInterface $logger The logger
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		ITimeFactory $time,
		private HandoverExpiry $expiry,
		private LoggerInterface $logger,
	) {
		parent::__construct(time: $time);
		$this->setInterval(seconds: 3600);
	}//end __construct()

	/**
	 * Expire due items.
	 *
	 * @param mixed $argument Unused
	 *
	 * @return void
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-an-item-expires-unseen-and-leaves-nothing-behind-req-pho-008
	 */
	protected function run($argument): void {
		try {
			$expired = $this->expiry->expireDue(now: new DateTime());
			if ($expired > 0) {
				$this->logger->info('Keepiq: expired ' . $expired . ' handover item(s)', ['app' => 'keepiq']);
			}
		} catch (Throwable $exception) {
			$this->logger->error('Keepiq: handover expiry failed', ['app' => 'keepiq', 'exception' => $exception]);
		}
	}//end run()
}//end class
