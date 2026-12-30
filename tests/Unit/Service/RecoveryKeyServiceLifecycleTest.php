<?php

/**
 * Unit tests for the key lifecycle of RecoveryKeyService.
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
use OCA\Keepiq\Db\CACertificate;
use OCA\Keepiq\Db\CACertificateMapper;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\RecoveryKey;
use OCA\Keepiq\Db\RecoveryKeyMapper;
use OCA\Keepiq\Db\RecoveryOfficer;
use OCA\Keepiq\Db\RecoveryOfficerMapper;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Service\CertificateIssuanceService;
use OCA\Keepiq\Service\RecoveryAudit;
use OCA\Keepiq\Service\RecoveryKeyService;
use OCA\Keepiq\Service\RecoveryPolicyService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Creating, reading, replacing and retiring the organisation recovery key.
 *
 * @spec openspec/specs/organisation-account-recovery/spec.md
 */
#[CoversClass(RecoveryKeyService::class)]
#[UsesClass(RecoveryKey::class)]
#[UsesClass(RecoveryOfficer::class)]
#[UsesClass(EncryptionSuite::class)]
#[UsesClass(CACertificate::class)]
#[AllowMockObjectsWithoutExpectations]
class RecoveryKeyServiceLifecycleTest extends TestCase {

	/**
	 * The certificate the CA double signs: base64 "ABC" between the markers.
	 */
	private const CERT = "-----BEGIN CERTIFICATE-----\nQUJD\n-----END CERTIFICATE-----";

	/**
	 * The key mapper double.
	 *
	 * @var RecoveryKeyMapper&MockObject
	 */
	private RecoveryKeyMapper&MockObject $keys;

	/**
	 * The officer-copy mapper double.
	 *
	 * @var RecoveryOfficerMapper&MockObject
	 */
	private RecoveryOfficerMapper&MockObject $copies;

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
	private CACertificateMapper&Stub $ca;

	/**
	 * The audit double.
	 *
	 * @var RecoveryAudit&MockObject
	 */
	private RecoveryAudit&MockObject $audit;

	/**
	 * The service under test.
	 *
	 * @var RecoveryKeyService
	 */
	private RecoveryKeyService $service;

	/**
	 * Set up the service over doubles; alice and bob are the officers, threshold 2.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->keys = $this->createMock(RecoveryKeyMapper::class);
		$this->copies = $this->createMock(RecoveryOfficerMapper::class);
		$policy = $this->createStub(RecoveryPolicyService::class);
		$policy->method('isOfficer')->willReturnCallback(static fn (string $userId): bool => in_array($userId, ['alice', 'bob'], true));
		$policy->method('officers')->willReturn(['bob', 'alice']);
		$policy->method('threshold')->willReturn(2);
		$this->suites = $this->createStub(EncryptionSuiteMapper::class);
		$this->ca = $this->createStub(CACertificateMapper::class);
		$issuance = $this->createStub(CertificateIssuanceService::class);
		$issuance->method('signPublicKey')->willReturn(self::CERT);
		$this->audit = $this->createMock(RecoveryAudit::class);

		$this->service = new RecoveryKeyService(
			keyMapper: $this->keys,
			officerMapper: $this->copies,
			policy: $policy,
			suiteMapper: $this->suites,
			issuance: $issuance,
			caMapper: $this->ca,
			audit: $this->audit,
		);
	}//end setUp()

	/**
	 * A key with the given id and status.
	 *
	 * @param string $id     The key id
	 * @param string $status The key status
	 *
	 * @return RecoveryKey
	 */
	private static function key(string $id, string $status): RecoveryKey {
		$key = new RecoveryKey();
		$key->setId($id);
		$key->setCertificate('CERT-' . $id);
		$key->setFingerprint('FP-' . $id);
		$key->setStatus($status);
		return $key;
	}//end key()

