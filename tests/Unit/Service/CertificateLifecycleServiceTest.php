<?php

/**
 * Unit tests for CertificateLifecycleService (certificate-lifecycle §6).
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

use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Db\CACertificateMapper;
use OCA\Keepiq\Db\CertificateMetadata;
use OCA\Keepiq\Db\CertificateMetadataMapper;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretType;
use OCA\Keepiq\Db\SecretTypeMapper;
use OCA\Keepiq\Service\CertificateIssuanceService;
use OCA\Keepiq\Service\CertificateLifecycleService;
use OCA\Keepiq\Service\CertificateMetadataService;
use OCA\Keepiq\Service\SecretService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Tests for CertificateLifecycleService.
 */
#[AllowMockObjectsWithoutExpectations]
class CertificateLifecycleServiceTest extends TestCase {

	/**
	 * A self-signed DSA-2048 certificate whose subject (and so issuer) is
	 * CN=dsa.keepiq with OU given twice (ops, sec). Made once with
	 * `openssl req -x509 -subj "/CN=dsa.keepiq/OU=ops/OU=sec"`: PHP's
	 * openssl_csr_new() cannot repeat a DN attribute on every build (some
	 * write the literal "Array"), so the fixture is fixed text.
	 *
	 * @var string
	 */
	private const DSA_MULTI_OU_PEM = <<<'PEM'
-----BEGIN CERTIFICATE-----
MIIEnzCCBE2gAwIBAgIUX54iGkytVDYlgI7RenusMhdhnCswCwYJYIZIAWUDBAMC
MDExEzARBgNVBAMMCmRzYS5rZWVwaXExDDAKBgNVBAsMA29wczEMMAoGA1UECwwD
c2VjMCAXDTI2MTIxMDE1MzAyOFoYDzIxMjYxMTE2MTUzMDI4WjAxMRMwEQYDVQQD
DApkc2Eua2VlcGlxMQwwCgYDVQQLDANvcHMxDDAKBgNVBAsMA3NlYzCCA0QwggI2
BgcqhkjOOAQBMIICKQKCAQEAn9FNfoxv4kviPXwaD0DtuNdqh+Ez19cKuFZ5Z5wb
t17k1E4N5nkl9pkJjnCHSYKzW/bd9teIiwzf6fGjP6Vw3vCbHDFQGLz/Ofcob0jJ
8A1Kni33LU+vDW84DMxLo8f4ob6vI+t58GcUuMrdy9KT/Ck1iTDOlPiTWlwGYUuE
C1DF1xxlyNtzlsAiSTixNdGlKmFD6F2Ac/n3XSYj75CnMxktL2UbEY6QIhE5r5c0
YLLecE2dnqdSG/03j8A0PqMz72H4EO4MtqHCbRscPdIaYy+suSlXJ/FhB5GxnK7i
3qB5oYgFjMfGjiVM7I6wmt16rUmADaXEpa9btqfLOKiruQIdAJTbVhFP6wVGzDJM
VxvYoDy4jATbiG6JtLKzkp0CggEBAIvFvqtKoOf82YV27au7S/9bYzG1FEJGMfUD
H9AI4tgv3wP6T5U/mM2yJAit72wCqThboKcPLSEUgG0rMYn1ICPGN0lGi3zunjMH
k/Vu/odOXtenQ5/ypP3d4c55O6jLVfzfJwD19FdOHeTmI3Pe8gGmcRAo04NHgEwy
wgCf2Exd+0T6owrxh1BZmUVxaRSCQtAtOZxcTkJMAJ6QVp0jJZBlzfCA3IEyvqqz
+LdaN3NB62bLF84gUh6v++ohcfcnoBiJDcB/sEPSKuRDtzHj1kT0Jy/22HNFWzxJ
3k7Uo2yhCqR1/DcV/e5i35GlDdOFS6Z7NfHBzM44Cxcpr0boSp8DggEGAAKCAQEA
ibZfWxgUEOAspIFvhAgH5CJbmgk6IGyifoW/Eq6qwlyq+fEzKVEKtZohDYWWWxP1
FIiVvyYaLmua/L4xyiqNbx81qVLOpjp9tTrB9a55KR9fJ3uVLWF3cF61wrGU/Rr0
y7rfjKInFNi3Mb9BzcPXqvXrkjXJp1ukMzVIP+yiuzSoi3bBk/k4C6R5D11abr6u
UyHwL2pIRLWnb63ieaTN/AF9FaW+D+pmPrrDJBlqlMbVJL6pJD/5nw5k1fLV+xYF
Y1+aMLP4y2HlLfamnutL7tNoSsQ+IAegPAVesuys6C+pe2+xjcXRjVLIhUSHckXK
/KBYDeNidlNiuiMviEozGKNTMFEwHQYDVR0OBBYEFDiRQtjttqtzWFJhUk1VBRnL
jNhhMB8GA1UdIwQYMBaAFDiRQtjttqtzWFJhUk1VBRnLjNhhMA8GA1UdEwEB/wQF
MAMBAf8wCwYJYIZIAWUDBAMCAz8AMDwCHC1QOZQsAzXmnzTM7jS/IH0TduiKvPXw
SdOAGAsCHCCwIbX2AL4n3AEAmQmJ4J7l6aRDkgJ+AP9+2lI=
-----END CERTIFICATE-----
PEM;

