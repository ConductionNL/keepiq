<?php

/**
 * The key facts CertificateLifecycleService reads from certificates whose
 * public key is unreadable, Diffie-Hellman, or of a type it does not name.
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

use OCA\Keepiq\Db\CACertificateMapper;
use OCA\Keepiq\Db\CertificateMetadataMapper;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretTypeMapper;
use OCA\Keepiq\Service\CertificateIssuanceService;
use OCA\Keepiq\Service\CertificateLifecycleService;
use OCA\Keepiq\Service\CertificateMetadataService;
use OCA\Keepiq\Service\SecretService;
use OCA\Keepiq\Tests\Support\FunctionShadow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The keyType and keyBits of parseCaCertificate for the less common keys.
 *
 * @covers \OCA\Keepiq\Service\CertificateLifecycleService
 */
#[CoversClass(CertificateLifecycleService::class)]
#[UsesClass(CertificateMetadataService::class)]
class CertificateLifecycleGapsTest extends TestCase {

	/**
	 * A certificate (CN=dh) whose subject key is a 512-bit Diffie-Hellman key.
	 *
	 * @var string
	 */
	private const DH_CERT = "-----BEGIN CERTIFICATE-----\n"
		. "MIIBgzCB7QIBBzANBgkqhkiG9w0BAQsFADANMQswCQYDVQQDDAJjYTAeFw0yNjEy\n"
		. "MDgyMjA1MTRaFw0zNjEyMDUyMjA1MTRaMA0xCzAJBgNVBAMMAmRoMIGaMFMGCSqG\n"
		. "SIb3DQEDATBGAkEAg/FRiDGu/zfDWixGHOjUB5FGXhGjxPIIL0NAxnvoglJyDnIx\n"
		. "eV0OnHNW3Ec2w69m0GngkGNSbcAaYVWtnO+2LwIBAgNDAAJAG1Pm9yD38TTC4VNV\n"
		. "fNPYdBEthwl1Zr9Z1VSm4IbVhrDCn6XTDnLFaehVJxIs5W8kZ0hsSIG9OWqn0hk/\n"
		. "6HPrkDANBgkqhkiG9w0BAQsFAAOBgQAAvwKU2Yrr7k76IEhazRAj4hP2rNAWw4Z6\n"
		. "hwCA9Tzp+SX49FvCFdBd2O414t3Wt4Mk/IOOY/3oZYfAjVgLSNbmF4Hx5wviF12o\n"
		. "3whNw4MEdmt1/BKyjFl6YAeEqS/Uhzt7j85AFhnWqVGAOthReqTs6k8L6cLFTjY7\n"
		. "mz96wbo5mA==\n"
		. "-----END CERTIFICATE-----\n";

	/**
	 * A self-signed Ed25519 certificate (CN=ed).
	 *
	 * @var string
	 */
	private const ED25519_CERT = "-----BEGIN CERTIFICATE-----\n"
		. "MIIBLjCB4aADAgECAhRT8i0tAuJIkWn9N8lUoCQ1oAKSEzAFBgMrZXAwDTELMAkG\n"
		. "A1UEAwwCZWQwHhcNMjYxMjA4MjIwNTE0WhcNMzYxMjA1MjIwNTE0WjANMQswCQYD\n"
		. "VQQDDAJlZDAqMAUGAytlcAMhAN63lA0Xojf2tIYJ6z19ByORTy7clkAF2Tao5yUr\n"
		. "5bH0o1MwUTAdBgNVHQ4EFgQUGa1eaQWeBuEeX1Rtxb9tSN7f+LowHwYDVR0jBBgw\n"
		. "FoAUGa1eaQWeBuEeX1Rtxb9tSN7f+LowDwYDVR0TAQH/BAUwAwEB/zAFBgMrZXAD\n"
		. "QQB/UTn6QmANAJ9UdHp8xhWT3i+XeiAkizbOvgiQXAwkaL8XfCupEVDZizZM59Mj\n"
		. "jJNdDgml9UPoBFuv6AASrp0K\n"
		. "-----END CERTIFICATE-----\n";

	/**
	 * The service over mocked collaborators; parseCaCertificate touches none of them.
	 *
	 * @return CertificateLifecycleService
	 */
	private function service(): CertificateLifecycleService {
		$metadataMapper = $this->createMock(originalClassName: CertificateMetadataMapper::class);
		$secretMapper = $this->createMock(originalClassName: SecretMapper::class);

		return new CertificateLifecycleService(
			metadataMapper: $metadataMapper,
			secretMapper: $secretMapper,
			suiteMapper: $this->createMock(originalClassName: EncryptionSuiteMapper::class),
			caMapper: $this->createMock(originalClassName: CACertificateMapper::class),
			metadataService: new CertificateMetadataService(
				metadataMapper: $metadataMapper,
				secretMapper: $secretMapper,
				typeMapper: $this->createMock(originalClassName: SecretTypeMapper::class),
				secretService: $this->createMock(originalClassName: SecretService::class),
			),
			issuanceService: $this->createMock(originalClassName: CertificateIssuanceService::class),
			eventDispatcher: null,
		);
	}//end service()

