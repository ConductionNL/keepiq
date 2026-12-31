<?php

/**
 * Unit tests for the certificate failures of ApplicationJwkResolver.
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

use OCA\Keepiq\Db\Application;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Service\ApplicationJwkResolver;
use OCA\Keepiq\Support\JwkFactoryAdapter;
use OCA\Keepiq\Tests\Support\FunctionShadow;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A certificate that yields no usable public key is refused with a RuntimeException naming why.
 */
#[CoversClass(ApplicationJwkResolver::class)]
#[UsesClass(Application::class)]
#[UsesClass(EncryptionSuite::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
class ApplicationJwkResolverTest extends TestCase {

	/**
	 * A resolver whose application's active suite carries the given certificate.
	 *
	 * @param string $certificate The suite certificate
	 * @param JwkFactoryAdapter $factory The JWK factory
	 *
	 * @return ApplicationJwkResolver
	 */
	private function resolver(string $certificate, JwkFactoryAdapter $factory): ApplicationJwkResolver {
		$suite = new EncryptionSuite();
		$suite->setCertificate($certificate);
		$suites = $this->createMock(EncryptionSuiteMapper::class);
		$suites->method('findActiveByOwner')->willReturnMap([['application', 'app-1', $suite]]);

		return new ApplicationJwkResolver(suiteMapper: $suites, jwkFactory: $factory);
	}//end resolver()

	/**
	 * The application asking.
	 *
	 * @return Application
	 */
	private function application(): Application {
		$application = new Application();
		$application->setId('app-1');
		return $application;
	}//end application()

	/**
	 * A certificate openssl cannot read is refused before the JWK factory runs.
	 *
	 * @return void
	 */
	public function testAnUnreadableCertificateIsRefused(): void {
		$factory = $this->createMock(JwkFactoryAdapter::class);
		$factory->expects($this->never())->method('createFromKey');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Unable to extract public key from certificate');

		$this->resolver(certificate: 'not a certificate', factory: $factory)->forApplication(application: $this->application());
	}//end testAnUnreadableCertificateIsRefused()

	/**
	 * A public key the JWK factory refuses is reported as unsupported, with the factory's reason.
	 *
	 * @return void
	 */
	public function testAPublicKeyTheFactoryRefusesIsUnsupported(): void {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$csr = openssl_csr_new(['commonName' => 'app-1.keepiq'], $key, ['digest_alg' => 'sha256']);
		$x509 = openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256']);
		openssl_x509_export(certificate: $x509, output: $pem);
		$publicPem = openssl_pkey_get_details(openssl_pkey_get_public($pem))['key'];
		$factory = $this->createMock(JwkFactoryAdapter::class);
		$factory->expects($this->once())->method('createFromKey')->with($publicPem)
			->willThrowException(new \InvalidArgumentException('curve not supported'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Unsupported public key: curve not supported');

		$this->resolver(certificate: $pem, factory: $factory)->forApplication(application: $this->application());
	}//end testAPublicKeyTheFactoryRefusesIsUnsupported()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * A certificate whose public-key details OpenSSL cannot read is refused before the factory runs.
	 *
	 * @return void
	 */
	public function testUnreadablePublicKeyDetailsAreRefused(): void {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$csr = openssl_csr_new(['commonName' => 'app-1.keepiq'], $key, ['digest_alg' => 'sha256']);
		$x509 = openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256']);
		openssl_x509_export(certificate: $x509, output: $pem);
		FunctionShadow::override('openssl_pkey_get_details', static fn (): bool => false);
		$factory = $this->createMock(JwkFactoryAdapter::class);
		$factory->expects($this->never())->method('createFromKey');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Unable to read public-key details');

		$this->resolver(certificate: $pem, factory: $factory)->forApplication(application: $this->application());
	}//end testUnreadablePublicKeyDetailsAreRefused()
}//end class
