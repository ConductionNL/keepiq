<?php

/**
 * Unit tests for X509CertificateAssembler (certificate-lifecycle).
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

use OCA\Keepiq\Service\CertificateIssuanceService;
use OCA\Keepiq\Service\X509CertificateAssembler;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for the phpseclib certificate assembler.
 *
 * WHY THIS CLASS EXISTS — TWO REASONS, BOTH MEASURED.
 *
 * 1. CORRECTNESS. This assembler is the fallback that prevents the silent
 *    vault-data-loss defect: ext-openssl's CSR path cannot bind a public-only
 *    key and on some builds silently substitutes a throwaway keypair, so
 *    CertificateIssuanceService::signPublicKey reroutes here. The assembler
 *    had no test class at all, meaning the guard that catches the worst
 *    failure mode in the app was itself unverified.
 *
 * 2. DETERMINISM. Before this file, every line in the assembler was covered
 *    only INCIDENTALLY — via whichever branch signPublicKey happened to take,
 *    which depends on how the local OpenSSL build handles a public-only key.
 *    The class docblock says so outright: "on some OpenSSL builds a public-only
 *    key works here; on others openssl_csr_new() SILENTLY generates a throwaway
 *    keypair." That makes the assembler's coverage a property of the runtime
 *    rather than of the test suite.
 *
 *    Measured consequence: PR #207 changed no PHP whatsoever, yet the coverage
 *    ratchet failed with an identical denominator and six fewer covered
 *    statements than its merge base (7758/12838 -> 7752/12838) on PHP 8.3
 *    while PHP 8.4 passed. A ratchet that can fail on a diff containing no PHP
 *    is not measuring the diff.
 *
 *    Exercising the assembler DIRECTLY pins those lines on every run, on every
 *    build, whichever branch signPublicKey takes. This is added coverage, not
 *    a relaxed threshold.
 */
class X509CertificateAssemblerTest extends TestCase {
	/**
	 * The assembler under test.
	 *
	 * @var X509CertificateAssembler
	 */
	private X509CertificateAssembler $assembler;

	/**
	 * The signing intermediate certificate PEM.
	 *
	 * @var string
	 */
	private string $intermediateCertPem = '';

	/**
	 * The intermediate private key PEM.
	 *
	 * @var string
	 */
	private string $intermediatePrivPem = '';

	/**
	 * Build a real intermediate CA and the assembler.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		if (function_exists('openssl_pkey_new') === false) {
			$this->markTestSkipped('ext-openssl is required to build the test CA');
		}

		$key = openssl_pkey_new(
			[
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			]
		);

		$dn = array_merge(
			CertificateIssuanceService::DEFAULT_DN,
			['commonName' => 'Keepiq Test Intermediate']
		);

		$csr = openssl_csr_new($dn, $key, ['digest_alg' => 'sha256']);
		$cert = openssl_csr_sign($csr, null, $key, 3650, ['digest_alg' => 'sha256'], 1);

		openssl_x509_export($cert, $this->intermediateCertPem);
		openssl_pkey_export($key, $this->intermediatePrivPem);

		$this->assembler = new X509CertificateAssembler($this->createMock(LoggerInterface::class));

	}//end setUp()

	/**
	 * Generate an RSA public key PEM of the given size.
	 *
	 * @param int $bits The modulus size in bits
	 *
	 * @return string
	 */
	private function publicKeyPem(int $bits = 4096): string {
		$key = openssl_pkey_new(
			[
				'private_key_bits' => $bits,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			]
		);

		return openssl_pkey_get_details($key)['key'];
	}//end publicKeyPem()