	/**
	 * A self-signed RSA certificate whose RSAPublicKey SEQUENCE tag is broken:
	 * the certificate still parses, its public key does not load.
	 *
	 * @return string
	 */
	private static function unreadableKeyCertificate(): string {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$csr = openssl_csr_new(['commonName' => 'broken-key'], $key, ['digest_alg' => 'sha256']);
		openssl_x509_export(openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256']), $pem);
		$der = base64_decode((string)preg_replace('/-----[^-]+-----|\s/', '', $pem));
		$der = str_replace(hex2bin('05000382010f003082010a'), hex2bin('05000382010f003182010a'), $der);

		return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
	}//end unreadableKeyCertificate()

	/**
	 * A certificate whose public key cannot be loaded still parses, with no key facts.
	 *
	 * @return void
	 */
	public function testUnreadablePublicKeyYieldsNoKeyFacts(): void {
		$parsed = $this->service()->parseCaCertificate(pem: self::unreadableKeyCertificate());

		$this->assertIsArray(actual: $parsed);
		$this->assertStringContainsString(needle: 'broken-key', haystack: $parsed['subject']);
		$this->assertNull(actual: $parsed['keyType']);
		$this->assertNull(actual: $parsed['keyBits']);
	}//end testUnreadablePublicKeyYieldsNoKeyFacts()

	/**
	 * A Diffie-Hellman subject key is named DH, with its size.
	 *
	 * @return void
	 */
	public function testDiffieHellmanKeyIsNamedDh(): void {
		$parsed = $this->service()->parseCaCertificate(pem: self::DH_CERT);

		$this->assertIsArray(actual: $parsed);
		$this->assertSame(expected: 'DH', actual: $parsed['keyType']);
		$this->assertSame(expected: 512, actual: $parsed['keyBits']);
	}//end testDiffieHellmanKeyIsNamedDh()

	/**
	 * A key type outside RSA, EC, DSA and DH has no name but keeps its size.
	 *
	 * @return void
	 */
	public function testUnnamedKeyTypeHasNoKeyType(): void {
		$parsed = $this->service()->parseCaCertificate(pem: self::ED25519_CERT);

		$this->assertIsArray(actual: $parsed);
		$this->assertNull(actual: $parsed['keyType']);
		$this->assertSame(expected: 256, actual: $parsed['keyBits']);
	}//end testUnnamedKeyTypeHasNoKeyType()

	/**
	 * A parsed certificate carries its serial, SHA-256 fingerprint and validity window.
	 *
	 * @return void
	 */
	public function testParsedCertificateCarriesSerialFingerprintAndValidity(): void {
		$key = openssl_pkey_new(options: ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$csr = openssl_csr_new(distinguished_names: ['commonName' => 'serial-check'], private_key: $key);
		$cert = openssl_csr_sign(csr: $csr, ca_certificate: null, private_key: $key, days: 10, options: [], serial: 4242);
		openssl_x509_export(certificate: $cert, output: $pem);

		$parsed = $this->service()->parseCaCertificate(pem: $pem);

		$this->assertIsArray(actual: $parsed);
		$this->assertSame(expected: '1092', actual: ltrim(string: $parsed['serial'], characters: '0'));
		$this->assertSame(expected: 'sha256:' . openssl_x509_fingerprint(certificate: $pem, digest_algo: 'sha256'), actual: $parsed['fingerprintSha256']);
		$this->assertSame(expected: 10 * 86400, actual: strtotime(datetime: $parsed['notAfter']) - strtotime(datetime: $parsed['notBefore']));
	}//end testParsedCertificateCarriesSerialFingerprintAndValidity()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * A loaded public key whose details OpenSSL cannot read yields no key facts, the certificate still parses.
	 *
	 * @return void
	 */
	public function testUnreadableKeyDetailsYieldNoKeyFacts(): void {
		FunctionShadow::override('openssl_pkey_get_details', static fn (): bool => false);

		$parsed = $this->service()->parseCaCertificate(pem: self::ED25519_CERT);

		$this->assertIsArray(actual: $parsed);
		$this->assertStringContainsString(needle: 'ed', haystack: $parsed['subject']);
		$this->assertNull(actual: $parsed['keyType']);
		$this->assertNull(actual: $parsed['keyBits']);
	}//end testUnreadableKeyDetailsYieldNoKeyFacts()
}//end class
