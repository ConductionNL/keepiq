<?php

/**
 * Unit tests for EncryptionSuiteService.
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
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Exception\ConflictException;
use OCA\Keepiq\Service\SuiteRevocation;
use OCA\Keepiq\Service\CertificateAuthorityService;
use OCA\Keepiq\Service\EncryptionSuiteProvisioningService;
use OCA\Keepiq\Service\EncryptionSuiteService;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\Audit\AuditMetadataPolicy;
use OCA\Keepiq\Event\EncryptionSuiteRevokedEvent;
use OCA\Keepiq\Tests\Support\FunctionShadow;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for EncryptionSuiteService.
 */
class EncryptionSuiteServiceTest extends TestCase {

	/**
	 * The service under test.
	 *
	 * @var EncryptionSuiteService
	 */
	private EncryptionSuiteService $service;

	/**
	 * The mocked suite mapper.
	 *
	 * @var EncryptionSuiteMapper
	 */
	private EncryptionSuiteMapper $mapper;

	/**
	 * The mocked CA service.
	 *
	 * @var CertificateAuthorityService
	 */
	private CertificateAuthorityService $caService;

	/**
	 * The mocked app config.
	 *
	 * @var IAppConfig
	 */
	private IAppConfig $appConfig;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(originalClassName: EncryptionSuiteMapper::class);
		$this->caService = $this->createMock(originalClassName: CertificateAuthorityService::class);
		$this->appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$userManager = $this->createMock(originalClassName: \OCP\IUserManager::class);
		$logger = $this->createMock(originalClassName: LoggerInterface::class);

		// The last revocation of every suite here was an ordinary one, so a
		// reinstate is not refused for being a compromise revoke (keepiq#865).
		$ordinaryRevoke = new \OCA\Keepiq\Db\AuditEntry();
		$ordinaryRevoke->setEventType(\OCA\Keepiq\Event\Audit\AuditEventTypes::SUITE_REVOKED);
		$ordinaryRevoke->setMetadata('{"reason":"test","markCompromised":false}');
		$auditEntries = $this->createMock(originalClassName: \OCA\Keepiq\Db\AuditEntryMapper::class);
		$auditEntries->method('findByObject')->willReturn([$ordinaryRevoke]);