	/**
	 * The whole point of the assembler: bind the SUBMITTED public key
	 * deterministically, which is what ext-openssl's CSR path cannot do.
	 *
	 * @return void
	 */
	public function testIssuedCertificateCarriesTheSubmittedPublicKey(): void {
		$pub = $this->publicKeyPem(4096);

		$certPem = $this->assembler->issueForPublicKey(
			$pub,
			[
				'id-at-countryName' => 'NL',
				'id-at-organizationName' => 'Conduction',
				'id-at-commonName' => 'assembler@example.com',
			],
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);

		$expected = openssl_pkey_get_details(openssl_pkey_get_public($pub))['rsa']['n'];
		$actual = openssl_pkey_get_details(openssl_pkey_get_public($certPem))['rsa']['n'];

		$this->assertSame(
			bin2hex($expected),
			bin2hex($actual),
			'the assembler did not bind the submitted public key — this is the fallback that '
			. 'exists precisely to stop that happening'
		);

		$this->assertSame(4096, openssl_pkey_get_details(openssl_pkey_get_public($certPem))['bits']);

	}//end testIssuedCertificateCarriesTheSubmittedPublicKey()

	/**
	 * The SPKI must carry the plain rsaEncryption OID. phpseclib's PSS default
	 * would emit an id-RSASSA-PSS SPKI that WebCrypto and openssl consumers
	 * reject — a certificate that parses here but is unusable in the browser.
	 *
	 * openssl_pkey_get_public() succeeding above already proves openssl accepts
	 * it; this asserts the OID directly so a padding regression names itself.
	 *
	 * @return void
	 */
	public function testIssuedCertificateUsesThePlainRsaEncryptionOid(): void {
		$certPem = $this->assembler->issueForPublicKey(
			$this->publicKeyPem(2048),
			['id-at-commonName' => 'oid@example.com'],
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);

		$der = base64_decode(
			preg_replace('/-----(BEGIN|END) CERTIFICATE-----|\s+/', '', $certPem)
		);

		// OID 1.2.840.113549.1.1.1 (rsaEncryption) DER-encoded.
		$rsaEncryption = hex2bin('2a864886f70d010101');
		// OID 1.2.840.113549.1.1.10 (id-RSASSA-PSS) DER-encoded.
		$rsassaPss = hex2bin('2a864886f70d01010a');

		$this->assertStringContainsString($rsaEncryption, $der, 'SPKI is not rsaEncryption');
		$this->assertStringNotContainsString(
			$rsassaPss,
			$der,
			'SPKI carries id-RSASSA-PSS — WebCrypto and openssl consumers reject this'
		);

	}//end testIssuedCertificateUsesThePlainRsaEncryptionOid()

	/**
	 * The subject DN must be built from the supplied ordered map, and the
	 * certificate chained to the intermediate.
	 *
	 * @return void
	 */
	public function testIssuedCertificateCarriesTheSubjectDnAndIssuerChain(): void {
		$certPem = $this->assembler->issueForPublicKey(
			$this->publicKeyPem(2048),
			[
				'id-at-countryName' => 'NL',
				'id-at-organizationName' => 'Conduction',
				'id-at-commonName' => 'dn@example.com',
			],
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);

		$parsed = openssl_x509_parse($certPem);

		$this->assertSame('dn@example.com', $parsed['subject']['CN']);
		$this->assertSame('NL', $parsed['subject']['C']);
		$this->assertSame('Conduction', $parsed['subject']['O']);
		$this->assertSame(
			openssl_x509_parse($this->intermediateCertPem)['subject'],
			$parsed['issuer'],
			'the issued certificate is not chained to the intermediate'
		);

	}//end testIssuedCertificateCarriesTheSubjectDnAndIssuerChain()

	/**
	 * A private key handed in where a public key belongs must be refused
	 * rather than issued against — the guard distinguishes the two key shapes.
	 *
	 * @return void
	 */
	public function testNonPublicSubjectKeyIsRejected(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Submitted public key is not an RSA public key');

		$this->assembler->issueForPublicKey(
			$this->intermediatePrivPem,
			['id-at-commonName' => 'wrong@example.com'],
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);

	}//end testNonPublicSubjectKeyIsRejected()

