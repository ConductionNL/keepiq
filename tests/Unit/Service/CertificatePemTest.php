<?php

/**
 * Unit tests for CertificatePem.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Service\CertificatePem;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the strict PEM certificate reader.
 */
class CertificatePemTest extends TestCase {
	/**
	 * A self-signed certificate with the given basic constraints and key usage.
	 *
	 * @param bool        $ca       Whether the certificate is a CA
	 * @param string|null $keyUsage The keyUsage extension value, or null for none
	 *
	 * @return string The PEM text
	 */
	private function pem(bool $ca, ?string $keyUsage = null): string {
		$lines = ['[req]', 'distinguished_name=dn', 'x509_extensions=ext', 'prompt=no', '[dn]', 'CN=keepiq-test', '[ext]'];
		$lines[] = ($ca === true) ? 'basicConstraints=critical,CA:TRUE' : 'basicConstraints=CA:FALSE';
		if ($keyUsage !== null) {
			$lines[] = 'keyUsage=' . $keyUsage;
		}

		$file = tempnam(sys_get_temp_dir(), 'kcnf');
		file_put_contents($file, implode("\n", $lines) . "\n");
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $file]);
		$csr = openssl_csr_new(['commonName' => 'keepiq-test'], $key, ['config' => $file, 'x509_extensions' => 'ext']);
		$cert = openssl_csr_sign($csr, null, $key, 1, ['config' => $file, 'x509_extensions' => 'ext']);
		openssl_x509_export($cert, $out);
		unlink($file);

		return $out;
	}//end pem()

	/**
	 * A well-formed certificate gives its DER and the SHA-256 of that DER as lowercase hex.
	 *
	 * @return void
	 */
	public function testItReadsTheDerAndFingerprintOfOneCertificate(): void {
		$pem = $this->pem(ca: true);
		$certificate = new CertificatePem(pem: $pem);

		preg_match('/-----BEGIN CERTIFICATE-----(.+)-----END CERTIFICATE-----/s', $pem, $match);
		$der = base64_decode(preg_replace('/\s+/', '', $match[1]), true);

		$this->assertSame($der, $certificate->der());
		$this->assertSame(hash('sha256', $der), $certificate->fingerprint());
		$this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $certificate->fingerprint());
		$this->assertInstanceOf(OpenSSLAsymmetricKey::class, $certificate->publicKey());
	}//end testItReadsTheDerAndFingerprintOfOneCertificate()

	/**
	 * Text that is not exactly one certificate block is refused.
	 *
	 * @return void
	 */
	public function testAnythingButOneCertificateBlockIsRefused(): void {
		$pem = $this->pem(ca: true);
		$cases = [
			'empty' => '',
			'no block' => 'just text',
			'two blocks' => $pem . $pem,
			'text after the block' => $pem . "trailing\n",
			'bad base64 body' => "-----BEGIN CERTIFICATE-----\n!!!!\n-----END CERTIFICATE-----\n",
			'not a certificate' => "-----BEGIN CERTIFICATE-----\nQUJDRA==\n-----END CERTIFICATE-----\n",
		];

		foreach ($cases as $label => $text) {
			try {
				new CertificatePem(pem: $text);
				$this->fail('Expected a refusal for: ' . $label);
			} catch (InvalidArgumentException $exception) {
				$this->assertSame('not_one_certificate', $exception->getMessage(), $label);
			}
		}
	}//end testAnythingButOneCertificateBlockIsRefused()

	/**
	 * Bytes after the certificate inside the block are refused, as they would be hashed but never read.
	 *
	 * @return void
	 */
	public function testBytesAfterTheCertificateAreRefused(): void {
		$pem = $this->pem(ca: true);
		preg_match('/-----BEGIN CERTIFICATE-----(.+)-----END CERTIFICATE-----/s', $pem, $match);
		$der = base64_decode(preg_replace('/\s+/', '', $match[1]), true) . 'EXTRA';
		$padded = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";

		$this->expectException(InvalidArgumentException::class);
		new CertificatePem(pem: $padded);
	}//end testBytesAfterTheCertificateAreRefused()

	/**
	 * A CA certificate is valid inside its window and not before or after it.
	 *
	 * @return void
	 */
	public function testACaCertificateIsValidOnlyInsideItsWindow(): void {
		$certificate = new CertificatePem(pem: $this->pem(ca: true));
		$now = time();

		$this->assertTrue($certificate->isCaValidAt(now: $now));
		$this->assertFalse($certificate->isCaValidAt(now: $now - 86400 * 2));
		$this->assertFalse($certificate->isCaValidAt(now: $now + 86400 * 3));
	}//end testACaCertificateIsValidOnlyInsideItsWindow()

	/**
	 * A certificate that is not a CA is never a valid CA.
	 *
	 * @return void
	 */
	public function testALeafCertificateIsNotAValidCa(): void {
		$certificate = new CertificatePem(pem: $this->pem(ca: false));

		$this->assertFalse($certificate->isCaValidAt(now: time()));
	}//end testALeafCertificateIsNotAValidCa()

	/**
	 * A keyUsage that does not allow signing certificates makes the CA invalid; one that does keeps it valid.
	 *
	 * @return void
	 */
	public function testAKeyUsageMustAllowSigningCertificates(): void {
		$withoutSigning = new CertificatePem(pem: $this->pem(ca: true, keyUsage: 'digitalSignature'));
		$withSigning = new CertificatePem(pem: $this->pem(ca: true, keyUsage: 'keyCertSign'));

		$this->assertFalse($withoutSigning->isCaValidAt(now: time()));
		$this->assertTrue($withSigning->isCaValidAt(now: time()));
	}//end testAKeyUsageMustAllowSigningCertificates()
}//end class
