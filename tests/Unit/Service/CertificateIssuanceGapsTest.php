<?php

/**
 * The fallbacks of CertificateIssuanceService::signPublicKey that openssl
 * alone does not reach: a refused CSR, an unreadable assembled certificate
 * and a key that is not RSA.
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
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Service\CertificateIssuanceService;
use OCA\Keepiq\Service\LeafIssuance;
use OCA\Keepiq\Service\SigningIntermediate;
use OCA\Keepiq\Service\X509CertificateAssembler;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * signPublicKey when openssl cannot issue, or the issued key cannot be compared.
 *
 * @covers \OCA\Keepiq\Service\CertificateIssuanceService
 */
#[CoversClass(CertificateIssuanceService::class)]
#[UsesClass(CACertificate::class)]
#[UsesClass(LeafIssuance::class)]
#[UsesClass(SigningIntermediate::class)]
class CertificateIssuanceGapsTest extends TestCase {

	/**
	 * The intermediate certificate PEM.
	 *
	 * @var string
	 */
	private string $caCert = '';

	/**
	 * The intermediate private key PEM.
	 *
	 * @var string
	 */
	private string $caKey = '';

	/**
	 * The phpseclib assembler double.
	 *
	 * @var X509CertificateAssembler&MockObject
	 */
	private X509CertificateAssembler&MockObject $assembler;

	/**
	 * Set up a self-signed intermediate and the assembler double.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		openssl_pkey_export($key, $this->caKey);
		$csr = openssl_csr_new(['commonName' => 'Test CA'], $key, ['digest_alg' => 'sha256']);
		openssl_x509_export(openssl_csr_sign($csr, null, $key, 3650, ['digest_alg' => 'sha256'], 1), $this->caCert);
		$this->assembler = $this->createMock(originalClassName: X509CertificateAssembler::class);
	}//end setUp()

	/**
	 * The service over the test intermediate and the assembler double.
	 *
	 * @return CertificateIssuanceService
	 */
	private function service(): CertificateIssuanceService {
		$intermediate = new CACertificate();
		$intermediate->setCertificate($this->caCert);
		$intermediate->setPrivateKey('sealed');
		$mapper = $this->createMock(originalClassName: CACertificateMapper::class);
		$mapper->method('findActiveIntermediate')->willReturn($intermediate);
		$crypto = $this->createMock(originalClassName: ICrypto::class);
		$crypto->method('decrypt')->willReturn($this->caKey);

		return new CertificateIssuanceService(
			caCertificateMapper: $mapper,
			suiteMapper: $this->createMock(originalClassName: EncryptionSuiteMapper::class),
			crypto: $crypto,
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			assembler: $this->assembler,
		);
	}//end service()

	/**
	 * A private key PEM, its public key PEM and a self-signed certificate for it.
	 *
	 * @param array<string,mixed> $options The openssl_pkey_new options
	 *
	 * @return array{0:string,1:string,2:string}
	 */
	private function keyWithCertificate(array $options): array {
		$key = openssl_pkey_new($options);
		openssl_pkey_export($key, $private);
		$csr = openssl_csr_new(['commonName' => 'self'], $key, ['digest_alg' => 'sha256']);
		openssl_x509_export(openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256']), $cert);

		return [$private, openssl_pkey_get_details($key)['key'], $cert];
	}//end keyWithCertificate()

	/**
	 * A common name longer than X.509 allows makes openssl refuse the CSR,
	 * and the assembler issues instead.
	 *
	 * @return void
	 */
	public function testRefusedCsrFallsBackToTheAssembler(): void {
		[$private, $public, $cert] = $this->keyWithCertificate(options: ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$commonName = str_repeat('n', 65);
		$this->assembler->expects($this->once())->method('issueForPublicKey')
			->with($public, $this->callback(callback: static fn (array $dn): bool => $dn['id-at-commonName'] === $commonName))
			->willReturn($cert);

		$this->assertSame(
			expected: $cert,
			actual: $this->service()->signPublicKey(publicKeyPem: $public, commonName: $commonName, privateKeyPem: $private)
		);
	}//end testRefusedCsrFallsBackToTheAssembler()

	/**
	 * An assembled certificate that does not parse is refused, not handed out.
	 *
	 * @return void
	 */
	public function testUnreadableAssembledCertificateIsRefused(): void {
		[, $public] = $this->keyWithCertificate(options: ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		[$other] = $this->keyWithCertificate(options: ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$this->assembler->expects($this->once())->method('issueForPublicKey')->willReturn('not a certificate');

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'Refusing to issue a certificate that does not carry the submitted public key');

		$this->service()->signPublicKey(publicKeyPem: $public, commonName: 'erin', privateKeyPem: $other);
	}//end testUnreadableAssembledCertificateIsRefused()

	/**
	 * A key without an RSA modulus cannot be shown to match, so it is refused
	 * after both paths were tried.
	 *
	 * @return void
	 */
	public function testNonRsaKeyIsRefused(): void {
		[$private, $public, $cert] = $this->keyWithCertificate(options: ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		$this->assembler->expects($this->once())->method('issueForPublicKey')->willReturn($cert);

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'Refusing to issue a certificate that does not carry the submitted public key');

		$this->service()->signPublicKey(publicKeyPem: $public, commonName: 'frank', privateKeyPem: $private);
	}//end testNonRsaKeyIsRefused()
}//end class