	/**
	 * An unusable intermediate private key must fail loudly. Issuing with a
	 * key that is not the CA's would produce a certificate that no client can
	 * chain — a failure best surfaced at issuance.
	 *
	 * @return void
	 */
	public function testUnloadableIntermediateKeyIsRejected(): void {
		$this->expectException(RuntimeException::class);

		$this->assembler->issueForPublicKey(
			$this->publicKeyPem(2048),
			['id-at-commonName' => 'badca@example.com'],
			$this->intermediateCertPem,
			'not-a-key',
		);

	}//end testUnloadableIntermediateKeyIsRejected()

	/**
	 * Re-signing must preserve the old certificate's public key and subject
	 * verbatim: a renewal that changed either would strand every value already
	 * encrypted under the original key.
	 *
	 * @return void
	 */
	public function testResignPreservesTheSubjectPublicKeyAndDn(): void {
		$pub = $this->publicKeyPem(2048);

		$original = $this->assembler->issueForPublicKey(
			$pub,
			[
				'id-at-countryName' => 'NL',
				'id-at-commonName' => 'renew@example.com',
			],
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);

		$renewed = $this->assembler->resignPreservingSubject(
			$original,
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);

		$this->assertNotNull($renewed, 're-signing returned null');

		$this->assertSame(
			bin2hex(openssl_pkey_get_details(openssl_pkey_get_public($original))['rsa']['n']),
			bin2hex(openssl_pkey_get_details(openssl_pkey_get_public($renewed))['rsa']['n']),
			're-signing changed the public key — every secret encrypted under the original '
			. 'would become undecryptable'
		);

		$this->assertSame(
			openssl_x509_parse($original)['subject'],
			openssl_x509_parse($renewed)['subject'],
			're-signing changed the subject DN'
		);

	}//end testResignPreservesTheSubjectPublicKeyAndDn()

	/**
	 * Full certificate round trip, checked by ext-openssl rather than by the
	 * library that produced it: issue, verify against the intermediate, re-sign,
	 * verify again, and re-sign the renewal once more. Every certificate in the
	 * chain must carry the plain rsaEncryption SPKI, a PKCS#1 v1.5 SHA-256
	 * signature, the issuer DN of the intermediate and the original modulus.
	 *
	 * This is the evidence for the phpseclib 3 to 4 migration (keepiq#444):
	 * 4.0 replaced the X509 signing API, and its RSA keys default to PSS, which
	 * would turn the SPKI into id-RSASSA-PSS unless both paths pin PKCS#1.
	 *
	 * @return void
	 */
	public function testCertificateRoundTripIssueVerifyResignVerify(): void {
		$pub = $this->publicKeyPem(2048);
		$intermediatePublic = openssl_pkey_get_public($this->intermediateCertPem);
		$intermediateSubject = openssl_x509_parse($this->intermediateCertPem)['subject'];
		$modulus = bin2hex(openssl_pkey_get_details(openssl_pkey_get_public($pub))['rsa']['n']);

		$issued = $this->assembler->issueForPublicKey(
			$pub,
			[
				'id-at-countryName' => 'NL',
				'id-at-organizationName' => 'Conduction',
				'id-at-commonName' => 'roundtrip@example.com',
			],
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);
		$renewed = $this->assembler->resignPreservingSubject(
			$issued,
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);
		$this->assertNotNull($renewed, 'first re-sign returned null');
		$renewedAgain = $this->assembler->resignPreservingSubject(
			$renewed,
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);
		$this->assertNotNull($renewedAgain, 'second re-sign returned null');

		foreach (['issued' => $issued, 'renewed' => $renewed, 'renewed again' => $renewedAgain] as $label => $pem) {
			$this->assertSame(
				1,
				openssl_x509_verify($pem, $intermediatePublic),
				"the $label certificate does not verify against the intermediate's key"
			);

			$parsed = openssl_x509_parse($pem);
			$this->assertSame('sha256WithRSAEncryption', $parsed['signatureTypeLN'], "$label signature algorithm");
			$this->assertSame($intermediateSubject, $parsed['issuer'], "$label issuer DN");
			$this->assertSame('roundtrip@example.com', $parsed['subject']['CN'], "$label subject CN");
			$this->assertSame('Conduction', $parsed['subject']['O'], "$label subject O");
			$this->assertGreaterThan(time() + (360 * 86400), $parsed['validTo_time_t'], "$label validity end");
			$this->assertLessThanOrEqual(time() + 60, $parsed['validFrom_time_t'], "$label validity start");

			$this->assertSame(
				$modulus,
				bin2hex(openssl_pkey_get_details(openssl_pkey_get_public($pem))['rsa']['n']),
				"the $label certificate carries another public key"
			);

			$der = base64_decode(preg_replace('/-----(BEGIN|END) CERTIFICATE-----|\s+/', '', $pem));
			$this->assertStringNotContainsString(
				hex2bin('2a864886f70d01010a'),
				$der,
				"the $label certificate carries id-RSASSA-PSS; WebCrypto and openssl consumers reject it"
			);
		}//end foreach

	}//end testCertificateRoundTripIssueVerifyResignVerify()

