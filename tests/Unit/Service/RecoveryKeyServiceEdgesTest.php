<?php

/**
 * RecoveryKeyService: the paths without a key, a CA chain, a copy or a suite,
 * and the fingerprint of a certificate that is not base64.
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

use InvalidArgumentException;
use OCA\Keepiq\Db\CACertificateMapper;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\RecoveryKey;
use OCA\Keepiq\Db\RecoveryKeyMapper;
use OCA\Keepiq\Db\RecoveryOfficer;
use OCA\Keepiq\Db\RecoveryOfficerMapper;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\CertificateIssuanceService;
use OCA\Keepiq\Service\RecoveryAudit;
use OCA\Keepiq\Service\RecoveryKeyService;
use OCA\Keepiq\Service\RecoveryPolicyService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * The refusals and fallbacks of RecoveryKeyService.
 *
 * @spec openspec/specs/organisation-account-recovery/spec.md
 */
#[CoversClass(RecoveryKeyService::class)]
#[UsesClass(RecoveryKey::class)]
#[UsesClass(RecoveryOfficer::class)]
#[UsesClass(EncryptionSuite::class)]
#[AllowMockObjectsWithoutExpectations]
class RecoveryKeyServiceEdgesTest extends TestCase {

	/**
	 * The key mapper double.
	 *
	 * @var RecoveryKeyMapper&Stub
	 */
	private RecoveryKeyMapper&MockObject $keys;

	/**
	 * The officer-copy mapper double.
	 *
	 * @var RecoveryOfficerMapper&Stub
	 */
	private RecoveryOfficerMapper&MockObject $copies;

	/**
	 * The policy double.
	 *
	 * @var RecoveryPolicyService&MockObject
	 */
	private RecoveryPolicyService&Stub $policy;

	/**
	 * The suite mapper double.
	 *
	 * @var EncryptionSuiteMapper&MockObject
	 */
	private EncryptionSuiteMapper&Stub $suites;

	/**
	 * The CA mapper double.
	 *
	 * @var CACertificateMapper&MockObject
	 */
	private CACertificateMapper&MockObject $ca;

	/**
	 * The service under test.
	 *
	 * @var RecoveryKeyService
	 */
	private RecoveryKeyService $service;

	/**
	 * Set up the service over doubles; alice is the only officer.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->keys = $this->createMock(RecoveryKeyMapper::class);
		$this->copies = $this->createMock(RecoveryOfficerMapper::class);
		$this->policy = $this->createStub(RecoveryPolicyService::class);
		$this->policy->method('isOfficer')->willReturnCallback(static fn (string $userId): bool => $userId === 'alice');
		$this->policy->method('officers')->willReturn(['alice']);
		$this->policy->method('threshold')->willReturn(1);
		$this->suites = $this->createStub(EncryptionSuiteMapper::class);
		$this->ca = $this->createMock(CACertificateMapper::class);
		$issuance = $this->createStub(CertificateIssuanceService::class);
		$issuance->method('signPublicKey')->willReturn("-----BEGIN CERTIFICATE-----\nQUJD\n-----END CERTIFICATE-----");

		$this->service = new RecoveryKeyService(
			keyMapper: $this->keys,
			officerMapper: $this->copies,
			policy: $this->policy,
			suiteMapper: $this->suites,
			issuance: $issuance,
			caMapper: $this->ca,
			audit: $this->createStub(RecoveryAudit::class),
		);
	}//end setUp()

	/**
	 * The active key k1.
	 *
	 * @return RecoveryKey
	 */
	private static function key(): RecoveryKey {
		$key = new RecoveryKey();
		$key->setId('k1');
		$key->setCertificate('CERT');
		$key->setFingerprint('FP');
		$key->setStatus(RecoveryKeyService::STATUS_ACTIVE);
		return $key;
	}//end key()

	/**
	 * Without an active key there is no public info.
	 *
	 * @return void
	 */
	public function testNoActiveKeyMeansNoPublicInfo(): void {
		$this->keys->method('findByStatus')->willReturn([]);
		$this->ca->expects($this->never())->method('findRoot');

		$this->assertNull($this->service->publicInfo());
	}//end testNoActiveKeyMeansNoPublicInfo()

	/**
	 * A missing CA chain gives an empty chain, not a partial one.
	 *
	 * @return void
	 */
	public function testAMissingCaChainIsEmpty(): void {
		$this->keys->method('findByStatus')->willReturn([self::key()]);
		$this->ca->method('findActiveIntermediate')->willThrowException(new DoesNotExistException('none'));

		$this->assertSame(
			['id' => 'k1', 'certificate' => 'CERT', 'fingerprint' => 'FP', 'caChain' => []],
			$this->service->publicInfo()
		);
	}//end testAMissingCaChainIsEmpty()

	/**
	 * An officer without a stored copy of the key has none to read.
	 *
	 * @return void
	 */
	public function testAnOfficerWithoutACopyGetsNotFound(): void {
		$this->copies->method('findForKeyAndOfficer')->willThrowException(new DoesNotExistException('none'));

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('No recovery key copy');
		$this->service->ownCopy(officerUid: 'alice', recoveryKeyId: 'k1');
	}//end testAnOfficerWithoutACopyGetsNotFound()

	/**
	 * Retiring an unknown key is not found and writes nothing.
	 *
	 * @return void
	 */
	public function testRetiringAnUnknownKeyIsNotFound(): void {
		$this->keys->method('findById')->willThrowException(new DoesNotExistException('none'));
		$this->keys->expects($this->never())->method('update');

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('Recovery key not found');
		$this->service->retire(recoveryKeyId: 'nope', adminUid: 'admin');
	}//end testRetiringAnUnknownKeyIsNotFound()

	/**
	 * A certificate whose body is not base64 is fingerprinted over its text;
	 * a PEM one over its DER bytes.
	 *
	 * @return void
	 */
	public function testTheFingerprintFallsBackToTheText(): void {
		$this->assertSame(hash('sha256', 'not*base64'), RecoveryKeyService::fingerprint(certificatePem: 'not*base64'));
		$this->assertSame(
			hash('sha256', 'ABC'),
			RecoveryKeyService::fingerprint(certificatePem: "-----BEGIN CERTIFICATE-----\nQUJD\n-----END CERTIFICATE-----")
		);
	}//end testTheFingerprintFallsBackToTheText()

	/**
	 * An empty wrapped copy is refused before it is stored.
	 *
	 * @return void
	 */
	public function testAnEmptyWrappedCopyIsRefused(): void {
		$this->keys->method('findByStatus')->willReturn([]);
		$this->keys->method('insert')->willReturnArgument(0);
		$this->copies->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('A wrapped copy is empty');
		$this->service->createKey(officerUid: 'alice', publicKeyPem: 'PUB', copies: ['alice' => '  ']);
	}//end testAnEmptyWrappedCopyIsRefused()

	/**
	 * An officer without an active encryption suite cannot hold a copy.
	 *
	 * @return void
	 */
	public function testAnOfficerWithoutASuiteIsRefused(): void {
		$this->keys->method('findByStatus')->willReturn([]);
		$this->keys->method('insert')->willReturnArgument(0);
		$this->suites->method('findActiveByOwner')->willThrowException(new DoesNotExistException('none'));
		$this->copies->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Officer alice has no active encryption suite');
		$this->service->createKey(officerUid: 'alice', publicKeyPem: 'PUB', copies: ['alice' => 'WRAPPED']);
	}//end testAnOfficerWithoutASuiteIsRefused()
}//end class
