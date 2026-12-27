<?php

/**
 * RootRenewalSignature and ApplicationSuiteProvisioner give no answer
 * (null) when they cannot: a PEM that is no certificate, a key that cannot
 * sign, no suite service wired, or no active suite.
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

use OCA\Keepiq\Exception\SuiteBlockedException;
use OCA\Keepiq\Service\ApplicationSuiteProvisioner;
use OCA\Keepiq\Service\CertificatePem;
use OCA\Keepiq\Service\EncryptionSuiteService;
use OCA\Keepiq\Service\RootRenewalSignature;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(RootRenewalSignature::class)]
#[CoversClass(ApplicationSuiteProvisioner::class)]
#[UsesClass(CertificatePem::class)]
class SuiteCertificateGapsTest extends TestCase {
	/**
	 * A fresh EC private key.
	 *
	 * @return OpenSSLAsymmetricKey
	 */
	private static function ecKey(): OpenSSLAsymmetricKey {
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);

		return $key;
	}//end ecKey()

	/**
	 * A self-signed certificate as PEM.
	 *
	 * @return string
	 */
	private static function certificatePem(): string {
		$key = self::ecKey();
		$csr = openssl_csr_new(['commonName' => 'Keepiq test root'], $key, ['digest_alg' => 'sha256']);
		$x509 = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
		openssl_x509_export($x509, $pem);

		return $pem;
	}//end certificatePem()

	/**
	 * Text that is no certificate is not signed.
	 *
	 * @return void
	 */
	public function testSignReturnsNullForAPemThatIsNoCertificate(): void {
		$this->assertNull((new RootRenewalSignature())->sign(newRootPem: 'not a certificate', previousKey: self::ecKey()));
	}//end testSignReturnsNullForAPemThatIsNoCertificate()

	/**
	 * A key that cannot sign (X25519 is a key-agreement key) gives no signature.
	 *
	 * @return void
	 */
	public function testSignReturnsNullWhenTheKeyCannotSign(): void {
		if (defined('OPENSSL_KEYTYPE_X25519') === false) {
			$this->markTestSkipped('OPENSSL_KEYTYPE_X25519 needs PHP 8.4; the public-key case below covers the same path');
		}

		$x25519 = openssl_pkey_new(['private_key_type' => constant('OPENSSL_KEYTYPE_X25519')]);
		$this->assertInstanceOf(OpenSSLAsymmetricKey::class, $x25519);
		$signer = new RootRenewalSignature();

		$this->assertNull($signer->sign(newRootPem: self::certificatePem(), previousKey: $x25519));
		$this->assertIsString($signer->sign(newRootPem: self::certificatePem(), previousKey: self::ecKey()));
	}//end testSignReturnsNullWhenTheKeyCannotSign()

	/**
	 * A public key cannot sign: openssl_sign refuses it, so there is no
	 * signature, on every PHP version.
	 *
	 * @return void
	 */
	public function testSignReturnsNullForAPublicKey(): void {
		$details = openssl_pkey_get_details(self::ecKey());
		$this->assertIsArray($details);
		$public = openssl_pkey_get_public($details['key']);
		$this->assertInstanceOf(OpenSSLAsymmetricKey::class, $public);
		$signer = new RootRenewalSignature();

		// openssl_sign warns about the public key before it returns false; the false return is what is checked.
		set_error_handler(static fn (): bool => true, E_WARNING);
		try {
			$signature = $signer->sign(newRootPem: self::certificatePem(), previousKey: $public);
		} finally {
			restore_error_handler();
		}

		$this->assertNull($signature);
		$this->assertIsString($signer->sign(newRootPem: self::certificatePem(), previousKey: self::ecKey()));
	}//end testSignReturnsNullForAPublicKey()

	/**
	 * Without a suite service there is no certificate to offer.
	 *
	 * @return void
	 */
	public function testActiveCertificateIsNullWithoutASuiteService(): void {
		$provisioner = new ApplicationSuiteProvisioner(logger: $this->createMock(originalClassName: LoggerInterface::class));

		$this->assertNull($provisioner->activeCertificate(applicationId: 'app-1'));
	}//end testActiveCertificateIsNullWithoutASuiteService()

	/**
	 * An application without an active suite has no certificate.
	 *
	 * @return void
	 */
	public function testActiveCertificateIsNullWithoutAnActiveSuite(): void {
		$suites = $this->createMock(originalClassName: EncryptionSuiteService::class);
		$suites->expects($this->once())->method('getActiveSuite')->with('application', 'app-1')
			->willThrowException(new SuiteBlockedException('none'));
		$provisioner = new ApplicationSuiteProvisioner(logger: $this->createMock(originalClassName: LoggerInterface::class), suiteService: $suites);

		$this->assertNull($provisioner->activeCertificate(applicationId: 'app-1'));
	}//end testActiveCertificateIsNullWithoutAnActiveSuite()
}//end class