	/**
	 * A renewal adds the fallback commonName only when the old subject has
	 * none, and keeps an existing commonName untouched.
	 *
	 * @return void
	 */
	public function testResignAddsTheFallbackCommonNameOnlyWhenMissing(): void {
		$withoutCn = $this->assembler->issueForPublicKey(
			$this->publicKeyPem(2048),
			['id-at-countryName' => 'NL', 'id-at-organizationName' => 'Conduction'],
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);
		$withCn = $this->assembler->issueForPublicKey(
			$this->publicKeyPem(2048),
			['id-at-countryName' => 'NL', 'id-at-commonName' => 'kept@example.com'],
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);

		$filled = $this->assembler->resignPreservingSubject(
			$withoutCn,
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
			'fallback@example.com',
		);
		$kept = $this->assembler->resignPreservingSubject(
			$withCn,
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
			'fallback@example.com',
		);

		$this->assertNotNull($filled);
		$this->assertNotNull($kept);
		$this->assertSame('fallback@example.com', openssl_x509_parse($filled)['subject']['CN']);
		$this->assertSame('Conduction', openssl_x509_parse($filled)['subject']['O']);
		$this->assertSame('kept@example.com', openssl_x509_parse($kept)['subject']['CN']);

	}//end testResignAddsTheFallbackCommonNameOnlyWhenMissing()

	/**
	 * Re-signing garbage must degrade to null rather than throw, since the
	 * caller treats null as "this certificate could not be renewed".
	 *
	 * @return void
	 */
	public function testResignReturnsNullForAnUnparseableCertificate(): void {
		$this->assertNull(
			$this->assembler->resignPreservingSubject(
				'-----BEGIN CERTIFICATE-----\nnope\n-----END CERTIFICATE-----',
				$this->intermediateCertPem,
				$this->intermediatePrivPem,
			)
		);

	}//end testResignReturnsNullForAnUnparseableCertificate()

	/**
	 * A renewal starts a day back, runs a year and gets a new serial.
	 *
	 * @return void
	 */
	public function testResignSetsTheValidityWindowAndANewSerial(): void {
		$original = $this->assembler->issueForPublicKey(
			$this->publicKeyPem(2048),
			['id-at-commonName' => 'window@example.com'],
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);
		$before = time();
		$renewed = $this->assembler->resignPreservingSubject(
			$original,
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);
		$after = time();

		$this->assertNotNull($renewed);
		$parsed = openssl_x509_parse($renewed);
		$this->assertGreaterThanOrEqual($before - 86400 - 1, $parsed['validFrom_time_t']);
		$this->assertLessThanOrEqual($after - 86400 + 1, $parsed['validFrom_time_t']);
		$this->assertGreaterThanOrEqual($before + (365 * 86400) - 1, $parsed['validTo_time_t']);
		$this->assertLessThanOrEqual($after + (365 * 86400) + 1, $parsed['validTo_time_t']);
		$this->assertNotSame(openssl_x509_parse($original)['serialNumber'], $parsed['serialNumber']);
	}//end testResignSetsTheValidityWindowAndANewSerial()

