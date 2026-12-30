<?php

/**
 * Keepiq ApplicationSuiteProvisioner Test
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/implement-application-mgmt/tasks.md#task-9.1
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Service\ApplicationSuiteProvisioner;
use OCA\Keepiq\Service\EncryptionSuiteService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Provisioning never fails an approval, and reading the certificate never throws.
 */
#[CoversClass(ApplicationSuiteProvisioner::class)]
#[AllowMockObjectsWithoutExpectations]
class ApplicationSuiteProvisionerTest extends TestCase {

	/**
	 * Logger mock.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Suite service mock.
	 *
	 * @var EncryptionSuiteService&MockObject
	 */
	private EncryptionSuiteService $suites;

	/**
	 * Create the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->suites = $this->createMock(EncryptionSuiteService::class);
	}//end setUp()

	/**
	 * A provisioned suite is logged as info with the application id.
	 *
	 * @return void
	 */
	public function testProvisionPassesTheCsrAndLogsSuccess(): void {
		$this->suites->expects($this->once())
			->method('provisionForApplication')
			->with('app-1', 'CSR-PEM')
			->willReturn(new EncryptionSuite());
		$this->logger->expects($this->once())
			->method('info')
			->with('Provisioned EncryptionSuite for application app-1', ['app' => 'keepiq']);
		$this->logger->expects($this->never())->method('warning');

		(new ApplicationSuiteProvisioner(logger: $this->logger, suiteService: $this->suites))->provision(applicationId: 'app-1', csr: 'CSR-PEM');
	}//end testProvisionPassesTheCsrAndLogsSuccess()

	/**
	 * A failed provisioning is logged as a warning with the reason and does not reach the caller.
	 *
	 * @return void
	 */
	public function testAFailedProvisionIsLoggedAndSwallowed(): void {
		$this->suites->method('provisionForApplication')->willThrowException(new RuntimeException('bad csr'));
		$this->logger->expects($this->never())->method('info');
		$this->logger->expects($this->once())
			->method('warning')
			->with('Failed to provision EncryptionSuite for application app-2: bad csr', ['app' => 'keepiq']);

		(new ApplicationSuiteProvisioner(logger: $this->logger, suiteService: $this->suites))->provision(applicationId: 'app-2', csr: 'x');
	}//end testAFailedProvisionIsLoggedAndSwallowed()

	/**
	 * Without a suite service nothing is provisioned, logged or read.
	 *
	 * @return void
	 */
	public function testWithoutASuiteServiceNothingHappens(): void {
		$this->logger->expects($this->never())->method('info');
		$this->logger->expects($this->never())->method('warning');
		$provisioner = new ApplicationSuiteProvisioner(logger: $this->logger);

		$provisioner->provision(applicationId: 'app-3', csr: 'x');

		$this->assertNull(actual: $provisioner->activeCertificate(applicationId: 'app-3'));
	}//end testWithoutASuiteServiceNothingHappens()

	/**
	 * The active certificate is the application's active suite certificate.
	 *
	 * @return void
	 */
	public function testActiveCertificateReadsTheApplicationSuite(): void {
		$suite = new EncryptionSuite();
		$suite->setCertificate('CERT-PEM');
		$this->suites->expects($this->once())
			->method('getActiveSuite')
			->with('application', 'app-4')
			->willReturn($suite);

		$provisioner = new ApplicationSuiteProvisioner(logger: $this->logger, suiteService: $this->suites);

		$this->assertSame(expected: 'CERT-PEM', actual: $provisioner->activeCertificate(applicationId: 'app-4'));
	}//end testActiveCertificateReadsTheApplicationSuite()

	/**
	 * An application without a suite has no certificate rather than an error.
	 *
	 * @return void
	 */
	public function testAMissingSuiteGivesNoCertificate(): void {
		$this->suites->method('getActiveSuite')->willThrowException(new RuntimeException('no suite'));

		$provisioner = new ApplicationSuiteProvisioner(logger: $this->logger, suiteService: $this->suites);

		$this->assertNull(actual: $provisioner->activeCertificate(applicationId: 'app-5'));
	}//end testAMissingSuiteGivesNoCertificate()
}//end class
