<?php

/**
 * Edge cases of encryption-suite provisioning and re-issue.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Service\CertificateAuthorityService;
use OCA\Keepiq\Service\EncryptionSuiteProvisioningService;
use OCA\Keepiq\Service\SuiteSetupGuard;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * An application suite needs a CSR; a re-issue needs a readable certificate
 * and names a known user by their cloud id.
 */
#[CoversClass(EncryptionSuiteProvisioningService::class)]
#[UsesClass(SuiteSetupGuard::class)]
#[UsesClass(EncryptionSuite::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
final class EncryptionSuiteProvisioningEdgesTest extends TestCase {
	/**
	 * The CA double.
	 *
	 * @var CertificateAuthorityService&MockObject
	 */
	private CertificateAuthorityService $ca;

	/**
	 * The user manager double.
	 *
	 * @var IUserManager&MockObject
	 */
	private IUserManager $users;

	/**
	 * Fresh doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->ca = $this->createMock(CertificateAuthorityService::class);
		$this->users = $this->createMock(IUserManager::class);
	}//end setUp()

	/**
	 * An application suite without a CSR is refused before anything is read.
	 *
	 * @return void
	 */
	public function testAnApplicationSuiteNeedsACsr(): void {
		$this->ca->expects($this->never())->method('signPublicKey');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('csrPem is required');
		$this->service()->provisionForApplication(applicationId: 'app-1', csrPem: '');
	}//end testAnApplicationSuiteNeedsACsr()

	/**
	 * A suite whose certificate holds no public key cannot be re-issued.
	 *
	 * @return void
	 */
	public function testAnUnreadableCertificateIsNotReissued(): void {
		$suite = new EncryptionSuite();
		$suite->setCertificate('not a certificate');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$this->ca->expects($this->never())->method('signPublicKey');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Could not extract public key from suite certificate');
		$this->service()->reissueCertificateForSuite(suite: $suite);
	}//end testAnUnreadableCertificateIsNotReissued()

	/**
	 * A known user's suite is re-signed under their cloud id, over the same public key.
	 *
	 * @return void
	 */
	public function testAKnownUsersSuiteIsReissuedUnderTheirCloudId(): void {
		$config = ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
		$key = openssl_pkey_new($config);
		$csr = openssl_csr_new(['CN' => 'alice'], $key, $config);
		openssl_x509_export(openssl_csr_sign($csr, null, $key, 1, $config), $certificate);
		$publicKeyPem = openssl_pkey_get_details($key)['key'];

		$suite = new EncryptionSuite();
		$suite->setCertificate($certificate);
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$user = $this->createStub(IUser::class);
		$user->method('getCloudId')->willReturn('alice@cloud.example.test');
		$this->users->method('get')->willReturnMap([['alice', $user]]);
		$this->ca->expects($this->once())->method('signPublicKey')
			->with($publicKeyPem, 'alice@cloud.example.test')
			->willReturn('NEW-CERT');

		$this->assertSame('NEW-CERT', $this->service()->reissueCertificateForSuite(suite: $suite));
	}//end testAKnownUsersSuiteIsReissuedUnderTheirCloudId()

	/**
	 * The service under test.
	 *
	 * @return EncryptionSuiteProvisioningService
	 */
	private function service(): EncryptionSuiteProvisioningService {
		return new EncryptionSuiteProvisioningService(
			mapper: $this->createStub(EncryptionSuiteMapper::class),
			caService: $this->ca,
			appConfig: $this->createStub(IAppConfig::class),
			userManager: $this->users,
			logger: $this->createStub(LoggerInterface::class),
		);
	}//end service()
}//end class
