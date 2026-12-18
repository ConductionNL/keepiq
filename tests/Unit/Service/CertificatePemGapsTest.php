<?php

/**
 * CertificatePem over a certificate whose public key does not load.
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

use OCA\Keepiq\Service\CertificatePem;
use OCA\Keepiq\Tests\Support\FunctionShadow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The public key of a certificate that parses but carries a malformed key.
 *
 * @covers \OCA\Keepiq\Service\CertificatePem
 */
#[CoversClass(CertificatePem::class)]
class CertificatePemGapsTest extends TestCase {

	/**
	 * The certificate is accepted, its public key is null.
	 *
	 * @return void
	 */
	public function testUnreadablePublicKeyIsNull(): void {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$csr = openssl_csr_new(['commonName' => 'broken-key'], $key, ['digest_alg' => 'sha256']);
		openssl_x509_export(openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256']), $valid);
		$der = base64_decode((string)preg_replace('/-----[^-]+-----|\s/', '', $valid));
		// Break the RSAPublicKey SEQUENCE tag: the certificate still parses, its key no longer loads.
		$der = str_replace(hex2bin('05000382010f003082010a'), hex2bin('05000382010f003182010a'), $der);

		$pem = new CertificatePem(pem: "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n");

		$this->assertSame(expected: hash('sha256', $der), actual: $pem->fingerprint());
		$this->assertNull(actual: $pem->publicKey());
	}//end testUnreadablePublicKeyIsNull()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * A certificate OpenSSL cannot parse into fields is never a valid CA.
	 *
	 * @return void
	 */
	public function testUnparseableCertificateIsNoValidCa(): void {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$csr = openssl_csr_new(['commonName' => 'root'], $key, ['digest_alg' => 'sha256']);
		openssl_x509_export(openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256']), $valid);
		$pem = new CertificatePem(pem: $valid);
		$asked = 0;
		FunctionShadow::override('openssl_x509_parse', static function () use (&$asked): bool {
			$asked++;
			return false;
		});

		$this->assertFalse(condition: $pem->isCaValidAt(now: time()));
		$this->assertSame(expected: 1, actual: $asked);
	}//end testUnparseableCertificateIsNoValidCa()
}//end class
