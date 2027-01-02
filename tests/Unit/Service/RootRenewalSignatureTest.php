<?php

/**
 * Tests for RootRenewalSignature.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\CertificatePem;
use OCA\Keepiq\Service\RootRenewalSignature;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A new root is signed with the previous root's key, and only that root's certificate verifies the signature.
 */
#[CoversClass(RootRenewalSignature::class)]
#[UsesClass(CertificatePem::class)]
final class RootRenewalSignatureTest extends TestCase {

	/**
	 * A self-signed root certificate and its private key.
	 *
	 * @param string $name The certificate's common name.
	 *
	 * @return array{0: string, 1: OpenSSLAsymmetricKey} The PEM and the key.
	 */
	private function root(string $name): array {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$csr = openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']);
		openssl_x509_export(openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256']), $pem);

		return [$pem, $key];
	}//end root()

	/**
	 * A signature made with the previous key verifies against the previous root's certificate.
	 *
	 * @return void
	 */
	public function testASignatureByThePreviousKeyVerifiesAgainstThePreviousRoot(): void {
		[$previousPem, $previousKey] = $this->root(name: 'previous');
		[$newPem] = $this->root(name: 'new');
		$signature = (new RootRenewalSignature())->sign(newRootPem: $newPem, previousKey: $previousKey);

		self::assertIsString($signature);
		self::assertTrue((new RootRenewalSignature())->verifies(
			newRoot: new CertificatePem(pem: $newPem),
			previousRoot: new CertificatePem(pem: $previousPem),
			signature: $signature
		));
	}//end testASignatureByThePreviousKeyVerifiesAgainstThePreviousRoot()

	/**
	 * The signature does not verify for another new root, nor against another previous root.
	 *
	 * @return void
	 */
	public function testTheSignatureDoesNotVerifyForAnotherRootOrAnotherSigner(): void {
		[$previousPem, $previousKey] = $this->root(name: 'previous');
		[$newPem] = $this->root(name: 'new');
		[$otherPem] = $this->root(name: 'other');
		$signature = (new RootRenewalSignature())->sign(newRootPem: $newPem, previousKey: $previousKey);
		self::assertIsString($signature);

		self::assertFalse((new RootRenewalSignature())->verifies(
			newRoot: new CertificatePem(pem: $otherPem),
			previousRoot: new CertificatePem(pem: $previousPem),
			signature: $signature
		));
		self::assertFalse((new RootRenewalSignature())->verifies(
			newRoot: new CertificatePem(pem: $newPem),
			previousRoot: new CertificatePem(pem: $otherPem),
			signature: $signature
		));
	}//end testTheSignatureDoesNotVerifyForAnotherRootOrAnotherSigner()

	/**
	 * A new root that is not one certificate is not signed.
	 *
	 * @return void
	 */
	public function testAnInvalidNewRootIsNotSigned(): void {
		[, $previousKey] = $this->root(name: 'previous');

		self::assertNull((new RootRenewalSignature())->sign(newRootPem: 'not a certificate', previousKey: $previousKey));
	}//end testAnInvalidNewRootIsNotSigned()

	/**
	 * A signature that is not base64, or is empty, never verifies.
	 *
	 * @return void
	 */
	public function testAMalformedSignatureNeverVerifies(): void {
		[$previousPem] = $this->root(name: 'previous');
		[$newPem] = $this->root(name: 'new');
		$verifier = new RootRenewalSignature();
		$new = new CertificatePem(pem: $newPem);
		$previous = new CertificatePem(pem: $previousPem);

		self::assertFalse($verifier->verifies(newRoot: $new, previousRoot: $previous, signature: '%%%not base64%%%'));
		self::assertFalse($verifier->verifies(newRoot: $new, previousRoot: $previous, signature: ''));
	}//end testAMalformedSignatureNeverVerifies()
}//end class
