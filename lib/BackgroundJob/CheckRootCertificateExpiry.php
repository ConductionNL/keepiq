<?php

/**
 * Keepiq Check Root Certificate Expiry Background Job
 *
 * Daily check: notify admins when the root certificate is approaching expiry.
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

use Exception;
use OCA\Keepiq\Db\CACertificateMapper;
use OCA\Keepiq\Kernel\Contracts\NotificationServiceInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;
use OCP\IGroupManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Daily check: notify admins when the root certificate is approaching expiry.
 * Sends notifications at 90, 30, and 7 days before expiry.
 */
class CheckRootCertificateExpiry extends TimedJob {
	private const NOTIFICATION_THRESHOLDS = [90, 30, 7];

	/**
	 * App-config key holding "<root expiry timestamp>:<threshold>" of the
	 * last announcement.
	 */
	private const ANNOUNCED_KEY = 'ca_root_expiry_announced';

	/**
	 * Constructor for CheckRootCertificateExpiry.
	 *
	 * @param ITimeFactory $time The time factory
	 * @param CACertificateMapper $caCertMapper The CA certificate mapper
	 * @param LoggerInterface $logger The logger interface
	 * @param IGroupManager $groupManager The group manager (admin recipients)
	 * @param NotificationServiceInterface $notificationService The notification dispatcher
	 * @param IAppConfig $appConfig Remembers which threshold was announced
	 *
	 * @return void
	 */
	public function __construct(
		ITimeFactory $time,
		private CACertificateMapper $caCertMapper,
		private LoggerInterface $logger,
		private IGroupManager $groupManager,
		private NotificationServiceInterface $notificationService,
		private IAppConfig $appConfig,
	) {
		parent::__construct(time: $time);
		$this->setInterval(seconds: 86400);
	}//end __construct()

	/**
	 * Run the background job to check root certificate expiry.
	 *
	 * @param mixed $argument The job argument
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) $argument is mandated by
	 *   OCP\BackgroundJob\TimedJob::run(); this job carries no cron payload.
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-1
	 */
	protected function run($argument): void {
		$expiry = $this->rootExpiryTimestamp();
		if ($expiry === null) {
			return;
		}

		$daysUntilExpiry = (int)floor(($expiry - $this->time->getDateTime()->getTimestamp()) / 86400);

		$threshold = $this->thresholdFor(daysUntilExpiry: $daysUntilExpiry);
		if ($threshold === null) {
			return;
		}

		$this->announce(expiry: $expiry, daysUntilExpiry: $daysUntilExpiry, threshold: $threshold);
	}//end run()

	/**
	 * Log the expiring root and tell the admins, once per threshold of each root.
	 *
	 * The announced key names the root's expiry, so a renewed root starts over.
	 *
	 * @param int $expiry The root's expiry timestamp
	 * @param int $daysUntilExpiry Days until the root expires
	 * @param int $threshold The threshold the day count falls in
	 *
	 * @return void
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-1
	 */
	private function announce(int $expiry, int $daysUntilExpiry, int $threshold): void {
		$this->logger->warning(
			"Keepiq: Root certificate expires in {$daysUntilExpiry} days (threshold: {$threshold})"
		);

		$announced = $expiry.':'.$threshold;
		if ($this->appConfig->getValueString('keepiq', self::ANNOUNCED_KEY, '') === $announced) {
			return;
		}

		$this->notifyAdmins(daysUntilExpiry: $daysUntilExpiry, threshold: $threshold);
		$this->appConfig->setValueString('keepiq', self::ANNOUNCED_KEY, $announced);
	}//end announce()

	/**
	 * The root's expiry as a timestamp, or null when there is no root or it
	 * carries no expiry.
	 *
	 * @return int|null
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-1
	 */
	private function rootExpiryTimestamp(): ?int {
		try {
			return $this->caCertMapper->findRoot()->getExpiresAt()?->getTimestamp();
		} catch (Exception) {
			return null;
		}
	}//end rootExpiryTimestamp()

	/**
	 * The threshold a day count falls in: (30, 90] is 90, (7, 30] is 30 and
	 * (0, 7] is 7. Null outside them, and for an expired root.
	 *
	 * @param int $daysUntilExpiry Days until the root expires
	 *
	 * @return int|null
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-1
	 */
	private function thresholdFor(int $daysUntilExpiry): ?int {
		$lowerBound = 0;
		foreach (array_reverse(self::NOTIFICATION_THRESHOLDS) as $threshold) {
			if ($daysUntilExpiry <= $threshold && $daysUntilExpiry > $lowerBound) {
				return $threshold;
			}

			$lowerBound = $threshold;
		}

		return null;
	}//end thresholdFor()

	/**
	 * Notify every admin that the root is expiring.
	 *
	 * @param int $daysUntilExpiry Days until the root expires
	 * @param int $threshold The threshold the day count falls in
	 *
	 * @return void
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-1
	 */
	private function notifyAdmins(int $daysUntilExpiry, int $threshold): void {
		$adminGroup = $this->groupManager->get('admin');
		if ($adminGroup === null) {
			return;
		}

		foreach ($adminGroup->getUsers() as $admin) {
			$this->notifyAdmin(recipientId: $admin->getUID(), daysUntilExpiry: $daysUntilExpiry, threshold: $threshold);
		}
	}//end notifyAdmins()

	/**
	 * Notify one admin, logging instead of failing when the notification breaks.
	 *
	 * @param string $recipientId The admin's user id
	 * @param int $daysUntilExpiry Days until the root expires
	 * @param int $threshold The threshold the day count falls in
	 *
	 * @return void
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-1
	 */
	private function notifyAdmin(string $recipientId, int $daysUntilExpiry, int $threshold): void {
		try {
			$this->notificationService->notify(
				subject: 'ca_root_expiring',
				recipientId: $recipientId,
				params: ['days_left' => $daysUntilExpiry, 'threshold' => $threshold],
				objectType: 'ca_root',
				objectId: 'threshold-'.$threshold,
			);
		} catch (Throwable $exception) {
			$this->logger->warning(
				'Keepiq: root certificate expiry notification failed: '.$exception::class
			);
		}
	}//end notifyAdmin()
}//end class