	private CertificateLifecycleService $service;

	private CertificateMetadataMapper&MockObject $metadataMapper;

	private SecretMapper&Stub $secretMapper;

	private SecretTypeMapper&Stub $typeMapper;

	private EncryptionSuiteMapper&Stub $suiteMapper;

	private SecretService&MockObject $secretService;

	private CertificateIssuanceService&MockObject $issuanceService;

	/**
	 * A self-signed PEM generated once per test run for server-parse
	 * assertions.
	 *
	 * @var string
	 */
	private string $pem = '';

	/**
	 * Build the service over mocked collaborators + a real PEM.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->metadataMapper = $this->createMock(CertificateMetadataMapper::class);
		$this->secretMapper = $this->createStub(SecretMapper::class);
		$this->typeMapper = $this->createStub(SecretTypeMapper::class);
		$this->suiteMapper = $this->createStub(EncryptionSuiteMapper::class);
		$this->secretService = $this->createMock(SecretService::class);
		$this->issuanceService = $this->createMock(CertificateIssuanceService::class);

		$this->service = new CertificateLifecycleService(
			metadataMapper: $this->metadataMapper,
			secretMapper: $this->secretMapper,
			suiteMapper: $this->suiteMapper,
			caMapper: $this->createStub(CACertificateMapper::class),
			metadataService: new CertificateMetadataService(
				metadataMapper: $this->metadataMapper,
				secretMapper: $this->secretMapper,
				typeMapper: $this->typeMapper,
				secretService: $this->secretService,
			),
			issuanceService: $this->issuanceService,
			eventDispatcher: null,
		);

		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$csr = openssl_csr_new(['commonName' => 'suite-test.keepiq'], $key, ['digest_alg' => 'sha256']);
		$x509 = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256']);
		openssl_x509_export(certificate: $x509, output: $pemOut);
		$this->pem = $pemOut;
	}//end setUp()

	/**
	 * Register the 'certificate' system type with the mock.
	 *
	 * @return void
	 */
	private function seedCertType(): void {
		$type = new SecretType();
		$type->setId('type-cert');
		$this->typeMapper->method('findByName')->willReturnMap([['certificate', $type]]);
	}//end seedCertType()

	/**
	 * A certificate-type secret owned by alice.
	 *
	 * @return Secret
	 */
	private function makeSecret(): Secret {
		$secret = new Secret();
		$secret->setId('secret-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');
		$secret->setTypeId('type-cert');
		$secret->setName('prod TLS cert');

		return $secret;
	}//end makeSecret()