	/**
	 * Every officer has an active suite named after them.
	 *
	 * @return void
	 */
	private function officersHaveSuites(): void {
		$this->suites->method('findActiveByOwner')->willReturnCallback(
			static function (string $type, string $owner): EncryptionSuite {
				$suite = new EncryptionSuite();
				$suite->setId('suite-' . $owner);
				return $suite;
			}
		);
	}//end officersHaveSuites()

	/**
	 * The active key is the first one the mapper finds for that status.
	 *
	 * @return void
	 */
	public function testTheActiveKeyIsTheFirstActiveOne(): void {
		$this->keys->expects($this->once())->method('findByStatus')->with('active')
			->willReturn([self::key('k1', 'active'), self::key('k2', 'active')]);

		$this->assertSame('k1', $this->service->activeKey()?->getId());
	}//end testTheActiveKeyIsTheFirstActiveOne()

	/**
	 * Public info carries the key's certificate, fingerprint and the CA chain, intermediate first.
	 *
	 * @return void
	 */
	public function testPublicInfoCarriesTheCertificateAndTheChain(): void {
		$this->keys->method('findByStatus')->willReturn([self::key('k1', 'active')]);
		$intermediate = new CACertificate();
		$intermediate->setCertificate('INTERMEDIATE');
		$root = new CACertificate();
		$root->setCertificate('ROOT');
		$this->ca->method('findActiveIntermediate')->willReturn($intermediate);
		$this->ca->method('findRoot')->willReturn($root);

		$this->assertSame(
			['id' => 'k1', 'certificate' => 'CERT-k1', 'fingerprint' => 'FP-k1', 'caChain' => ['INTERMEDIATE', 'ROOT']],
			$this->service->publicInfo()
		);
	}//end testPublicInfoCarriesTheCertificateAndTheChain()

	/**
	 * The fingerprint is the SHA-256 of the certificate's DER bytes, not of its PEM text.
	 *
	 * @return void
	 */
	public function testTheFingerprintHashesTheDerBytes(): void {
		$this->assertSame(hash('sha256', 'ABC'), RecoveryKeyService::fingerprint(self::CERT));
		$this->assertNotSame(hash('sha256', self::CERT), RecoveryKeyService::fingerprint(self::CERT));
	}//end testTheFingerprintHashesTheDerBytes()

	/**
	 * Creating a key retires the old active key, stores a copy per officer and records the audit event.
	 *
	 * @return void
	 */
	public function testCreatingAKeyRetiresTheOldOneAndStoresACopyPerOfficer(): void {
		$this->officersHaveSuites();
		$old = self::key('old', 'active');
		$this->keys->method('findByStatus')->with('active')->willReturn([$old]);
		$this->keys->expects($this->once())->method('update')->with($old);
		$this->keys->expects($this->once())->method('insert')->willReturnArgument(0);
		$stored = [];
		$this->copies->expects($this->exactly(2))->method('insert')->willReturnCallback(
			static function (RecoveryOfficer $copy) use (&$stored): RecoveryOfficer {
				$stored[$copy->getOfficerUid()] = $copy;
				return $copy;
			}
		);
		$this->audit->expects($this->once())->method('record')
			->with('alice', RecoveryAudit::KEY_CREATED, $this->isString());

		$key = $this->service->createKey('alice', 'PUBLIC-KEY', ['alice' => 'wrapped-a', 'bob' => 'wrapped-b']);

		$this->assertSame('retiring', $old->getStatus());
		$this->assertSame('active', $key->getStatus());
		$this->assertSame(self::CERT, $key->getCertificate());
		$this->assertSame(hash('sha256', 'ABC'), $key->getFingerprint());
		$this->assertSame(2, $key->getThreshold());
		$this->assertSame('alice', $key->getCreatedBy());
		$this->assertSame(['alice', 'bob'], array_keys(array_map(static fn ($c) => $c, $stored)));
		$this->assertSame('wrapped-b', $stored['bob']->getWrappedPrivateKey());
		$this->assertSame('suite-bob', $stored['bob']->getOfficerSuiteId());
		$this->assertSame($key->getId(), $stored['alice']->getRecoveryKeyId());
		$this->assertSame('alice', $stored['bob']->getAddedBy());
	}//end testCreatingAKeyRetiresTheOldOneAndStoresACopyPerOfficer()