	/**
	 * A re-sign that fails logs the reason under the app and returns null.
	 *
	 * @return void
	 */
	public function testAFailedResignLogsTheReasonUnderTheApp(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringStartsWith('Keepiq: phpseclib re-sign failed: '),
			['app' => 'keepiq']
		);
		$assembler = new X509CertificateAssembler($logger);

		$this->assertNull(
			$assembler->resignPreservingSubject(
				'-----BEGIN CERTIFICATE-----\nnope\n-----END CERTIFICATE-----',
				$this->intermediateCertPem,
				$this->intermediatePrivPem,
			)
		);
	}//end testAFailedResignLogsTheReasonUnderTheApp()

	/**
	 * A signing key that is not a private key gives null, and the old certificate is not re-signed.
	 *
	 * @return void
	 */
	public function testResignWithAPublicKeyAsTheSigningKeyIsNull(): void {
		$original = $this->assembler->issueForPublicKey(
			$this->publicKeyPem(2048),
			['id-at-commonName' => 'nokey@example.com'],
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);

		$this->assertNull(
			$this->assembler->resignPreservingSubject(
				$original,
				$this->intermediateCertPem,
				$this->publicKeyPem(2048),
			)
		);
	}//end testResignWithAPublicKeyAsTheSigningKeyIsNull()

	/**
	 * An EC key pair in PEM: the private key and a self-signed certificate over it.
	 *
	 * @return array{0:string,1:string}
	 */
	private function ecKeyAndCertificate(): array {
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		$csr = openssl_csr_new(['commonName' => 'ec@example.com'], $key, ['digest_alg' => 'sha256']);
		$cert = openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256'], 2);
		openssl_pkey_export($key, $keyPem);
		openssl_x509_export($cert, $certPem);

		return [$keyPem, $certPem];
	}//end ecKeyAndCertificate()

	/**
	 * An intermediate "private key" that loads as a public key refuses issuance.
	 *
	 * @return void
	 */
	public function testAPublicKeyAsTheIntermediateKeyRefusesIssuance(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Intermediate private key could not be loaded for issuance');

		$this->assembler->issueForPublicKey(
			$this->publicKeyPem(2048),
			['id-at-commonName' => 'pubca@example.com'],
			$this->intermediateCertPem,
			$this->publicKeyPem(2048),
		);
	}//end testAPublicKeyAsTheIntermediateKeyRefusesIssuance()

	/**
	 * A certificate over a non-RSA key is not renewed.
	 *
	 * @return void
	 */
	public function testResignOfANonRsaCertificateIsNull(): void {
		[, $ecCert] = $this->ecKeyAndCertificate();
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');
		$assembler = new X509CertificateAssembler($logger);

		$this->assertNull($assembler->resignPreservingSubject($ecCert, $this->intermediateCertPem, $this->intermediatePrivPem));
	}//end testResignOfANonRsaCertificateIsNull()

	/**
	 * A non-RSA intermediate private key renews nothing.
	 *
	 * @return void
	 */
	public function testResignWithANonRsaSigningKeyIsNull(): void {
		$original = $this->assembler->issueForPublicKey(
			$this->publicKeyPem(2048),
			['id-at-commonName' => 'eckey@example.com'],
			$this->intermediateCertPem,
			$this->intermediatePrivPem,
		);
		[$ecKey] = $this->ecKeyAndCertificate();
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');
		$assembler = new X509CertificateAssembler($logger);

		$this->assertNull($assembler->resignPreservingSubject($original, $this->intermediateCertPem, $ecKey));
	}//end testResignWithANonRsaSigningKeyIsNull()
}//end class
