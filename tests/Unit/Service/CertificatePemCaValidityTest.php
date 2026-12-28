<?php

/**
 * Unit tests for CertificatePem::isCaValidAt.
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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A certificate is a valid CA only with CA:TRUE, a keyUsage (when present) that
 * allows signing certificates, and a time inside its validity.
 *
 * @covers \OCA\Keepiq\Service\CertificatePem
 */
#[CoversClass(CertificatePem::class)]
class CertificatePemCaValidityTest extends TestCase {
	/**
	 * The OpenSSL config file with one extension section per certificate kind.
	 *
	 * @var string
	 */
	private string $config = '';

	/**
	 * Write the extension sections the certificates are signed with.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->config = (string)tempnam(sys_get_temp_dir(), 'kq-ca');
		file_put_contents(
			$this->config,
			"[req]\ndistinguished_name = dn\n[dn]\n"
			. "[ca]\nbasicConstraints = critical, CA:TRUE\nkeyUsage = critical, keyCertSign, cRLSign\n"
			. "[ca_any_usage]\nbasicConstraints = critical, CA:TRUE\n"
			. "[ca_no_sign]\nbasicConstraints = critical, CA:TRUE\nkeyUsage = critical, digitalSignature\n"
			. "[leaf]\nbasicConstraints = CA:FALSE\nkeyUsage = digitalSignature\n"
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
	 * A self-signed certificate with the given extension section, valid for 30 days from now.
	 *
	 * @param string $section The extension section.
	 *
	 * @return CertificatePem
	 */
	private function certificate(string $section): CertificatePem {
		$options = ['config' => $this->config, 'digest_alg' => 'sha256', 'x509_extensions' => $section];
		$key     = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $this->config]);
		$csr     = openssl_csr_new(['commonName' => $section], $key, $options);
		openssl_x509_export(openssl_csr_sign($csr, null, $key, 30, $options), $pem);

		return new CertificatePem(pem: $pem);
	}//end certificate()

	/**
	 * A CA certificate is valid inside its validity, not before and not after.
	 *
	 * @return void
	 */
	public function testCaIsValidOnlyInsideItsValidity(): void {
		$ca = $this->certificate(section: 'ca');

		$this->assertTrue(condition: $ca->isCaValidAt(now: time()));
		$this->assertFalse(condition: $ca->isCaValidAt(now: time() - 86400));
		$this->assertFalse(condition: $ca->isCaValidAt(now: time() + (31 * 86400)));
	}//end testCaIsValidOnlyInsideItsValidity()

	/**
	 * A CA certificate without a keyUsage is valid; one whose keyUsage does not allow signing certificates is not.
	 *
	 * @return void
	 */
	public function testKeyUsageMustAllowSigningCertificatesWhenPresent(): void {
		$this->assertTrue(condition: $this->certificate(section: 'ca_any_usage')->isCaValidAt(now: time()));
		$this->assertFalse(condition: $this->certificate(section: 'ca_no_sign')->isCaValidAt(now: time()));
	}//end testKeyUsageMustAllowSigningCertificatesWhenPresent()

	/**
	 * A leaf certificate is never a valid CA.
	 *
	 * @return void
	 */
	public function testLeafIsNoCa(): void {
		$this->assertFalse(condition: $this->certificate(section: 'leaf')->isCaValidAt(now: time()));
	}//end testLeafIsNoCa()
}//end class