	/**
	 * Inventory rows are provenance-tagged and expose no PEM,
	 * ciphertext, or key material (§6.1).
	 *
	 * @return void
	 */
	public function testInventoryTagsSourcesAndLeaksNothing(): void {
		$this->seedCertType();
		$metadata = new CertificateMetadata();
		$metadata->setId('meta-1');
		$metadata->setSecretId('secret-1');
		$metadata->setSubject('CN=stored.example');
		$this->metadataMapper->method('findByOwner')->willReturn(['secret-1' => $metadata]);
		$this->secretMapper->method('findByOwner')->willReturn([$this->makeSecret()]);

		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$suite->setCertificate($this->pem);
		$this->suiteMapper->method('findActiveByOwner')->willReturn($suite);

		$inventory = $this->service->inventory(userId: 'alice', isAdmin: false);

		$this->assertSame('client_parsed', $inventory['stored'][0]['metadataSource']);
		$this->assertSame('CN=stored.example', $inventory['stored'][0]['metadata']['subject']);
		$this->assertSame('server_parsed', $inventory['suites'][0]['metadataSource']);
		$this->assertStringContainsString('CN=suite-test.keepiq', $inventory['suites'][0]['metadata']['subject']);
		$this->assertSame([], $inventory['ca'], 'non-admins see no CA rows');

		$json = (string)json_encode($inventory);
		$this->assertStringNotContainsString('BEGIN CERTIFICATE', $json);
		$this->assertStringNotContainsString('PRIVATE KEY', $json);
	}//end testInventoryTagsSourcesAndLeaksNothing()

	/**
	 * Server-side parse extracts subject/issuer/notAfter and rejects
	 * garbage (§6.1).
	 *
	 * @return void
	 */
	public function testParseCaCertificate(): void {
		$parsed = $this->service->parseCaCertificate(pem: $this->pem);
		$this->assertNotNull($parsed);
		$this->assertStringContainsString('CN=suite-test.keepiq', $parsed['subject']);
		$this->assertNotNull($parsed['notAfter']);
		$this->assertStringStartsWith('sha256:', $parsed['fingerprintSha256']);

		$this->assertNull($this->service->parseCaCertificate(pem: 'not a pem'));
	}//end testParseCaCertificate()

