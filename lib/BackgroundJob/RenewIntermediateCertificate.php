<?php

/**
 * Keepiq Renew Intermediate Certificate Background Job
 *
 * Daily check: renew the intermediate certificate if within 30 days of expiry.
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
use OCA\Keepiq\Kernel\Contracts\CertificateAuthorityServiceInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Daily check: renew the intermediate certificate if within 30 days of expiry.
 */
class RenewIntermediateCertificate extends TimedJob {
	/**
	 * Constructor for RenewIntermediateCertificate.
	 *
	 * @param ITimeFactory $time The time factory
	 * @param CACertificateMapper $caCertMapper The CA certificate mapper
	 * @param CertificateAuthorityServiceInterface $caService The CA service
	 * @param LoggerInterface $logger The logger interface
	 *
	 * @return void
	 */
	public function __construct(
		ITimeFactory $time,
		private CACertificateMapper $caCertMapper,
		private CertificateAuthorityServiceInterface $caService,
		private LoggerInterface $logger,
	) {
		parent::__construct(time: $time);
		$this->setInterval(seconds: 86400);
	}//end __construct()

	/**
	 * Run the background job to renew intermediate certificate.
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
		$daysUntilExpiry = $this->daysUntilIntermediateExpiry();
		if ($daysUntilExpiry === null || $daysUntilExpiry > 30) {
			return;
		}

		$this->logger->info("Keepiq: Intermediate certificate expires in {$daysUntilExpiry} days, auto-renewing");
		$this->renew();
	}//end run()

	/**
	 * Days from NOW until the active intermediate expires, null when there is
	 * none or it carries no expiry.
	 *
	 * Positive while the certificate is still valid. The former
	 * expiry->diff(now) ran backwards and read negative for every valid
	 * certificate, so this job renewed every night and re-signed every suite
	 * each time (keepiq#741).
	 *
	 * @return int|null
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-1
	 */
	private function daysUntilIntermediateExpiry(): ?int {
		try {
			$expiresAt = $this->caCertMapper->findActiveIntermediate()->getExpiresAt();
		} catch (Exception) {
			$this->logger->warning('Keepiq: No active intermediate found, skipping renewal check');
			return null;
		}

		if ($expiresAt === null) {
			return null;
		}

		return (int)floor(($expiresAt->getTimestamp() - $this->time->getDateTime()->getTimestamp()) / 86400);
	}//end daysUntilIntermediateExpiry()

	/**
	 * Renew the intermediate, logging the outcome instead of failing the job.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-1
	 */
	private function renew(): void {
		try {
			$count = $this->caService->renewIntermediate();
			$this->logger->info("Keepiq: Intermediate auto-renewed, {$count} suites re-signed");
		} catch (Exception $e) {
			$this->logger->error(
				'Keepiq: Intermediate auto-renewal failed',
				['exception' => $e->getMessage()]
			);
		}
	}//end renew()
}//end class
