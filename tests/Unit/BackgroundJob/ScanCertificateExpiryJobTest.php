<?php

/**
 * Unit tests for ScanCertificateExpiryJob (certificate-lifecycle §6.3).
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\BackgroundJob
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

namespace OCA\Keepiq\Tests\Unit\BackgroundJob;

use DateTime;
use OCA\Keepiq\BackgroundJob\ScanCertificateExpiryJob;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Service\CertificateLifecycleService;
use OCA\Keepiq\Service\NotificationService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

/**
 * Tests for the suite-certificate expiry scan.
 */
#[AllowMockObjectsWithoutExpectations]
class ScanCertificateExpiryJobTest extends TestCase {
	private ScanCertificateExpiryJob $job;

	private EncryptionSuiteMapper&Stub $suiteMapper;

	private CertificateLifecycleService&MockObject $lifecycleService;

	private NotificationService&MockObject $notificationService;

	/**
	 * Build the job over mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->suiteMapper = $this->createStub(EncryptionSuiteMapper::class);
		$this->lifecycleService = $this->createMock(CertificateLifecycleService::class);
		$this->notificationService = $this->createMock(NotificationService::class);

		$time = $this->createStub(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime());
		$time->method('getTime')->willReturn(time());

		$this->job = new ScanCertificateExpiryJob(
			time: $time,
			suiteMapper: $this->suiteMapper,
			lifecycleService: $this->lifecycleService,
			notificationService: $this->notificationService,
			logger: new NullLogger(),
		);
	}//end setUp()

	/**
	 * Invoke the protected run().
	 *
	 * @return void
	 */
	private function runJob(): void {
		$run = new ReflectionMethod($this->job, 'run');
		$run->invoke($this->job, null);
	}//end runJob()

	/**
	 * A user-owned suite whose parsed notAfter lands on a threshold.
	 *
	 * @param string $ownerType The suite owner type
	 * @param int $daysLeft Days until notAfter
	 *
	 * @return EncryptionSuite
	 */
	private function makeSuite(string $ownerType, int $daysLeft): EncryptionSuite {
		$suite = new EncryptionSuite();
		$suite->setId('suite-' . $ownerType . '-' . $daysLeft);
		$suite->setOwnerType($ownerType);
		$suite->setOwnerId('alice');
		$suite->setCertificate('PEM-PLACEHOLDER');
		$this->lifecycleService->method('parseCaCertificate')->willReturn(
			['notAfter' => (new DateTime('+' . $daysLeft . ' days +5 minutes'))->format('c')]
		);

		return $suite;
	}//end makeSuite()

	/**
	 * A threshold hit (30 days) notifies the owner exactly once (§6.3;
	 * dedup = exact-day match on a daily cadence).
	 *
	 * @return void
	 */
	public function testNotifiesAtThreshold(): void {
		$this->suiteMapper->method('findAllActiveWithLimit')
			->willReturnOnConsecutiveCalls([$this->makeSuite('user', 30)], []);

		$this->notificationService->expects($this->once())->method('notify')
			->with(
				$this->equalTo('certificate_expiring'),
				$this->equalTo('alice'),
				$this->callback(static fn (array $p): bool => ($p['days_left'] ?? null) === 30),
			);

		$this->runJob();
	}//end testNotifiesAtThreshold()

	/**
	 * Run daily from 32 to 0 days before notAfter, one certificate gets one
	 * certificate_expiring reminder per threshold (30, 7, 1) and no
	 * duplicate, always for the suite and its owner.
	 *
	 * @spec openspec/specs/certificate-lifecycle/spec.md#requirement-expiry-monitoring-reuses-the-rotation-expiry-reminder-machinery
	 *
	 * @return void
	 */
	public function testOneReminderPerThresholdOverDailyRuns(): void {
		$notAfter = new DateTime('2027-03-01T12:00:00+00:00');
		$suite = new EncryptionSuite();
		$suite->setId('suite-alice');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$suite->setCertificate('PEM-PLACEHOLDER');
		$this->lifecycleService->method('parseCaCertificate')->willReturn(['notAfter' => $notAfter->format('c')]);
		$this->suiteMapper->method('findAllActiveWithLimit')->willReturnCallback(
			static fn (int $limit, int $offset): array => ($offset === 0) ? [$suite] : []
		);
		$sent = [];
		$this->notificationService->method('notify')->willReturnCallback(
			static function (string $subject, string $recipientId, array $params = [], ?string $objectType = null, ?string $objectId = null) use (&$sent): bool {
				$sent[] = [$subject, $recipientId, $params['days_left'], $objectId];
				return true;
			}
		);

		for ($daysBefore = 32; $daysBefore >= 0; $daysBefore--) {
			$now = (clone $notAfter)->modify('-' . $daysBefore . ' days -1 hour');
			$time = $this->createStub(ITimeFactory::class);
			$time->method('getDateTime')->willReturn($now);
			$time->method('getTime')->willReturn($now->getTimestamp());
			$job = new ScanCertificateExpiryJob(
				time: $time,
				suiteMapper: $this->suiteMapper,
				lifecycleService: $this->lifecycleService,
				notificationService: $this->notificationService,
				logger: new NullLogger(),
			);
			(new ReflectionMethod($job, 'run'))->invoke($job, null);
		}

		$this->assertSame(
			[
				['certificate_expiring', 'alice', 30, 'suite-alice'],
				['certificate_expiring', 'alice', 7, 'suite-alice'],
				['certificate_expiring', 'alice', 1, 'suite-alice'],
			],
			$sent
		);
	}//end testOneReminderPerThresholdOverDailyRuns()

	/**
	 * Off-threshold days produce no reminder (§6.3).
	 *
	 * @return void
	 */
	public function testSilentOffThreshold(): void {
		$this->suiteMapper->method('findAllActiveWithLimit')
			->willReturnOnConsecutiveCalls([$this->makeSuite('user', 15)], []);

		$this->notificationService->expects($this->never())->method('notify');

		$this->runJob();
	}//end testSilentOffThreshold()

	/**
	 * Application-owned suites notify no user — their certs are
	 * auto-re-signed and surface in CA health instead (§6.3).
	 *
	 * @return void
	 */
	public function testApplicationSuitesAreSkipped(): void {
		$this->suiteMapper->method('findAllActiveWithLimit')
			->willReturnOnConsecutiveCalls([$this->makeSuite('application', 30)], []);

		$this->notificationService->expects($this->never())->method('notify');

		$this->runJob();
	}//end testApplicationSuitesAreSkipped()

	/**
	 * A user suite with no certificate (null or empty) is never parsed and
	 * notifies nobody; the scan goes on to the next suite.
	 *
	 * @return void
	 */
	public function testSuitesWithoutACertificateAreSkipped(): void {
		$suites = [];
		foreach (['none' => null, 'empty' => ''] as $id => $pem) {
			$suite = new EncryptionSuite();
			$suite->setId('suite-' . $id);
			$suite->setOwnerType('user');
			$suite->setOwnerId('alice');
			$suite->setCertificate($pem);
			$suites[] = $suite;
		}

		$this->suiteMapper->method('findAllActiveWithLimit')
			->willReturnOnConsecutiveCalls($suites, []);
		$this->lifecycleService->expects($this->never())->method('parseCaCertificate');
		$this->notificationService->expects($this->never())->method('notify');

		$this->runJob();
	}//end testSuitesWithoutACertificateAreSkipped()
}//end class