	/**
	 * Only an officer can create the key, and nothing is stored when someone else tries.
	 *
	 * @return void
	 */
	public function testANonOfficerCannotCreateTheKey(): void {
		$this->keys->expects($this->never())->method('insert');
		$this->copies->expects($this->never())->method('insert');

		$this->expectException(ForbiddenException::class);
		$this->service->createKey('mallory', 'PUBLIC-KEY', ['alice' => 'a', 'bob' => 'b']);
	}//end testANonOfficerCannotCreateTheKey()

	/**
	 * The copies must name exactly the officers: a missing or extra copy is refused before anything is stored.
	 *
	 * @return void
	 */
	public function testTheCopiesMustNameExactlyTheOfficers(): void {
		$this->keys->expects($this->never())->method('insert');

		foreach ([['alice' => 'a'], ['alice' => 'a', 'bob' => 'b', 'carol' => 'c']] as $copies) {
			try {
				$this->service->createKey('alice', 'PUBLIC-KEY', $copies);
				$this->fail('A copy list that is not the officer list must be refused');
			} catch (InvalidArgumentException $exception) {
				$this->assertSame('Send exactly one wrapped copy for each named officer', $exception->getMessage());
			}
		}
	}//end testTheCopiesMustNameExactlyTheOfficers()

	/**
	 * An officer reads their own copy of the active key by default.
	 *
	 * @return void
	 */
	public function testAnOfficerReadsTheirCopyOfTheActiveKey(): void {
		$this->keys->method('findByStatus')->willReturn([self::key('k1', 'active')]);
		$copy = new RecoveryOfficer();
		$copy->setWrappedPrivateKey('wrapped-a');
		$this->copies->expects($this->once())->method('findForKeyAndOfficer')->with('k1', 'alice')->willReturn($copy);

		$this->assertSame('wrapped-a', $this->service->ownCopy('alice')->getWrappedPrivateKey());
	}//end testAnOfficerReadsTheirCopyOfTheActiveKey()

	/**
	 * Replacing a copy after a suite rotation stores the new wrapping under the officer's new suite.
	 *
	 * @return void
	 */
	public function testReplacingACopyFollowsTheNewSuite(): void {
		$this->officersHaveSuites();
		$copy = new RecoveryOfficer();
		$copy->setWrappedPrivateKey('old-wrapping');
		$copy->setOfficerSuiteId('suite-old');
		$this->copies->method('findForKeyAndOfficer')->with('k1', 'alice')->willReturn($copy);
		$this->copies->expects($this->once())->method('update')->with($copy);

		$this->service->replaceOwnCopy('alice', 'k1', 'new-wrapping');

		$this->assertSame('new-wrapping', $copy->getWrappedPrivateKey());
		$this->assertSame('suite-alice', $copy->getOfficerSuiteId());
	}//end testReplacingACopyFollowsTheNewSuite()

	/**
	 * Retiring a key marks it retired, stamps the time and records who did it.
	 *
	 * @return void
	 */
	public function testRetiringAKeyMarksItRetiredAndRecordsTheAdmin(): void {
		$key = self::key('k1', 'active');
		$this->keys->method('findById')->with('k1')->willReturn($key);
		$this->keys->expects($this->once())->method('update')->with($key);
		$this->audit->expects($this->once())->method('record')->with('admin', RecoveryAudit::KEY_RETIRED, 'k1');

		$this->service->retire('k1', 'admin');

		$this->assertSame('retired', $key->getStatus());
		$this->assertNotNull($key->getRetiredAt());
	}//end testRetiringAKeyMarksItRetiredAndRecordsTheAdmin()
}//end class
