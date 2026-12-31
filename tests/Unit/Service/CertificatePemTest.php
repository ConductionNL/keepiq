<?php

/**
 * Keepiq CertificatePem Test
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
 * @spec openspec/specs/federated-sharing/spec.md#requirement-administrators-approve-and-pin-partner-instances
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Service\CertificatePem;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A PEM certificate is read strictly: exactly one block holding exactly one certificate.
 */
#[CoversClass(CertificatePem::class)]
class CertificatePemTest extends TestCase {

	/**
	 * The OpenSSL config file that declares the extension sections.
	 *
	 * @var string
	 */
	private string $config;

	/**
	 * Write a config with a CA section, a leaf section and a CA section whose keyUsage cannot sign certificates.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->config = (string)tempnam(sys_get_temp_dir(), 'keepiq-pem');
		file_put_contents(
			$this->config,
			"[req]\ndistinguished_name = dn\n[dn]\n"
			. "[ca]\nbasicConstraints = critical,CA:TRUE\nkeyUsage = critical,keyCertSign,cRLSign\n"
			. "[ca_bare]\nbasicConstraints = critical,CA:TRUE\n"
			. "[ca_no_sign]\nbasicConstraints = critical,CA:TRUE\nkeyUsage = critical,digitalSignature\n"
			. "[leaf]\nbasicConstraints = critical,CA:FALSE\nkeyUsage = critical,digitalSignature\n"
		);
	}//end setUp()

	/**
	 * Remove the config file.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		@unlink($this->config);
		parent::tearDown();
	}//end tearDown()

	/**
	 * A self-signed certificate with the given extension section, as PEM.
	 *
	 * @param string $section The extension section of the config
	 * @param int $days Days of validity
	 *
	 * @return string
	 */
	private function certificate(string $section, int $days = 30): string {
		$options = ['digest_alg' => 'sha256', 'config' => $this->config, 'x509_extensions' => $section];
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $this->config]);
		$csr = openssl_csr_new(['commonName' => 'keepiq-' . $section], $key, $options);
		openssl_x509_export(openssl_csr_sign($csr, null, $key, $days, $options), $pem);

		return $pem;
	}//end certificate()

	/**
	 * The DER bytes of a PEM.
	 *
	 * @param string $pem The PEM text
	 *
	 * @return string
	 */
	private function der(string $pem): string {
		return (string)base64_decode((string)preg_replace('/-----[^-]+-----|\s/', '', $pem));
	}//end der()

	/**
	 * A valid certificate gives its DER, its SHA-256 fingerprint and its public key.
	 *
	 * @return void
	 */
	public function testAValidCertificateExposesDerFingerprintAndKey(): void {
		$text = $this->certificate(section: 'ca');
		$pem = new CertificatePem(pem: $text);

		$this->assertSame(expected: $this->der(pem: $text), actual: $pem->der());
		$this->assertSame(expected: hash('sha256', $this->der(pem: $text)), actual: $pem->fingerprint());
		$this->assertMatchesRegularExpression(pattern: '/\A[0-9a-f]{64}\z/', string: $pem->fingerprint());
		$this->assertNotNull(actual: $pem->publicKey());
	}//end testAValidCertificateExposesDerFingerprintAndKey()

	/**
	 * Whitespace around and inside the block does not change the certificate.
	 *
	 * @return void
	 */
	public function testSurroundingWhitespaceIsAccepted(): void {
		$text = $this->certificate(section: 'leaf');
		$pem = new CertificatePem(pem: "\n\n  " . str_replace("\n", "\r\n", $text) . "\n\n");

		$this->assertSame(expected: $this->der(pem: $text), actual: $pem->der());
	}//end testSurroundingWhitespaceIsAccepted()

	/**
	 * Inputs that are not exactly one certificate.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function notOneCertificate(): array {
		return [
			'empty' => [''],
			'no block' => ['hello'],
			'empty block' => ["-----BEGIN CERTIFICATE-----\n-----END CERTIFICATE-----\n"],
			'not base64' => ["-----BEGIN CERTIFICATE-----\n!!!!\n-----END CERTIFICATE-----\n"],
			'not a certificate' => ["-----BEGIN CERTIFICATE-----\n" . base64_encode('not der at all') . "\n-----END CERTIFICATE-----\n"],
			'a private key' => ["-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----\n"],
		];
	}//end notOneCertificate()

	/**
	 * Anything but one certificate block is refused.
	 *
	 * @param string $text The PEM text
	 *
	 * @return void
	 */
	#[DataProvider('notOneCertificate')]
	public function testAnythingButOneCertificateIsRefused(string $text): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('not_one_certificate');

		new CertificatePem(pem: $text);
	}//end testAnythingButOneCertificateIsRefused()

	/**
	 * Two certificates in one text are refused, as is text before or after the block.
	 *
	 * @return void
	 */
	public function testASecondBlockOrSurroundingTextIsRefused(): void {
		$first = $this->certificate(section: 'leaf');
		$second = $this->certificate(section: 'leaf');

		foreach ([$first . $second, 'subject=x' . "\n" . $first, $first . 'trailer'] as $text) {
			try {
				new CertificatePem(pem: $text);
				$this->fail(message: 'Refused input was accepted.');
			} catch (InvalidArgumentException $refusal) {
				$this->assertSame(expected: 'not_one_certificate', actual: $refusal->getMessage());
			}
		}
	}//end testASecondBlockOrSurroundingTextIsRefused()

	/**
	 * Bytes after the certificate inside the DER are refused, because they would be hashed but not read.
	 *
	 * @return void
	 */
	public function testBytesAfterTheCertificateAreRefused(): void {
		$der = $this->der(pem: $this->certificate(section: 'leaf')) . "\x00\x00";
		$text = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";

		$this->expectException(InvalidArgumentException::class);
		new CertificatePem(pem: $text);
	}//end testBytesAfterTheCertificateAreRefused()

	/**
	 * A CA certificate is a valid CA during its validity window and not outside it.
	 *
	 * @return void
	 */
	public function testACaIsValidOnlyInsideItsWindow(): void {
		$pem = new CertificatePem(pem: $this->certificate(section: 'ca', days: 10));

		$this->assertTrue(condition: $pem->isCaValidAt(now: time()));
		$this->assertFalse(condition: $pem->isCaValidAt(now: time() - 86400));
		$this->assertFalse(condition: $pem->isCaValidAt(now: time() + (11 * 86400)));
	}//end testACaIsValidOnlyInsideItsWindow()

	/**
	 * A CA without a keyUsage counts as a CA; one whose keyUsage cannot sign certificates does not, nor does a leaf.
	 *
	 * @return void
	 */
	public function testKeyUsageAndBasicConstraintsDecideWhetherItIsACa(): void {
		$bare = new CertificatePem(pem: $this->certificate(section: 'ca_bare'));
		$noSign = new CertificatePem(pem: $this->certificate(section: 'ca_no_sign'));
		$leaf = new CertificatePem(pem: $this->certificate(section: 'leaf'));
		// Read the clock after signing: a certificate is not valid before the second it was signed in.
		$now = time();

		$this->assertTrue(condition: $bare->isCaValidAt(now: $now));
		$this->assertFalse(condition: $noSign->isCaValidAt(now: $now));
		$this->assertFalse(condition: $leaf->isCaValidAt(now: $now));
	}//end testKeyUsageAndBasicConstraintsDecideWhetherItIsACa()
}//end class