		$this->service = new EncryptionSuiteService(
			mapper: $this->mapper,
			provisioning: new EncryptionSuiteProvisioningService(
				mapper: $this->mapper,
				caService: $this->caService,
				appConfig: $this->appConfig,
				userManager: $userManager,
				logger: $logger,
			),
			logger: $logger,
			reinstateGuard: new \OCA\Keepiq\Service\SuiteReinstateGuard(mapper: $this->mapper, auditEntries: $auditEntries),
		);
	}//end setUp()

	/**
	 * Test that createSuite succeeds when the CA is healthy.
	 *
	 * @return void
	 */
	public function testCreateSuiteSuccess(): void {
		$this->appConfig->method('getValueString')->willReturn('healthy');
		$this->caService->method('signPublicKey')->willReturn('-----BEGIN CERTIFICATE-----...');
		$this->mapper->expects($this->once())->method('insert');

		$suite = $this->service->createSuite('user', 'testuser', 'pubkey-pem', 'encrypted-pk');

		$this->assertEquals(expected: 'active', actual: $suite->getStatus());
		$this->assertEquals(expected: 'user', actual: $suite->getOwnerType());
		$this->assertEquals(expected: 'testuser', actual: $suite->getOwnerId());
	}//end testCreateSuiteSuccess()

	/**
	 * A plain create is refused when the owner already has an active suite.
	 *
	 * Issue #289. The endpoint checked auth, parameters and the migration write-lock,
	 * but never whether a suite already existed, so any authenticated session could
	 * mint a second `active` suite. Resolution selects the NEWEST active suite, so new
	 * secrets were sealed to a key the owner was not unlocking with — they decrypt for
	 * nobody, and nothing reports it at the time it happens.
	 *
	 * Asserts NO INSERT — nothing is persisted, which is the whole guarantee.
	 *
	 * It deliberately does NOT assert that signing is skipped. An earlier version of
	 * this fix checked state first so a refused create would spend no CA signature,
	 * and that ordering was wrong: a caller who both held a suite AND submitted
	 * malformed key material got 409, hiding a client error behind a state error. The
	 * Newman contract assertion "invalid public key is a 400 client error (not 500)"
	 * caught it. Signing now happens first, and the discarded certificate costs CPU
	 * only — no database write, and serials are random rather than a counter.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-plain-create-refuses-to-mint-a-second-active-suite
	 */
	public function testCreateSuiteRefusesASecondActiveSuite(): void {
		$this->appConfig->method('getValueString')->willReturn('healthy');
		$this->caService->method('signPublicKey')->willReturn('-----BEGIN CERTIFICATE-----...');
		$this->mapper->method('countActiveByOwner')->willReturn(1);

		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(exception: ConflictException::class);

		$this->service->createSuite('user', 'testuser', 'pubkey-pem', 'encrypted-pk');
	}//end testCreateSuiteRefusesASecondActiveSuite()

	/**
	 * Malformed key material reports as a CLIENT error even when a suite exists.
	 *
	 * The regression that the Newman contract suite caught and no unit test did: with
	 * the duplicate check running first, a caller who both held an active suite and
	 * submitted an unparseable public key received 409 instead of 400. Two things were
	 * wrong with the request and the response named the one the caller could do least
	 * about — "you already have a suite" tells them nothing about the garbage they
	 * sent, and a client fixing their key material would have had no signal at all.
	 *
	 * Pinned here so the ordering cannot quietly flip back: the exception type IS the
	 * contract, because the controller maps InvalidArgumentException to 400 and
	 * ConflictException to 409.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-plain-create-refuses-to-mint-a-second-active-suite
	 */
	public function testAMalformedKeyIsAClientErrorEvenWhenASuiteAlreadyExists(): void {
		$this->appConfig->method('getValueString')->willReturn('healthy');
		$this->mapper->method('countActiveByOwner')->willReturn(1);
		$this->caService->method('signPublicKey')
			->willThrowException(new InvalidArgumentException('Invalid public key PEM'));

		$this->mapper->expects($this->never())->method('insert');

		// InvalidArgumentException -> 400, NOT ConflictException -> 409.
		$this->expectException(exception: InvalidArgumentException::class);

		$this->service->createSuite('user', 'testuser', 'not-a-pem', 'encrypted-pk');
	}//end testAMalformedKeyIsAClientErrorEvenWhenASuiteAlreadyExists()

	/**
	 * Compromise recovery still gets its successor while the old suite is active.
	 *
	 * The counterpart to the refusal above, and the reason the guard is a parameter
	 * rather than an unconditional rule: for the duration of a migration an owner
	 * legitimately holds two active suites, because the browser decrypts what it is
	 * migrating with the old one while the successor takes new writes. A guard without
	 * this opt-out would make key rotation impossible — which is also why the
	 * invariant must not be a database uniqueness constraint.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-plain-create-refuses-to-mint-a-second-active-suite
	 */
	public function testCompromiseRecoveryMayCreateASuccessorWhileOneIsActive(): void {
		$this->appConfig->method('getValueString')->willReturn('healthy');
		$this->caService->method('signPublicKey')->willReturn('-----BEGIN CERTIFICATE-----...');
		// Never even asks: the successor path carries no single-active check, so the
		// count cannot accidentally start governing key rotation.
		$this->mapper->expects($this->never())->method('countActiveByOwner');

		$this->mapper->expects($this->once())->method('insert');

		$suite = $this->service->createSuccessorSuite(
			ownerType: 'user',
			ownerId: 'testuser',
			publicKeyPem: 'pubkey-pem',
			encryptedPrivateKey: 'encrypted-pk'
		);

		$this->assertEquals(expected: 'active', actual: $suite->getStatus());
	}//end testCompromiseRecoveryMayCreateASuccessorWhileOneIsActive()

	/**
	 * The owner check is scoped to the owner, not global.
	 *
	 * A guard that counted active suites across the whole instance would refuse every
	 * user after the first — the failure mode of a scoping bug here is a vault nobody
	 * new can set up, so the parameters are pinned rather than assumed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-plain-create-refuses-to-mint-a-second-active-suite
	 */
	public function testTheActiveSuiteCheckIsScopedToTheOwner(): void {
		$this->appConfig->method('getValueString')->willReturn('healthy');
		$this->caService->method('signPublicKey')->willReturn('-----BEGIN CERTIFICATE-----...');

		$this->mapper->expects($this->once())
			->method('countActiveByOwner')
			->with('user', 'alice')
			->willReturn(0);
		$this->mapper->expects($this->once())->method('insert');

		$this->service->createSuite('user', 'alice', 'pubkey-pem', 'encrypted-pk');
	}//end testTheActiveSuiteCheckIsScopedToTheOwner()

	/**
	 * Test that createSuite throws when the CA is degraded.
	 *
	 * @return void
	 */
	public function testCreateSuiteFailsWhenCaDegraded(): void {
		$this->appConfig->method('getValueString')->willReturn('degraded');

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessageMatches(regularExpression: '/not healthy/');

		$this->service->createSuite('user', 'testuser', 'pubkey', 'pk');
	}//end testCreateSuiteFailsWhenCaDegraded()

	/**
	 * Test that revokeSuite marks the suite as revoked.
	 *
	 * @return void
	 */
	public function testRevokeSuiteSuccess(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setStatus('active');

		$this->mapper->method('findById')->willReturn($suite);
		$this->mapper->expects($this->once())->method('update');

		$result = $this->service->revokeSuite('suite-1', new SuiteRevocation(reason: 'security concern', revokedBy: 'admin'));

		$this->assertEquals(expected: 'revoked', actual: $result->getStatus());
		$this->assertEquals(expected: 'admin', actual: $result->getRevokedBy());
	}//end testRevokeSuiteSuccess()

	/**
	 * Test that revoking a compromised suite throws.
	 *
	 * @return void
	 */
	public function testRevokeCompromisedSuiteFails(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setStatus('compromised');

		$this->mapper->method('findById')->willReturn($suite);

		$this->expectException(exception: InvalidArgumentException::class);
		$this->service->revokeSuite('suite-1', new SuiteRevocation(reason: 'test', revokedBy: 'admin'));
	}//end testRevokeCompromisedSuiteFails()

	/**
	 * Test that reinstateSuite reinstates a revoked suite.
	 *
	 * @return void
	 */
	public function testReinstateSuiteSuccess(): void {
		// Generate a real key pair for the test.
		$keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		openssl_pkey_export($keyPair, $privPem);

		// Create a self-signed cert.
		$csr = openssl_csr_new(['commonName' => 'Test'], $keyPair);
		$cert = openssl_csr_sign($csr, null, $keyPair, 365);
		openssl_x509_export($cert, $certPem);

		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setStatus('revoked');
		$suite->setCertificate($certPem);
		$suite->setRevokedAt(new \DateTime());
		$suite->setRevokedReason('test');
		$suite->setRevokedBy('admin');

		$this->mapper->method('findById')->willReturn($suite);
		$this->caService->method('signPublicKey')->willReturn('-----BEGIN CERTIFICATE-----...');
		$this->mapper->expects($this->once())->method('update');

		$result = $this->service->reinstateSuite('suite-1', 'admin');

		$this->assertEquals(expected: 'active', actual: $result->getStatus());
		$this->assertNotNull(actual: $result->getReinstatedBy());
		// Revocation audit fields should be preserved.
		$this->assertNotNull(actual: $result->getRevokedAt());
	}//end testReinstateSuiteSuccess()

	/**
	 * A revoked suite with an audit trail and the reinstate it guards.
	 *
	 * @param string|null $metadata The last SUITE_REVOKED metadata, or null for no entry
	 *
	 * @return EncryptionSuiteService
	 */
	private function serviceWithRevocation(?string $metadata): EncryptionSuiteService {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$suite->setStatus('revoked');
		$this->mapper->method('findById')->willReturn($suite);

		$entries = [];
		$reinstated = new \OCA\Keepiq\Db\AuditEntry();
		$reinstated->setEventType(\OCA\Keepiq\Event\Audit\AuditEventTypes::SUITE_REINSTATED);
		$entries[] = $reinstated;
		if ($metadata !== null) {
			$revoked = new \OCA\Keepiq\Db\AuditEntry();
			$revoked->setEventType(\OCA\Keepiq\Event\Audit\AuditEventTypes::SUITE_REVOKED);
			$revoked->setMetadata($metadata);
			$entries[] = $revoked;
		}

		$audit = $this->createMock(\OCA\Keepiq\Db\AuditEntryMapper::class);
		$audit->method('findByObject')->with('suite', 'suite-1')->willReturn($entries);

		return new EncryptionSuiteService(
			mapper: $this->mapper,
			provisioning: $this->createMock(EncryptionSuiteProvisioningService::class),
			logger: $this->createMock(LoggerInterface::class),
			reinstateGuard: new \OCA\Keepiq\Service\SuiteReinstateGuard(mapper: $this->mapper, auditEntries: $audit),
		);
	}//end serviceWithRevocation()

	/**
	 * A suite force-revoked as compromised cannot be reinstated: that would
	 * re-open every secret under a key declared to be in an attacker's hands
	 * (keepiq#865).
	 *
	 * @return void
	 */
	public function testReinstateRefusesASuiteRevokedAsCompromised(): void {
		$service = $this->serviceWithRevocation('{"reason":"taken over","markCompromised":true}');
		$this->mapper->expects($this->never())->method('update');

		try {
			$service->reinstateSuite('suite-1', 'admin');
			$this->fail('a compromise revocation must not be reinstated');
		} catch (\OCA\Keepiq\Exception\ReinstateRefusedException $e) {
			$this->assertSame('revoked_as_compromised', $e->getError());
		}
	}//end testReinstateRefusesASuiteRevokedAsCompromised()

	/**
	 * Without a revocation entry nothing shows the revoke was harmless, so the
	 * reinstate is refused rather than assumed safe.
	 *
	 * @return void
	 */
	public function testReinstateRefusesWhenTheRevocationCannotBeConfirmed(): void {
		$service = $this->serviceWithRevocation(null);

		$this->expectException(\OCA\Keepiq\Exception\ReinstateRefusedException::class);
		$service->reinstateSuite('suite-1', 'admin');
	}//end testReinstateRefusesWhenTheRevocationCannotBeConfirmed()

	/**
	 * A reinstate that would give the owner a second active suite is refused.
	 *
	 * @return void
	 */
	public function testReinstateRefusesWhenTheOwnerHasAnotherActiveSuite(): void {
		$service = $this->serviceWithRevocation('{"reason":"left","markCompromised":false}');
		$this->mapper->method('countActiveByOwner')->with('user', 'alice')->willReturn(1);

		try {
			$service->reinstateSuite('suite-1', 'admin');
			$this->fail('a second active suite must not be created');
		} catch (\OCA\Keepiq\Exception\ReinstateRefusedException $e) {
			$this->assertSame('owner_has_active_suite', $e->getError());
		}
	}//end testReinstateRefusesWhenTheOwnerHasAnotherActiveSuite()

	/**
	 * Test that reinstating a compromised suite throws.
	 *
	 * @return void
	 */
	public function testReinstateCompromisedSuiteFails(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setStatus('compromised');

		$this->mapper->method('findById')->willReturn($suite);

		$this->expectException(exception: InvalidArgumentException::class);
		$this->service->reinstateSuite('suite-1', 'admin');
	}//end testReinstateCompromisedSuiteFails()

	/**
	 * Test that reinstating an active suite throws.
	 *
	 * @return void
	 */
	public function testReinstateActiveSuiteFails(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setStatus('active');

		$this->mapper->method('findById')->willReturn($suite);

		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessageMatches(regularExpression: '/Only revoked/');
		$this->service->reinstateSuite('suite-1', 'admin');
	}//end testReinstateActiveSuiteFails()

	/**
	 * Test that getSuite delegates to the mapper.
	 *
	 * @return void
	 */
	public function testGetSuiteDelegatesToMapper(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');

		$this->mapper->method('findById')
			->with('suite-1')
			->willReturn($suite);

		$result = $this->service->getSuite('suite-1');

		$this->assertSame(expected: $suite, actual: $result);
	}//end testGetSuiteDelegatesToMapper()

	/**
	 * Test that getActiveSuite delegates to the mapper.
	 *
	 * @return void
	 */
	public function testGetActiveSuiteDelegatesToMapper(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setStatus('active');

		$this->mapper->method('findActiveByOwner')
			->with('user', 'testuser')
			->willReturn($suite);

		$result = $this->service->getActiveSuite('user', 'testuser');

		$this->assertSame(expected: $suite, actual: $result);
	}//end testGetActiveSuiteDelegatesToMapper()

	/**
	 * Test that getSuitesByOwner delegates to the mapper.
	 *
	 * @return void
	 */
	public function testGetSuitesByOwnerDelegatesToMapper(): void {
		$suite1 = new EncryptionSuite();
		$suite1->setId('suite-1');
		$suite2 = new EncryptionSuite();
		$suite2->setId('suite-2');

		$this->mapper->method('findByOwner')
			->with('user', 'testuser')
			->willReturn([$suite1, $suite2]);

		$result = $this->service->getSuitesByOwner('user', 'testuser');

		$this->assertCount(expectedCount: 2, haystack: $result);
		$this->assertSame(expected: 'suite-1', actual: $result[0]->getId());
		$this->assertSame(expected: 'suite-2', actual: $result[1]->getId());
	}//end testGetSuitesByOwnerDelegatesToMapper()

	/**
	 * provisionForApplication extracts the public key from the CSR and
	 * keys the new suite to owner_type=application.
	 *
	 * @return void
	 */
	public function testProvisionForApplicationKeysSuiteToApplication(): void {
		$csr = (string)file_get_contents(__DIR__ . '/../fixtures/csr-4096.pem');

		$this->appConfig->method('getValueString')
			->with('keepiq', 'ca_status', 'unknown')
			->willReturn('healthy');

		$this->caService->expects($this->once())
			->method('signPublicKey')
			->with($this->isType('string'), 'app-42')
			->willReturn('-----BEGIN CERTIFICATE-----STUB-----END CERTIFICATE-----');

		$captured = null;
		$this->mapper->expects($this->once())
			->method('insert')
			->willReturnCallback(
				static function (EncryptionSuite $entity) use (&$captured) {
					$captured = $entity;
					return $entity;
				}
			);

		$result = $this->service->provisionForApplication(
			applicationId: 'app-42',
			csrPem: $csr,
		);

		$this->assertSame($captured, $result);
		$this->assertSame('application', $result->getOwnerType());
		$this->assertSame('app-42', $result->getOwnerId());
		$this->assertSame('', $result->getPrivateKey(), 'application suites store no private key');
		$this->assertSame('active', $result->getStatus());
	}//end testProvisionForApplicationKeysSuiteToApplication()

	/**
	 * provisionForApplication rejects a malformed CSR.
	 *
	 * @return void
	 */
	public function testProvisionForApplicationRejectsMalformedCsr(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Could not extract public key from CSR');
		$this->service->provisionForApplication(
			applicationId: 'app-42',
			csrPem: 'not-a-csr',
		);
	}//end testProvisionForApplicationRejectsMalformedCsr()

	/**
	 * provisionForApplication requires non-empty arguments.
	 *
	 * @return void
	 */
	public function testProvisionForApplicationRequiresApplicationId(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('applicationId is required');
		$this->service->provisionForApplication(applicationId: '', csrPem: 'csr');
	}//end testProvisionForApplicationRequiresApplicationId()

	/**
	 * An administrator force-revoke threads the compromise flag onto the
	 * dispatched EncryptionSuiteRevokedEvent and records all three keys —
	 * reason, markCompromised and emergencyContactsDestroyed (the count, never
	 * any identity) — in the SUITE_REVOKED audit metadata (ADR-005 D5).
	 *
	 * @return void
	 */
	public function testRevokeSuiteThreadsCompromiseAndCountIntoEventAndAudit(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$suite->setStatus('active');

		$this->mapper->method('findById')->willReturn($suite);
		$this->mapper->expects($this->once())->method('update');

		$dispatched = [];
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')
			->willReturnCallback(
				function (object $event) use (&$dispatched): void {
					$dispatched[] = $event;
				}
			);

		$service = new EncryptionSuiteService(
			mapper: $this->mapper,
			provisioning: new EncryptionSuiteProvisioningService(
				mapper: $this->mapper,
				caService: $this->caService,
				appConfig: $this->appConfig,
				userManager: $this->createMock(originalClassName: \OCP\IUserManager::class),
				logger: $this->createMock(originalClassName: LoggerInterface::class),
			),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			eventDispatcher: $dispatcher,
		);

		$service->revokeSuite(
			id: 'suite-1',
			revocation: (new SuiteRevocation(reason: 'stolen laptop', revokedBy: 'admin', contactsDestroyed: 4))->asCompromise(),
		);

		$revokedEvents = array_filter(
			$dispatched,
			static fn ($event) => $event instanceof EncryptionSuiteRevokedEvent
		);
		$this->assertCount(expectedCount: 1, haystack: $revokedEvents);
		$this->assertTrue(array_values($revokedEvents)[0]->getCompromised());

		$audits = array_filter(
			$dispatched,
			static fn ($event) => $event instanceof AuditEvent
				&& $event->getEventType() === AuditEventTypes::SUITE_REVOKED
		);
		$this->assertCount(expectedCount: 1, haystack: $audits);
		$metadata = array_values($audits)[0]->getMetadata();
		$this->assertSame('stolen laptop', $metadata['reason']);
		$this->assertTrue($metadata['markCompromised']);
		$this->assertSame(4, $metadata['emergencyContactsDestroyed']);
		// The count crosses the wire; no contact identity does.
		$this->assertArrayNotHasKey('granteeUserId', $metadata);
	}//end testRevokeSuiteThreadsCompromiseAndCountIntoEventAndAudit()

	/**
	 * The owner path leaves the compromise flag false, so the dispatched event's
	 * compromised flag is false — the owner revoke stays behaviourally unchanged.
	 *
	 * @return void
	 */
	public function testOwnerRevokeLeavesCompromiseFlagFalse(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$suite->setStatus('active');

		$this->mapper->method('findById')->willReturn($suite);

		$dispatched = [];
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')
			->willReturnCallback(
				function (object $event) use (&$dispatched): void {
					$dispatched[] = $event;
				}
			);

		$service = new EncryptionSuiteService(
			mapper: $this->mapper,
			provisioning: new EncryptionSuiteProvisioningService(
				mapper: $this->mapper,
				caService: $this->caService,
				appConfig: $this->appConfig,
				userManager: $this->createMock(originalClassName: \OCP\IUserManager::class),
				logger: $this->createMock(originalClassName: LoggerInterface::class),
			),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			eventDispatcher: $dispatcher,
		);

		// Owner-path call shape: no markCompromised, no count.
		$service->revokeSuite(id: 'suite-1', revocation: new SuiteRevocation(reason: 'housekeeping', revokedBy: 'alice'));

		$revokedEvents = array_values(
			array_filter(
				$dispatched,
				static fn ($event) => $event instanceof EncryptionSuiteRevokedEvent
			)
		);
		$this->assertCount(expectedCount: 1, haystack: $revokedEvents);
		$this->assertFalse($revokedEvents[0]->getCompromised());
	}//end testOwnerRevokeLeavesCompromiseFlagFalse()

	/**
	 * Build the service with a dispatcher that collects every event.
	 *
	 * @param array<int,object> $dispatched Receives the dispatched events
	 *
	 * @return EncryptionSuiteService
	 */
	private function serviceCollecting(array &$dispatched): EncryptionSuiteService {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')
			->willReturnCallback(
				function (object $event) use (&$dispatched): void {
					$dispatched[] = $event;
				}
			);

		return new EncryptionSuiteService(
			mapper: $this->mapper,
			provisioning: new EncryptionSuiteProvisioningService(
				mapper: $this->mapper,
				caService: $this->caService,
				appConfig: $this->appConfig,
				userManager: $this->createMock(originalClassName: \OCP\IUserManager::class),
				logger: $this->createMock(originalClassName: LoggerInterface::class),
			),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			eventDispatcher: $dispatcher,
		);
	}//end serviceCollecting()

	/**
	 * markCompromised runs only when a recovery completes, so it records
	 * recovery_completed. It recorded recovery_started, which put a start in
	 * the trail at every completion and no completion at all (keepiq#870).
	 *
	 * @return void
	 */
	public function testMarkCompromisedRecordsRecoveryCompleted(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-old');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$suite->setStatus('active');
		$this->mapper->method('findById')->willReturn($suite);

		$dispatched = [];
		$this->serviceCollecting($dispatched)->markCompromised(id: 'suite-old', compromisedBy: 'alice');

		$types = array_map(
			static fn (AuditEvent $event): string => $event->getEventType(),
			array_values(array_filter($dispatched, static fn ($event) => $event instanceof AuditEvent))
		);
		$this->assertSame([AuditEventTypes::SUITE_RECOVERY_COMPLETED], $types);
	}//end testMarkCompromisedRecordsRecoveryCompleted()

	/**
	 * A refused revoke reaches the audit trail with its reason code and
	 * nothing else from the request (keepiq#870).
	 *
	 * @return void
	 */
	public function testRecordRevokeRefusedDispatchesAnAuditEvent(): void {
		$dispatched = [];
		$this->serviceCollecting($dispatched)->recordRevokeRefused(
			suiteId: 'suite-1',
			actorId: 'admin',
			reasonCode: 'migration_in_progress',
			markCompromised: true,
		);

		$this->assertCount(1, $dispatched);
		$event = $dispatched[0];
		$this->assertInstanceOf(AuditEvent::class, $event);
		$this->assertSame(AuditEventTypes::SUITE_REVOKE_REFUSED, $event->getEventType());
		$this->assertSame('admin', $event->getActorId());
		$this->assertSame('suite', $event->getObjectType());
		$this->assertSame('suite-1', $event->getObjectId());
		$this->assertSame(['reasonCode' => 'migration_in_progress', 'markCompromised' => true], $event->getMetadata());
		$this->assertSame(
			['reasonCode', 'markCompromised'],
			AuditMetadataPolicy::WHITELIST[AuditEventTypes::SUITE_REVOKE_REFUSED]
		);
	}//end testRecordRevokeRefusedDispatchesAnAuditEvent()

	/**
	 * The containment tally reaches the audit trail as counts, flagged
	 * incomplete when a step failed (keepiq#1189).
	 *
	 * @return void
	 */
	public function testRecordContainmentDispatchesAnAuditEvent(): void {
		$dispatched = [];
		$this->serviceCollecting($dispatched)->recordContainment(
			suiteId: 'suite-1',
			actorId: 'admin',
			tally: ['stamped' => 4, 'notified' => 1, 'failed' => 2],
		);

		$this->assertCount(1, $dispatched);
		$event = $dispatched[0];
		$this->assertInstanceOf(AuditEvent::class, $event);
		$this->assertSame(AuditEventTypes::SUITE_COMPROMISE_CONTAINED, $event->getEventType());
		$this->assertSame('admin', $event->getActorId());
		$this->assertSame('suite', $event->getObjectType());
		$this->assertSame('suite-1', $event->getObjectId());
		$this->assertSame(
			['stamped' => 4, 'notified' => 1, 'failed' => 2, 'incomplete' => true, 'migrationEndFailed' => false],
			$event->getMetadata()
		);
		$this->assertSame(
			['stamped', 'notified', 'failed', 'incomplete', 'migrationEndFailed'],
			AuditMetadataPolicy::WHITELIST[AuditEventTypes::SUITE_COMPROMISE_CONTAINED]
		);
	}//end testRecordContainmentDispatchesAnAuditEvent()

	/**
	 * A containment without failures is not flagged incomplete.
	 *
	 * @return void
	 */
	public function testACompleteContainmentIsNotFlaggedIncomplete(): void {
		$dispatched = [];
		$this->serviceCollecting($dispatched)->recordContainment(
			suiteId: 'suite-1',
			actorId: 'admin',
			tally: ['stamped' => 1, 'notified' => 1, 'failed' => 0],
		);

		$this->assertFalse($dispatched[0]->getMetadata()['incomplete']);
	}//end testACompleteContainmentIsNotFlaggedIncomplete()

	/**
	 * A failed migration end is recorded, so the trail shows the compromise
	 * response is unfinished (keepiq#1189).
	 *
	 * @return void
	 */
	public function testAFailedMigrationEndIsRecorded(): void {
		$dispatched = [];
		$this->serviceCollecting($dispatched)->recordContainment(
			suiteId: 'suite-1',
			actorId: 'admin',
			tally: ['stamped' => 1, 'notified' => 1, 'failed' => 1],
			migrationEndFailed: true,
		);

		$this->assertTrue($dispatched[0]->getMetadata()['migrationEndFailed']);
	}//end testAFailedMigrationEndIsRecorded()
	/**
	 * updateSuite() persists the suite through the mapper and returns the stored row.
	 *
	 * @return void
	 */
	public function testUpdateSuitePersistsThroughTheMapper(): void {
		$suite  = new EncryptionSuite();
		$stored = new EncryptionSuite();
		$this->mapper->expects($this->once())->method('update')->with($suite)->willReturn($stored);

		$this->assertSame($stored, $this->service->updateSuite(suite: $suite));
	}//end testUpdateSuitePersistsThroughTheMapper()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * provisionForApplication refuses a CSR whose public-key details OpenSSL cannot read, and stores nothing.
	 *
	 * @return void
	 */
	public function testProvisionForApplicationRejectsUnreadableKeyDetails(): void {
		$csr = (string)file_get_contents(__DIR__ . '/../fixtures/csr-4096.pem');
		FunctionShadow::override('openssl_pkey_get_details', static fn (): bool => false);
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Public key details unreadable from CSR');
		$this->service->provisionForApplication(
			applicationId: 'app-42',
			csrPem: $csr,
		);
	}//end testProvisionForApplicationRejectsUnreadableKeyDetails()
}//end class
