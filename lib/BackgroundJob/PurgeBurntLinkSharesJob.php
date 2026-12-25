<?php

/**
 * Keepiq PurgeBurntLinkSharesJob
 *
 * Hourly removal of burnt link shares whose confirm window has passed, so a
 * used-up link that is never opened again does not outlive its 24 hours.
 *
 * @category BackgroundJob
 * @package  OCA\Keepiq\BackgroundJob
 * @author   Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version  GIT: <git_id>
 * @link     https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\BackgroundJob;

use OCA\Keepiq\Db\LinkShareMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Hourly purge of burnt link shares past their confirm window.
 */
class PurgeBurntLinkSharesJob extends HourlyJob {
	/**
	 * Constructor for PurgeBurntLinkSharesJob.
	 *
	 * @param ITimeFactory    $time   The time factory
	 * @param LinkShareMapper $mapper Deletes the burnt rows
	 * @param LoggerInterface $log    Logs a productive sweep (and, through the parent, a failed one)
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only; no behaviour.
	 */
	public function __construct(
		ITimeFactory $time,
		private LinkShareMapper $mapper,
		private LoggerInterface $log,
	) {
		parent::__construct(time: $time, logger: $log, failure: 'Keepiq: burnt link share purge failed: ');
	}//end __construct()

	/**
	 * Delete the burnt link shares whose window has passed.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-a-used-up-link-waits-briefly-for-the-confirm-req-ksr-006
	 */
	protected function runHourly(): void {
		$deleted = $this->mapper->deleteBurntExpiredBefore(now: $this->time->getDateTime());
		if ($deleted > 0) {
			$this->log->info('Keepiq: removed ' . $deleted . ' burnt link share(s)', ['app' => 'keepiq']);
		}
	}//end runHourly()
}//end class
