<?php

/**
 * CertificateIssuanceService::reissueSuiteCertificate: every case in which the
 * existing certificate is kept, and the one in which the new one is stored.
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

use OCA\Keepiq\Db\CACertificate;
use OCA\Keepiq\Db\CACertificateMapper;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Service\CertificateIssuanceService;
use OCA\Keepiq\Service\SigningIntermediate;
use OCA\Keepiq\Service\X509CertificateAssembler;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The zero-knowledge guards of a certificate re-issue.
 *
 * @spec openspec/specs/certificate-lifecycle/spec.md
 */
#[CoversClass(CertificateIssuanceService::class)]
#[UsesClass(SigningIntermediate::class)]
#[UsesClass(EncryptionSuite::class)]
#[UsesClass(CACertificate::class)]
#[AllowMockObjectsWithoutExpectations]
class CertificateReissueGuardsTest extends TestCase {

	/**
	 * The suite mapper double.
	 *
	 * @var EncryptionSuiteMapper&MockObject
	 */
	private EncryptionSuiteMapper&MockObject $suites;

	/**
	 * The CA mapper double.
	 *
	 * @var CACertificateMapper&MockObject
	 */
	private CACertificateMapper&MockObject $ca;

	/**
	 * The assembler double.
	 *
	 * @var X509CertificateAssembler&MockObject
	 */
	private X509CertificateAssembler&MockObject $assembler;

	/**
	 * The warnings logged.
	 *
	 * @var string[]
	 */
	private array $warnings = [];

	/**
	 * The service under test.
	 *
	 * @var CertificateIssuanceService
	 */
	private CertificateIssuanceService $service;

	/**
	 * Set up the service; the CA has an active intermediate unless a test removes it.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->suites = $this->createMock(EncryptionSuiteMapper::class);
		$this->ca = $this->createMock(CACertificateMapper::class);
		$this->assembler = $this->createMock(X509CertificateAssembler::class);
		$crypto = $this->createStub(ICrypto::class);
		$crypto->method('decrypt')->willReturnArgument(0);
		$logger = $this->createStub(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message): void {
			$this->warnings[] = $message;
		});

		$this->service = new CertificateIssuanceService(
			caCertificateMapper: $this->ca,
			suiteMapper: $this->suites,
			crypto: $crypto,
			logger: $logger,
			assembler: $this->assembler,
		);
	}//end setUp()

	/**
	 * Give the CA an active intermediate.
	 *
	 * @return void
	 */
	private function withIntermediate(): void {
		$intermediate = new CACertificate();
		$intermediate->setCertificate('INTERMEDIATE CERT');
		$intermediate->setPrivateKey('INTERMEDIATE KEY');
		$this->ca->method('findActiveIntermediate')->willReturn($intermediate);
	}//end withIntermediate()

	/**
	 * A self-signed certificate over a new key of the given type.
	 *
	 * @param int $type OPENSSL_KEYTYPE_RSA or OPENSSL_KEYTYPE_EC
	 *
	 * @return array{0:string,1:\OpenSSLAsymmetricKey} certificate PEM and key
	 */
	private static function certificate(int $type = OPENSSL_KEYTYPE_RSA, ?\OpenSSLAsymmetricKey $key = null): array {
		$options = ['private_key_type' => $type, 'private_key_bits' => 2048];
		if ($type === OPENSSL_KEYTYPE_EC) {
			$options = ['private_key_type' => $type, 'curve_name' => 'prime256v1'];
		}

		$key ??= openssl_pkey_new($options);
		$csr = openssl_csr_new(['commonName' => 'alice'], $key, ['digest_alg' => 'sha256']);
		openssl_x509_export(openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256']), $pem);
		return [$pem, $key];
	}//end certificate()

	/**
	 * A suite holding the given certificate.
	 *
	 * @param string|null $certificate The certificate PEM
	 *
	 * @return EncryptionSuite
	 */
	private static function suite(?string $certificate): EncryptionSuite {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setOwnerId('alice');
		$suite->setCertificate($certificate);
		return $suite;
	}//end suite()

	/**
	 * A suite without a certificate is not re-issued and the CA is not asked.
	 *
	 * @return void
	 */
	public function testASuiteWithoutACertificateIsNotReissued(): void {
		$this->ca->expects($this->never())->method('findActiveIntermediate');
		$this->suites->expects($this->never())->method('update');

		$this->assertFalse($this->service->reissueSuiteCertificate(suite: self::suite(certificate: '')));
		$this->assertFalse($this->service->reissueSuiteCertificate(suite: self::suite(certificate: null)));
	}//end testASuiteWithoutACertificateIsNotReissued()

	/**
	 * Without an active intermediate there is nothing to sign with.
	 *
	 * @return void
	 */
	public function testWithoutAnIntermediateNothingIsReissued(): void {
		$this->ca->method('findActiveIntermediate')->willThrowException(new DoesNotExistException('none'));
		$this->assembler->expects($this->never())->method('resignPreservingSubject');
		$this->suites->expects($this->never())->method('update');

		$this->assertFalse($this->service->reissueSuiteCertificate(suite: self::suite(certificate: self::certificate()[0])));
	}//end testWithoutAnIntermediateNothingIsReissued()

	/**
	 * An unreadable existing certificate is kept, with a warning, and never re-signed.
	 *
	 * @return void
	 */
	public function testAnUnreadableCertificateIsKept(): void {
		$this->withIntermediate();
		$this->assembler->expects($this->never())->method('resignPreservingSubject');
		$this->suites->expects($this->never())->method('update');

		$this->assertFalse($this->service->reissueSuiteCertificate(suite: self::suite(certificate: 'not a certificate')));
		$this->assertCount(1, $this->warnings);
		$this->assertStringContainsString('re-issue kept existing certificate for suite suite-1', $this->warnings[0]);
	}//end testAnUnreadableCertificateIsKept()

	/**
	 * Re-sign results that are empty, not RSA, or over another key are all rejected.
	 *
	 * @return void
	 */
	public function testAResignThatLosesThePublicKeyIsRejected(): void {
		$this->withIntermediate();
		[$oldPem] = self::certificate();
		$results = ['', self::certificate(type: OPENSSL_KEYTYPE_EC)[0], self::certificate()[0]];
		$this->assembler->method('resignPreservingSubject')->willReturnOnConsecutiveCalls(...$results);
		$this->suites->expects($this->never())->method('update');

		foreach ($results as $ignored) {
			$suite = self::suite(certificate: $oldPem);
			$this->assertFalse($this->service->reissueSuiteCertificate(suite: $suite));
			$this->assertSame($oldPem, $suite->getCertificate());
		}

		$this->assertCount(3, $this->warnings);
	}//end testAResignThatLosesThePublicKeyIsRejected()

	/**
	 * A re-sign over the same key is stored.
	 *
	 * @return void
	 */
	public function testAResignOverTheSameKeyIsStored(): void {
		$this->withIntermediate();
		[$oldPem, $key] = self::certificate();
		[$newPem] = self::certificate(key: $key);
		$this->assembler->expects($this->once())->method('resignPreservingSubject')
			->with($oldPem, 'INTERMEDIATE CERT', 'INTERMEDIATE KEY', 'alice')
			->willReturn($newPem);
		$suite = self::suite(certificate: $oldPem);
		$this->suites->expects($this->once())->method('update')->with($suite);

		$this->assertTrue($this->service->reissueSuiteCertificate(suite: $suite));
		$this->assertSame($newPem, $suite->getCertificate());
		$this->assertSame([], $this->warnings);
	}//end testAResignOverTheSameKeyIsStored()
}//end class