	/**
	 * The parsed metadata carries the key type, key size and signature
	 * algorithm read from a 4096-bit RSA certificate (crypto-vault-encryption-details
	 * task 1.2), and nothing private.
	 *
	 * @return void
	 */
	public function testParseCaCertificateReadsKeyAndSignatureAlgorithm(): void {
		$key = openssl_pkey_new(['private_key_bits' => 4096, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$csr = openssl_csr_new(['commonName' => 'vault-4096.keepiq'], $key, ['digest_alg' => 'sha256']);
		$x509 = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256']);
		openssl_x509_export(certificate: $x509, output: $pem);

		$parsed = $this->service->parseCaCertificate(pem: $pem);

		$this->assertNotNull(actual: $parsed);
		$this->assertSame(expected: 'RSA', actual: $parsed['keyType']);
		$this->assertSame(expected: 4096, actual: $parsed['keyBits']);
		$this->assertSame(expected: 'sha256WithRSAEncryption', actual: $parsed['signatureAlgorithm']);
		$this->assertStringNotContainsString(needle: 'PRIVATE KEY', haystack: (string)json_encode($parsed));
	}//end testParseCaCertificateReadsKeyAndSignatureAlgorithm()

	/**
	 * A 2048-bit certificate signed with SHA-384 reports its own size and
	 * algorithm, not fixed values.
	 *
	 * @return void
	 */
	public function testParseCaCertificateReportsTheCertificatesOwnKey(): void {
		$parsed = $this->service->parseCaCertificate(pem: $this->pem);
		$this->assertSame(expected: 'RSA', actual: $parsed['keyType']);
		$this->assertSame(expected: 2048, actual: $parsed['keyBits']);

		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		$csr = openssl_csr_new(['commonName' => 'ec.keepiq'], $key, ['digest_alg' => 'sha384']);
		$x509 = openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha384']);
		openssl_x509_export(certificate: $x509, output: $ecPem);

		$ec = $this->service->parseCaCertificate(pem: $ecPem);
		$this->assertSame(expected: 'EC', actual: $ec['keyType']);
		$this->assertSame(expected: 256, actual: $ec['keyBits']);
		$this->assertSame(expected: 'ecdsa-with-SHA384', actual: $ec['signatureAlgorithm']);
	}//end testParseCaCertificateReportsTheCertificatesOwnKey()

	/**
	 * The suite row in the inventory carries the new fields.
	 *
	 * @return void
	 */
	public function testInventorySuiteRowCarriesKeyFacts(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$suite->setStatus('active');
		$suite->setCertificate($this->pem);
		$this->suiteMapper->method('findActiveByOwner')->willReturn($suite);

		$inventory = $this->service->inventory(userId: 'alice', isAdmin: false);

		$metadata = $inventory['suites'][0]['metadata'];
		$this->assertSame(expected: 'RSA', actual: $metadata['keyType']);
		$this->assertSame(expected: 2048, actual: $metadata['keyBits']);
		$this->assertSame(expected: 'sha256WithRSAEncryption', actual: $metadata['signatureAlgorithm']);
	}//end testInventorySuiteRowCarriesKeyFacts()

	/**
	 * Cross-owner metadata submission is rejected before any write
	 * (§6.1).
	 *
	 * @return void
	 */
	public function testSubmitMetadataRejectsCrossOwner(): void {
		$this->seedCertType();
		$this->secretMapper->method('findById')->willReturn($this->makeSecret());
		$this->metadataMapper->expects($this->never())->method('insert');
		$this->secretService->expects($this->never())->method('setExpiry');

		$this->expectException(InvalidArgumentException::class);
		$this->service->submitMetadata(secretId: 'secret-1', userId: 'mallory', fields: ['notAfter' => '2030-01-01T00:00:00Z']);
	}//end testSubmitMetadataRejectsCrossOwner()

	/**
	 * Submission on a non-certificate secret is rejected (§6.1).
	 *
	 * @return void
	 */
	public function testSubmitMetadataRejectsWrongType(): void {
		$this->seedCertType();
		$secret = $this->makeSecret();
		$secret->setTypeId('type-login');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->expectException(InvalidArgumentException::class);
		$this->service->submitMetadata(secretId: 'secret-1', userId: 'alice', fields: []);
	}//end testSubmitMetadataRejectsWrongType()

	/**
	 * A valid submission upserts the metadata row and mirrors notAfter
	 * into the rotation-expiry per-secret path — the seam that leaves
	 * ciphertext and key_updated_at untouched (§6.2).
	 *
	 * @return void
	 */
	public function testSubmitMetadataSetsExpiryViaExpiryPath(): void {
		$this->seedCertType();
		$this->secretMapper->method('findById')->willReturn($this->makeSecret());
		$this->metadataMapper->method('findBySecretId')
			->willThrowException(new DoesNotExistException('none'));
		$this->metadataMapper->expects($this->once())->method('insert')->willReturnArgument(0);
		$this->secretService->expects($this->once())->method('setExpiry')
			->with(
				$this->equalTo('secret-1'),
				$this->callback(static fn (DateTime $dt): bool => $dt->format('Y') === '2030'),
				$this->equalTo('alice')
			);

		$row = $this->service->submitMetadata(
			secretId: 'secret-1',
			userId: 'alice',
			fields: [
				'subject' => 'CN=stored.example',
				'notAfter' => '2030-01-01T00:00:00Z',
			],
		);

		$this->assertSame('CN=stored.example', $row->getSubject());
		$this->assertSame('alice', $row->getOwnerId());
	}//end testSubmitMetadataSetsExpiryViaExpiryPath()

	/**
	 * Unparseable client dates are rejected (§6.1 / D5 floor).
	 *
	 * @return void
	 */
	public function testSubmitMetadataRejectsGarbageDate(): void {
		$this->seedCertType();
		$this->secretMapper->method('findById')->willReturn($this->makeSecret());

		$this->expectException(InvalidArgumentException::class);
		$this->service->submitMetadata(secretId: 'secret-1', userId: 'alice', fields: ['notAfter' => 'not-a-date']);
	}//end testSubmitMetadataRejectsGarbageDate()

	/**
	 * Re-issue is owner/admin-scoped (§6.2).
	 *
	 * @return void
	 */
	public function testReissueSuiteRejectsNonOwner(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$this->suiteMapper->method('findById')->willReturn($suite);
		$this->issuanceService->expects($this->never())->method('reissueSuiteCertificate');

		$this->expectException(InvalidArgumentException::class);
		$this->service->reissueSuite(suiteId: 'suite-1', userId: 'mallory', isAdmin: false);
	}//end testReissueSuiteRejectsNonOwner()

	/**
	 * A re-sign that cannot preserve the original public key is
	 * surfaced as a conflict, never silently swallowed (§6.2 / D3).
	 *
	 * @return void
	 */
	public function testReissueSuiteRejectsKeyChangingResult(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$this->suiteMapper->method('findById')->willReturn($suite);
		$this->issuanceService->method('reissueSuiteCertificate')->willReturn(false);

		$this->expectException(\RuntimeException::class);
		$this->service->reissueSuite(suiteId: 'suite-1', userId: 'alice', isAdmin: false);
	}//end testReissueSuiteRejectsKeyChangingResult()

	/**
	 * A successful owner re-issue returns the refreshed server-parsed
	 * row (§6.2).
	 *
	 * @return void
	 */
	public function testReissueSuiteSucceedsForOwner(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$suite->setCertificate($this->pem);
		$this->suiteMapper->method('findById')->willReturn($suite);
		$this->issuanceService->expects($this->once())->method('reissueSuiteCertificate')->willReturn(true);

		$row = $this->service->reissueSuite(suiteId: 'suite-1', userId: 'alice', isAdmin: false);

		$this->assertSame('suite', $row['kind']);
		$this->assertSame('server_parsed', $row['metadataSource']);
	}//end testReissueSuiteSucceedsForOwner()

	/**
	 * The renewal checklist is honest: never renewable via the private
	 * CA, always the externally-issued guidance (§6.1 / D4).
	 *
	 * @return void
	 */
	public function testRenewalChecklistIsHonest(): void {
		$this->seedCertType();
		$this->secretMapper->method('findById')->willReturn($this->makeSecret());

		$checklist = $this->service->renewalChecklist(secretId: 'secret-1', userId: 'alice');

		$this->assertFalse($checklist['renewable']);
		$this->assertSame('externally_issued', $checklist['reason']);
		$this->assertNotEmpty($checklist['steps']);
		$this->assertCount(expectedCount: 5, haystack: $checklist['steps']);
		$this->assertStringContainsString(needle: 'issuing CA', haystack: $checklist['steps'][0]);
		$this->assertStringContainsString(needle: 'Re-parse', haystack: $checklist['steps'][4]);
	}//end testRenewalChecklistIsHonest()
	/**
	 * A DSA certificate reports DSA, and a DN attribute that occurs twice is
	 * joined with a plus instead of dropped.
	 *
	 * @return void
	 */
	public function testParseCaCertificateReadsADsaKeyAndAMultiValuedDn(): void {
		$dsaPem = self::DSA_MULTI_OU_PEM;

		$parsed = $this->service->parseCaCertificate(pem: $dsaPem);

		$this->assertNotNull(actual: $parsed);
		$this->assertSame(expected: 'DSA', actual: $parsed['keyType']);
		$this->assertSame(expected: 2048, actual: $parsed['keyBits']);
		$this->assertStringContainsString(needle: 'OU=ops+sec', haystack: $parsed['subject']);
		$this->assertStringContainsString(needle: 'OU=ops+sec', haystack: $parsed['issuer']);
	}//end testParseCaCertificateReadsADsaKeyAndAMultiValuedDn()

	/**
	 * A parsed certificate without a signature type, long or short, reports
	 * no signature algorithm rather than an empty string.
	 *
	 * @return void
	 */
	public function testSignatureAlgorithmIsNullWithoutASignatureType(): void {
		$read = new \ReflectionMethod(CertificateLifecycleService::class, 'signatureAlgorithm');

		$this->assertNull($read->invoke($this->service, ['signatureTypeLN' => '', 'signatureTypeSN' => 42]));
		$this->assertSame('RSA-SHA256', $read->invoke($this->service, ['signatureTypeLN' => '', 'signatureTypeSN' => 'RSA-SHA256']));
	}//end testSignatureAlgorithmIsNullWithoutASignatureType()
}//end class
