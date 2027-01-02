<?php

/**
 * Unit tests for SecretService.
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
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretListFilter;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRowWindow;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Exception\SuiteBlockedException;
use OCA\Keepiq\Exception\ViewOnlyCopyException;
use OCA\Keepiq\Exception\WriteLockedException;
use OCA\Keepiq\Service\CredentialFields;
use OCA\Keepiq\Service\FederatedShareService;
use OCA\Keepiq\Service\FolderOwnershipGuard;
use OCA\Keepiq\Service\LinkShareService;
use OCA\Keepiq\Service\MigrationService;
use OCA\Keepiq\Service\SecretDeleteCascade;
use OCA\Keepiq\Service\SecretEdit;
use OCA\Keepiq\Service\SecretListFilters;
use OCA\Keepiq\Service\SecretListQuery;
use OCA\Keepiq\Service\SecretListWindow;
use OCA\Keepiq\Service\SecretService;
use OCA\Keepiq\Service\SecretTypeService;
use OCA\Keepiq\Service\SecretVersionService;
use OCA\Keepiq\Service\ShareSaveRequiredGuard;
use OCA\Keepiq\Service\ViewOnlyCopyGuard;
use OCA\Keepiq\Tests\Support\FunctionShadow;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for SecretService.
 */
#[AllowMockObjectsWithoutExpectations]
class SecretServiceTest extends TestCase {

	/**
	 * @var SecretService
	 */
	private SecretService $service;

	/**
	 * @var SecretMapper
	 */
	private $mapper;

	/**
	 * @var SecretTypeService
	 */
	private $typeService;

	/**
	 * @var EncryptionSuiteMapper
	 */
	private $suiteMapper;

	/**
	 * @var MigrationService
	 */
	private $migrationService;

	/**
	 * @var LinkShareService
	 */
	private $linkShareService;

	/**
	 * @var FolderOwnershipGuard
	 */
	private FolderOwnershipGuard $folderOwnership;

	/**
	 * Set up fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(SecretMapper::class);
		$this->typeService = $this->createMock(SecretTypeService::class);
		$this->suiteMapper = $this->createMock(EncryptionSuiteMapper::class);
		$this->migrationService = $this->createMock(MigrationService::class);
		$this->linkShareService = $this->createMock(LinkShareService::class);
		$logger = $this->createStub(LoggerInterface::class);

		// Keepiq#795: a folder move is checked against the owner. In these
		// tests alice owns every folder, through the real guard.
		$folderMapper = $this->createStub(FolderMapper::class);
		$folderMapper->method('findById')->willReturnCallback(
			static function (string $id): Folder {
				$folder = new Folder();
				$folder->setId($id);
				$folder->setOwnerType('user');
				$folder->setOwnerId('alice');
				return $folder;
			}
		);
		$this->folderOwnership = new FolderOwnershipGuard($folderMapper);

		$this->service = new SecretService(
			mapper: $this->mapper,
			typeService: $this->typeService,
			suiteMapper: $this->suiteMapper,
			migrationService: $this->migrationService,
			linkShareService: $this->linkShareService,
			logger: $logger,
			db: $this->createStub(\OCP\IDBConnection::class),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
			shareSaveRequired: $this->createStub(ShareSaveRequiredGuard::class),
			folderOwnership: $this->folderOwnership,
			deleteCascade: $this->createStub(SecretDeleteCascade::class),
		);
	}//end setUp()

	/**
	 * Build a suite with a status.
	 *
	 * @param string $status The suite status
	 * @param string $id The suite ID
	 *
	 * @return EncryptionSuite
	 */
	private function makeSuite(string $status = 'active', string $id = 'suite-1'): EncryptionSuite {
		$suite = new EncryptionSuite();
		$suite->setId($id);
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$suite->setStatus($status);
		return $suite;
	}//end makeSuite()

	/**
	 * Build a secret owned by alice.
	 *
	 * @param string $id The secret ID
	 * @param string $ownerId The owner ID
	 * @param string $suiteId The suite ID
	 *
	 * @return Secret
	 */
	private function makeSecret(string $id = 's-1', string $ownerId = 'alice', string $suiteId = 'suite-1'): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setName('GitHub');
		$secret->setUrl('https://github.com');
		$secret->setTypeId('login-id');
		$secret->setKey('CIPHERTEXT');
		$secret->setEncryptionSuiteId($suiteId);
		$secret->setOwnerType('user');
		$secret->setOwnerId($ownerId);
		return $secret;
	}//end makeSecret()

	/**
	 * Build a secret with a specific name (and a non-matching url), for
	 * bounded-scan tests that need distinct filler vs. target rows.
	 *
	 * @param string $id The secret ID
	 * @param string $name The plaintext name
	 *
	 * @return Secret
	 */
	private function makeNamedSecret(string $id, string $name): Secret {
		$secret = $this->makeSecret(id: $id);
		$secret->setName($name);
		$secret->setUrl('https://example.invalid/' . $id);
		return $secret;
	}//end makeNamedSecret()

	/**
	 * Create stores the encrypted blob and records the suite.
	 *
	 * @return void
	 */
	public function testCreateStoresCiphertextAndSuite(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->suiteMapper->method('findActiveByOwner')->willReturn($this->makeSuite());
		$this->typeService->method('resolveTypeForSecret')->willReturn('login-id');
		$this->mapper->expects($this->once())->method('insert');

		$secret = $this->service->create(
			data: ['name' => 'GitHub', 'key' => 'CIPHERTEXT'],
			userId: 'alice',
		);

		$this->assertSame('CIPHERTEXT', $secret->getKey());
		$this->assertSame('suite-1', $secret->getEncryptionSuiteId());
		$this->assertSame('login-id', $secret->getTypeId());
	}//end testCreateStoresCiphertextAndSuite()

	/**
	 * Create requires a name and a key.
	 *
	 * @return void
	 */
	public function testCreateMissingFieldsRejected(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->expectException(InvalidArgumentException::class);
		$this->service->create(data: ['name' => 'NoKey'], userId: 'alice');
	}//end testCreateMissingFieldsRejected()

	/**
	 * Create is blocked when no active suite exists (e.g. revoked).
	 *
	 * @return void
	 */
	/**
	 * An ordinary user create still refuses an empty key.
	 *
	 * The placeholder exception must never become the default: a Secret with no
	 * value and no request justifying it is litter, and this is the failure the
	 * opt-in exists to keep out.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function testCreateStillRefusesAnEmptyKeyByDefault(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('A secret requires a name and a key');
		$this->service->create(
			data: ['name' => 'has-a-name', 'key' => ''],
			userId: 'alice',
		);
	}//end testCreateStillRefusesAnEmptyKeyByDefault()

	/**
	 * `allowUnfilled` permits the keyless secret-request placeholder.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function testCreateAllowsAnUnfilledPlaceholder(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->suiteMapper->method('findActiveByOwner')->willReturn($this->makeSuite());
		$this->typeService->method('resolveTypeForSecret')->willReturn('login-id');
		$this->mapper->expects($this->once())->method('insert');

		$secret = $this->service->create(
			data: ['name' => 'Unfilled request', 'key' => ''],
			userId: 'alice',
			allowUnfilled: true,
		);

		$this->assertSame('', $secret->getKey());
		$this->assertSame('user', $secret->getOwnerType());
		$this->assertSame('alice', $secret->getOwnerId());
		$this->assertSame('suite-1', $secret->getEncryptionSuiteId());
	}//end testCreateAllowsAnUnfilledPlaceholder()

	/**
	 * A NAME is required in both modes.
	 *
	 * A nameless empty Secret cannot be identified in a vault, so the exception
	 * relaxes the key requirement only.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function testUnfilledPlaceholderStillRequiresAName(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);

		$this->expectException(InvalidArgumentException::class);
		$this->service->create(
			data: ['name' => '', 'key' => ''],
			userId: 'alice',
			allowUnfilled: true,
		);
	}//end testUnfilledPlaceholderStillRequiresAName()

	/**
	 * Filling a placeholder does not snapshot its empty prior state.
	 *
	 * Regression guard for a 500 that reached a live instance. `update()` snapshots
	 * the PRE-update row; for a placeholder that row has an empty `key`, and
	 * SecretVersion::$key defaults to '' — so the Entity setter never marked it
	 * dirty, QBMapper omitted the column, and the NOT NULL constraint on
	 * keepiq_secret_versions.key rejected the insert. The recipient saw
	 * "Unable to fulfil request".
	 *
	 * Skipping is also right on its own terms: a first fill has no earlier value to
	 * return to, so the version row would say "nothing".
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function testFillingAPlaceholderDoesNotSnapshotItsEmptyState(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);

		$placeholder = new Secret();
		$placeholder->setId('sec-placeholder');
		$placeholder->setName('Unfilled request');
		$placeholder->setKey('');
		$placeholder->setOwnerType('user');
		$placeholder->setOwnerId('alice');
		$placeholder->setEncryptionSuiteId('suite-1');
		$this->mapper->method('findById')->willReturn($placeholder);
		$this->mapper->expects($this->once())->method('update');

		// versionService is not wired in setUp (it is an optional dependency), so
		// the snapshot branch would be dead here without an explicit instance.
		$versionService = $this->createPartialMock(SecretVersionService::class, ['snapshot']);
		$versionService->expects($this->never())->method('snapshot');
		$service = $this->serviceWithVersions($versionService);

		$secret = $service->update(
			id: 'sec-placeholder',
			data: ['key' => 'CIPHERTEXT', 'url' => 'https://example.test'],
			userId: 'alice',
		);

		$this->assertSame('CIPHERTEXT', $secret->getKey());
	}//end testFillingAPlaceholderDoesNotSnapshotItsEmptyState()

	/**
	 * Updating a secret that HELD a value still snapshots it.
	 *
	 * The skip above must be narrow: losing version history on a real credential
	 * change would be a worse bug than the one it fixes.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function testUpdatingAFilledSecretStillSnapshots(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);

		$filled = new Secret();
		$filled->setId('sec-filled');
		$filled->setName('GitHub');
		$filled->setKey('OLD-CIPHERTEXT');
		$filled->setOwnerType('user');
		$filled->setOwnerId('alice');
		$filled->setEncryptionSuiteId('suite-1');
		$this->mapper->method('findById')->willReturn($filled);
		$this->mapper->method('update')->willReturnArgument(0);

		$versionService = $this->createPartialMock(SecretVersionService::class, ['snapshot']);
		$versionService->expects($this->once())->method('snapshot');
		$service = $this->serviceWithVersions($versionService);

		$updated = $service->update(
			id: 'sec-filled',
			data: ['key' => 'NEW-CIPHERTEXT'],
			userId: 'alice',
		);

		$this->assertSame('NEW-CIPHERTEXT', $updated->getKey());
	}//end testUpdatingAFilledSecretStillSnapshots()

	/**
	 * A SecretService with the version-history dependency wired.
	 *
	 * @param SecretVersionService $versionService The snapshot recorder
	 *
	 * @return SecretService
	 */
	private function serviceWithVersions(SecretVersionService $versionService): SecretService {
		return new SecretService(
			mapper: $this->mapper,
			typeService: $this->typeService,
			suiteMapper: $this->suiteMapper,
			migrationService: $this->migrationService,
			linkShareService: $this->linkShareService,
			logger: $this->createStub(LoggerInterface::class),
			db: $this->createStub(\OCP\IDBConnection::class),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
			shareSaveRequired: $this->createStub(ShareSaveRequiredGuard::class),
			versionService: $versionService,
		);
	}//end serviceWithVersions()

	public function testCreateBlockedWhenNoActiveSuite(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->suiteMapper->method('findActiveByOwner')->willThrowException(new DoesNotExistException('none'));

		$this->expectException(SuiteBlockedException::class);
		$this->service->create(data: ['name' => 'X', 'key' => 'C'], userId: 'alice');
	}//end testCreateBlockedWhenNoActiveSuite()

	/**
	 * Create is rejected with a write lock.
	 *
	 * @return void
	 */
	public function testCreateRejectedDuringWriteLock(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(true);

		$this->expectException(WriteLockedException::class);
		$this->service->create(data: ['name' => 'X', 'key' => 'C'], userId: 'alice');
	}//end testCreateRejectedDuringWriteLock()

	/**
	 * Reading another user's secret is forbidden.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/emergency-access/spec.md#scenario-contact-without-a-granted-request-cannot-read-another-owners-secrets
	 */
	public function testGetForeignSecretForbidden(): void {
		$this->mapper->method('findById')->willReturn($this->makeSecret(ownerId: 'bob'));

		$this->expectException(ForbiddenException::class);
		$this->service->get(id: 's-1', userId: 'alice');
	}//end testGetForeignSecretForbidden()

	/**
	 * A link preview reads an owned secret without an audit entry or a use mark.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function testFindReadableReturnsAnOwnedSecretWithoutAuditOrUseMark(): void {
		$this->mapper->method('findById')->willReturn($this->makeSecret());
		$this->mapper->expects($this->never())->method('markUsed');
		$audit = $this->createMock(\OCA\Keepiq\Service\AuditService::class);
		$audit->expects($this->never())->method('record');
		$dispatcher = $this->createMock(\OCP\EventDispatcher\IEventDispatcher::class);
		$dispatcher->expects($this->never())->method($this->anything());
		$service = $this->serviceWithAudit(audit: $audit, dispatcher: $dispatcher);

		$secret = $service->findReadable(id: 's-1', userId: 'alice');

		$this->assertSame('s-1', $secret->getId());
	}//end testFindReadableReturnsAnOwnedSecretWithoutAuditOrUseMark()

	/**
	 * A link preview of another user's secret is refused.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function testFindReadableRefusesAForeignSecret(): void {
		$this->mapper->method('findById')->willReturn($this->makeSecret(ownerId: 'bob'));

		$this->expectException(ForbiddenException::class);
		$this->service->findReadable(id: 's-1', userId: 'alice');
	}//end testFindReadableRefusesAForeignSecret()

	/**
	 * A link preview of a copy whose access ended answers as a missing secret.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function testFindReadableTreatsAnEndedCopyAsMissing(): void {
		$secret = $this->makeSecret();
		$secret->setAccessExpiresAt(new \DateTime('-1 hour'));
		$this->mapper->method('findById')->willReturn($secret);

		$this->expectException(NotFoundException::class);
		$this->service->findReadable(id: 's-1', userId: 'alice');
	}//end testFindReadableTreatsAnEndedCopyAsMissing()

	/**
	 * The service with an audit recorder and an event dispatcher wired.
	 *
	 * @param \OCA\Keepiq\Service\AuditService        $audit      The audit recorder
	 * @param \OCP\EventDispatcher\IEventDispatcher $dispatcher The event bus
	 *
	 * @return SecretService
	 */
	private function serviceWithAudit(\OCA\Keepiq\Service\AuditService $audit, \OCP\EventDispatcher\IEventDispatcher $dispatcher): SecretService {
		return new SecretService(
			mapper: $this->mapper,
			typeService: $this->typeService,
			suiteMapper: $this->suiteMapper,
			migrationService: $this->migrationService,
			linkShareService: $this->linkShareService,
			logger: $this->createStub(LoggerInterface::class),
			db: $this->createStub(\OCP\IDBConnection::class),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
			shareSaveRequired: $this->createStub(ShareSaveRequiredGuard::class),
			folderOwnership: $this->folderOwnership,
			deleteCascade: $this->createStub(SecretDeleteCascade::class),
			eventDispatcher: $dispatcher,
			auditService: $audit,
		);
	}//end serviceWithAudit()

	/**
	 * Reading a missing secret throws NotFound.
	 *
	 * @return void
	 */
	public function testGetMissingSecret(): void {
		$this->mapper->method('findById')->willThrowException(new DoesNotExistException('nope'));

		$this->expectException(NotFoundException::class);
		$this->service->get(id: 'gone', userId: 'alice');
	}//end testGetMissingSecret()

	/**
	 * A secret with a revoked suite returns 403 (blocked) on read.
	 *
	 * @return void
	 */
	public function testGetRevokedSuiteBlocked(): void {
		$this->mapper->method('findById')->willReturn($this->makeSecret());
		$this->suiteMapper->method('findById')->willReturn($this->makeSuite(status: 'revoked'));

		$this->expectException(SuiteBlockedException::class);
		$this->service->get(id: 's-1', userId: 'alice');
	}//end testGetRevokedSuiteBlocked()

	/**
	 * A secret with an active suite reads normally.
	 *
	 * @return void
	 */
	public function testGetActiveSuiteReturnsSecret(): void {
		$this->mapper->method('findById')->willReturn($this->makeSecret());
		$this->suiteMapper->method('findById')->willReturn($this->makeSuite(status: 'active'));

		$secret = $this->service->get(id: 's-1', userId: 'alice');
		$this->assertSame('s-1', $secret->getId());
		// Returned in its stored, encrypted form: only the browser decrypts.
		$this->assertSame('CIPHERTEXT', $secret->getKey());
	}//end testGetActiveSuiteReturnsSecret()

	/**
	 * A secret whose suite was revoked reads again, every field as stored,
	 * once that suite is reinstated: no migration or user action in between.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#scenario-secret-accessible-after-reinstatement
	 */
	public function testASecretReadsAgainOnceItsSuiteIsReinstated(): void {
		$secret = $this->makeSecret();
		$secret->setLogin('LOGIN-CIPHERTEXT');
		$secret->setAdditionalFields('FIELDS-CIPHERTEXT');
		$this->mapper->method('findById')->willReturn($secret);
		$suite = $this->makeSuite(status: 'revoked');
		$suite->setRevokedAt(new \DateTime('-1 day'));
		$this->suiteMapper->method('findById')->willReturn($suite);

		try {
			$this->service->get(id: 's-1', userId: 'alice');
			$blocked = false;
		} catch (SuiteBlockedException) {
			$blocked = true;
		}
		$this->assertTrue($blocked, 'a revoked suite blocks the read');

		// What EncryptionSuiteService::reinstateSuite writes.
		$suite->setStatus('active');
		$suite->setReinstatedAt(new \DateTime());
		$suite->setReinstatedBy('admin');

		$read = $this->service->get(id: 's-1', userId: 'alice');
		$this->assertSame('CIPHERTEXT', $read->getKey());
		$this->assertSame('LOGIN-CIPHERTEXT', $read->getLogin());
		$this->assertSame('FIELDS-CIPHERTEXT', $read->getAdditionalFields());
		$this->assertSame('suite-1', $read->getEncryptionSuiteId());
	}//end testASecretReadsAgainOnceItsSuiteIsReinstated()

	/**
	 * List includes blocked secrets with metadata only (no ciphertext).
	 *
	 * @return void
	 */
	public function testListBlockedSecretOmitsCiphertext(): void {
		$this->mapper->method('findByOwner')->willReturn([$this->makeSecret()]);
		$this->mapper->method('countByOwner')->willReturn(1);
		$this->suiteMapper->method('findById')->willReturn($this->makeSuite(status: 'revoked'));

		$result = $this->service->list(userId: 'alice', query: new SecretListQuery(window: new SecretListWindow(sort: 'name', page: 1, limit: 50)));

		$item = $result['items'][0];
		$this->assertTrue($item['blocked']);
		$this->assertArrayNotHasKey('key', $item);
		$this->assertArrayNotHasKey('totp', $item);
		$this->assertArrayNotHasKey('passkeys', $item);
		$this->assertArrayHasKey('blockedReason', $item);
		$this->assertSame('GitHub', $item['name']);
	}//end testListBlockedSecretOmitsCiphertext()

	/**
	 * List returns the full encrypted blob for an active suite.
	 *
	 * @return void
	 */
	public function testListActiveSecretIncludesCiphertext(): void {
		$secret = $this->makeSecret();
		$secret->setTotp('TOTP-CIPHERTEXT');
		$secret->setPasskeys('PASSKEYS-CIPHERTEXT');
		$this->mapper->method('findByOwner')->willReturn([$secret]);
		$this->mapper->method('countByOwner')->willReturn(1);
		$this->suiteMapper->method('findById')->willReturn($this->makeSuite(status: 'active'));

		$result = $this->service->list(userId: 'alice', query: new SecretListQuery(window: new SecretListWindow(sort: 'name', page: 1, limit: 50)));

		$item = $result['items'][0];
		$this->assertFalse($item['blocked']);
		$this->assertSame('CIPHERTEXT', $item['key']);
		$this->assertSame('TOTP-CIPHERTEXT', $item['totp']);
		$this->assertSame('PASSKEYS-CIPHERTEXT', $item['passkeys']);
	}//end testListActiveSecretIncludesCiphertext()

	/**
	 * Update is rejected during a write lock.
	 *
	 * @return void
	 */
	public function testUpdateRejectedDuringWriteLock(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(true);

		$this->expectException(WriteLockedException::class);
		$this->service->update(id: 's-1', data: ['name' => 'New'], userId: 'alice');
	}//end testUpdateRejectedDuringWriteLock()

	/**
	 * Create stamps keyUpdatedAt — ciphertext age starts at creation.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-password-age-tracking
	 */
	public function testCreateStampsKeyUpdatedAt(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->suiteMapper->method('findActiveByOwner')->willReturn($this->makeSuite());
		$this->typeService->method('resolveTypeForSecret')->willReturn('login-id');
		$this->mapper->expects($this->once())->method('insert');

		$secret = $this->service->create(
			data: ['name' => 'GitHub', 'key' => 'CIPHERTEXT'],
			userId: 'alice',
		);

		$this->assertNotNull($secret->getKeyUpdatedAt());
	}//end testCreateStampsKeyUpdatedAt()

	/**
	 * Updating the encrypted key blob stamps a fresh keyUpdatedAt.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-password-age-tracking
	 */
	public function testUpdateChangedKeyStampsKeyUpdatedAt(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->typeService->method('resolveTypeForSecret')->willReturn('login-id');
		$old = $this->makeSecret();
		$old->setKey('OLD-CIPHERTEXT');
		$old->setKeyUpdatedAt(new \DateTime('2020-01-01T00:00:00+00:00'));
		$this->mapper->method('findById')->willReturn($old);
		$this->mapper->expects($this->once())->method('update');

		$secret = $this->service->update(
			id: 's-1',
			data: ['key' => 'NEW-CIPHERTEXT'],
			userId: 'alice',
		);

		$this->assertSame('NEW-CIPHERTEXT', $secret->getKey());
		$this->assertGreaterThan(
			(new \DateTime('2021-01-01T00:00:00+00:00'))->getTimestamp(),
			$secret->getKeyUpdatedAt()->getTimestamp(),
			'A changed key blob must refresh keyUpdatedAt.'
		);
	}//end testUpdateChangedKeyStampsKeyUpdatedAt()

	/**
	 * A link share keeps the snapshot it was made from: updating the secret
	 * never reaches the link share service, so a link serves the old value
	 * until it is revoked and made again.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/link-sharing/spec.md#requirement-snapshot-staleness-by-design
	 */
	public function testUpdatingASecretLeavesItsLinkSharesAlone(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->typeService->method('resolveTypeForSecret')->willReturn('login-id');
		$old = $this->makeSecret();
		$old->setKey('OLD-CIPHERTEXT');
		$this->mapper->method('findById')->willReturn($old);
		$this->mapper->expects($this->once())->method('update');
		$this->linkShareService->expects($this->never())->method($this->anything());

		$secret = $this->service->update(id: 's-1', data: ['key' => 'NEW-CIPHERTEXT'], userId: 'alice');

		$this->assertSame('NEW-CIPHERTEXT', $secret->getKey());
	}//end testUpdatingASecretLeavesItsLinkSharesAlone()

	/**
	 * Replacing the value clears the possibly-compromised warning.
	 *
	 * The warning asks the user to replace the exposed value at its source.
	 * Doing so is the one thing that answers it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
	 */
	public function testReplacingTheValueClearsPossiblyCompromised(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->typeService->method('resolveTypeForSecret')->willReturn('login-id');
		$old = $this->makeSecret();
		$old->setKey('OLD-CIPHERTEXT');
		$old->setPossiblyCompromisedAt(new \DateTime('2026-01-01T00:00:00+00:00'));
		$this->mapper->method('findById')->willReturn($old);
		$this->mapper->expects($this->once())->method('update');

		$secret = $this->service->update(
			id: 's-1',
			data: ['key' => 'REPLACED-CIPHERTEXT'],
			userId: 'alice',
		);

		$this->assertNull($secret->getPossiblyCompromisedAt());
	}//end testReplacingTheValueClearsPossiblyCompromised()

	/**
	 * A metadata edit MUST leave the possibly-compromised warning standing.
	 *
	 * Renaming a secret does nothing about the exposed value, so clearing the
	 * warning here would quietly tell the user they were safe when they are not.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
	 */
	public function testMetadataEditPreservesPossiblyCompromised(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->typeService->method('resolveTypeForSecret')->willReturn('login-id');
		$stamp = new \DateTime('2026-01-01T00:00:00+00:00');
		$old = $this->makeSecret();
		$old->setPossiblyCompromisedAt($stamp);
		$this->mapper->method('findById')->willReturn($old);
		$this->mapper->expects($this->once())->method('update');

		$secret = $this->service->update(
			id: 's-1',
			data: ['name' => 'Renamed', 'url' => 'https://new.example', 'folderId' => 'folder-2'],
			userId: 'alice',
		);

		$this->assertSame($stamp->getTimestamp(), $secret->getPossiblyCompromisedAt()->getTimestamp());
	}//end testMetadataEditPreservesPossiblyCompromised()

	/**
	 * Re-sending the SAME key alongside a rename MUST leave the warning set.
	 *
	 * A client that echoes the whole record back on every save would otherwise
	 * clear the warning without the value ever having changed.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
	 */
	public function testUnchangedKeyPreservesPossiblyCompromised(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->typeService->method('resolveTypeForSecret')->willReturn('login-id');
		$stamp = new \DateTime('2026-01-01T00:00:00+00:00');
		$old = $this->makeSecret();
		$old->setKey('SAME-CIPHERTEXT');
		$old->setPossiblyCompromisedAt($stamp);
		$this->mapper->method('findById')->willReturn($old);
		$this->mapper->expects($this->once())->method('update');

		$secret = $this->service->update(
			id: 's-1',
			data: ['name' => 'Renamed', 'key' => 'SAME-CIPHERTEXT'],
			userId: 'alice',
		);

		$this->assertSame($stamp->getTimestamp(), $secret->getPossiblyCompromisedAt()->getTimestamp());
	}//end testUnchangedKeyPreservesPossiblyCompromised()

	/**
	 * A flagged login whose TOTP seed or passkeys were exposed with its password
	 * keeps the warning when only the password changes.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
	 */
	public function testAKeyOnlyChangeKeepsTheWarningWhileTotpOrPasskeysStayExposed(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$stamp = new \DateTime('2026-01-01T00:00:00+00:00');
		$rows = [];
		foreach (['setTotp', 'setPasskeys'] as $setter) {
			$old = $this->makeSecret(id: $setter);
			$old->setKey('OLD-CIPHERTEXT');
			$old->$setter('EXPOSED-CIPHERTEXT');
			$old->setPossiblyCompromisedAt(clone $stamp);
			$rows[$setter] = $old;
		}

		$this->mapper->method('findById')->willReturnCallback(static fn (string $id): Secret => $rows[$id]);

		foreach (array_keys($rows) as $id) {
			$secret = $this->service->update(id: $id, data: ['key' => 'REPLACED-CIPHERTEXT'], userId: 'alice');
			$this->assertNotNull($secret->getPossiblyCompromisedAt(), $id);
		}
	}//end testAKeyOnlyChangeKeepsTheWarningWhileTotpOrPasskeysStayExposed()

	/**
	 * The warning clears once no credential is left exposed, whether the
	 * credentials are replaced in one save or one after the other, and a
	 * cleared TOTP counts as replaced.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
	 */
	public function testTheWarningClearsOnceNoCredentialIsLeftExposed(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$flagged = new \DateTime('2026-01-01T00:00:00+00:00');
		$after = new \DateTime('2026-01-02T00:00:00+00:00');
		$cases = [
			// Both in one save.
			'together' => [['key' => 'NEW-KEY', 'totp' => 'NEW-TOTP'], null, null],
			// The password went first; the seed now.
			'key first' => [['totp' => 'NEW-TOTP'], $after, null],
			// The seed went first; the password now.
			'totp first' => [['key' => 'NEW-KEY'], null, $after],
			// The seed is removed rather than replaced.
			'totp cleared' => [['key' => 'NEW-KEY', 'totp' => ''], null, null],
		];
		$rows = [];
		foreach ($cases as $id => [, $keyChangedAt, $totpChangedAt]) {
			$old = $this->makeSecret(id: $id);
			$old->setKey('OLD-KEY');
			$old->setTotp('OLD-TOTP');
			$old->setKeyUpdatedAt($keyChangedAt ?? new \DateTime('2025-12-01T00:00:00+00:00'));
			$old->setTotpUpdatedAt($totpChangedAt);
			$old->setPossiblyCompromisedAt(clone $flagged);
			$rows[$id] = $old;
		}

		$this->mapper->method('findById')->willReturnCallback(static fn (string $id): Secret => $rows[$id]);

		foreach ($cases as $id => [$data]) {
			$this->assertNull($this->service->update(id: $id, data: $data, userId: 'alice')->getPossiblyCompromisedAt(), $id);
		}
	}//end testTheWarningClearsOnceNoCredentialIsLeftExposed()

	/**
	 * A share-save restore writes the version's credentials back: old values
	 * that replace nothing and have no change time. The flagged secret keeps
	 * its warning through the restore and through a following TOTP-only
	 * change, as the key and passkeys stay exposed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
	 */
	public function testARestoreReplacesNoExposedTotpOrPasskeys(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$exposedSince = new \DateTime('2026-09-01T00:00:00+00:00');
		$head = $this->makeSecret();
		$head->setKey('CURRENT-KEY');
		$head->setTotp('CURRENT-TOTP');
		$head->setPasskeys('CURRENT-PASSKEYS');
		$head->setKeyUpdatedAt(clone $exposedSince);
		$head->setTotpUpdatedAt(clone $exposedSince);
		$head->setPasskeysUpdatedAt(clone $exposedSince);
		$head->setPossiblyCompromisedAt(new \DateTime('2026-10-01T00:00:00+00:00'));
		$this->mapper->method('findById')->willReturnCallback(
			static function () use (&$head): Secret {
				return clone $head;
			}
		);
		$this->mapper->method('advanceVersion')->willReturn(1);

		$restored = $this->service->updateEdit(id: 's-1', edit: new SecretEdit(data: ['key' => 'VERSION-KEY', 'totp' => 'VERSION-TOTP', 'passkeys' => 'VERSION-PASSKEYS'], userId: 'alice', restoring: true));
		$this->assertNotNull($restored->getPossiblyCompromisedAt());
		$this->assertNull($restored->getKeyUpdatedAt());
		$this->assertNull($restored->getTotpUpdatedAt());
		$this->assertNull($restored->getPasskeysUpdatedAt());

		$head = $restored;
		$secret = $this->service->update(id: 's-1', data: ['totp' => 'NEW-TOTP'], userId: 'alice');
		$this->assertNotNull($secret->getPossiblyCompromisedAt());
	}//end testARestoreReplacesNoExposedTotpOrPasskeys()

	/**
	 * A share-save restore of a version from before the compromise keeps the warning
	 * on a head whose TOTP was rotated after it was raised: the restored TOTP and key
	 * are the exposed ones and take no change time from the head.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
	 */
	public function testARestoreOfAPreCompromiseVersionKeepsTheWarning(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$head = $this->makeSecret();
		$head->setKey('CURRENT-KEY');
		$head->setTotp('CURRENT-TOTP');
		$head->setKeyUpdatedAt(new \DateTime('2026-09-01T00:00:00+00:00'));
		$head->setTotpUpdatedAt(new \DateTime('2026-10-05T00:00:00+00:00'));
		$head->setPossiblyCompromisedAt(new \DateTime('2026-10-01T00:00:00+00:00'));
		$this->mapper->method('findById')->willReturn($head);
		$this->mapper->method('advanceVersion')->willReturn(1);

		$restored = $this->service->updateEdit(id: 's-1', edit: new SecretEdit(data: ['key' => 'PRE-FLAG-KEY', 'totp' => 'PRE-FLAG-TOTP'], userId: 'alice', restoring: true));

		$this->assertNotNull($restored->getPossiblyCompromisedAt());
		$this->assertNull($restored->getKeyUpdatedAt());
		$this->assertNull($restored->getTotpUpdatedAt());
	}//end testARestoreOfAPreCompromiseVersionKeepsTheWarning()

	/**
	 * A share-save restore on a row whose warning is cleared but whose `suite_compromise` flag is still open writes
	 * the old key back with no change time, so it cannot prove that flag.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
	 */
	public function testARestoreUnderAnOpenCompromiseFlagLeavesTheKeyNoAge(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$head = $this->makeSecret();
		$head->setKey('CURRENT-KEY');
		$head->setKeyUpdatedAt(new \DateTime('2026-10-05T00:00:00+00:00'));
		$this->mapper->method('findById')->willReturn($head);
		$this->mapper->method('advanceVersion')->willReturn(1);
		$versionService = $this->createPartialMock(SecretVersionService::class, ['snapshot', 'compromiseFlagOpen']);
		$versionService->method('compromiseFlagOpen')->willReturnMap([['s-1', true]]);

		$restored = $this->serviceWithVersions($versionService)->updateEdit(id: 's-1', edit: new SecretEdit(data: ['key' => 'PRE-FLAG-KEY'], userId: 'alice', restoring: true));

		$this->assertNull($restored->getKeyUpdatedAt());
		$this->assertFalse(
			(new CredentialFields())->provesRotation(
				secret: $restored,
				reason: 'suite_compromise',
				frozen: new \DateTime('2026-09-01T00:00:00+00:00')
			)
		);
	}//end testARestoreUnderAnOpenCompromiseFlagLeavesTheKeyNoAge()

	/**
	 * A share-save restore whose patch carries a TOTP other than the head's, one the
	 * version need not have held, gets no change time that could read as after the flag.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
	 */
	public function testARestoreWithAnotherTotpStampsNoChangeTime(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$head = $this->makeSecret();
		$head->setTotp('CURRENT-TOTP');
		$head->setTotpUpdatedAt(new \DateTime('2026-01-01T00:00:00+00:00'));
		$this->mapper->method('findById')->willReturn($head);
		$this->mapper->method('advanceVersion')->willReturn(1);

		$restored = $this->service->updateEdit(id: 's-1', edit: new SecretEdit(data: ['totp' => 'NEVER-HELD'], userId: 'alice', restoring: true));

		$this->assertSame('NEVER-HELD', $restored->getTotp());
		$this->assertNull($restored->getTotpUpdatedAt());
	}//end testARestoreWithAnotherTotpStampsNoChangeTime()

	/**
	 * A TOTP-only or passkeys-only change stamps that field's change time, which
	 * moves the credential change time a rotation proof reads; the key's age is
	 * left alone, so a password rotation policy still sees the old password.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rotation-expiry-policies/spec.md
	 */
	public function testATotpOrPasskeysChangeStampsItsOwnChangeTime(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$keyAge = new \DateTime('2026-01-01T00:00:00+00:00');
		$old = $this->makeSecret();
		$old->setKeyUpdatedAt(clone $keyAge);
		$this->mapper->method('findById')->willReturn($old);

		$secret = $this->service->update(id: 's-1', data: ['totp' => 'NEW-TOTP', 'passkeys' => ''], userId: 'alice');

		$this->assertSame($keyAge->getTimestamp(), $secret->getKeyUpdatedAt()->getTimestamp());
		$this->assertNotNull($secret->getTotpUpdatedAt());
		$this->assertNull($secret->getPasskeysUpdatedAt(), 'an unchanged (still empty) field is not stamped');
		$this->assertGreaterThan($keyAge, (new CredentialFields())->lastChangedAt(secret: $secret));
	}//end testATotpOrPasskeysChangeStampsItsOwnChangeTime()

	/**
	 * Renaming a secret (or any non-key edit) MUST NOT reset keyUpdatedAt.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-password-age-tracking
	 */
	public function testRenameDoesNotResetKeyUpdatedAt(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->typeService->method('resolveTypeForSecret')->willReturn('login-id');
		$stamp = new \DateTime('2020-01-01T00:00:00+00:00');
		$old = $this->makeSecret();
		$old->setKeyUpdatedAt($stamp);
		$this->mapper->method('findById')->willReturn($old);
		$this->mapper->expects($this->once())->method('update');

		$secret = $this->service->update(
			id: 's-1',
			data: ['name' => 'Renamed', 'url' => 'https://new.example'],
			userId: 'alice',
		);

		$this->assertSame(
			$stamp->getTimestamp(),
			$secret->getKeyUpdatedAt()->getTimestamp(),
			'A rename must not touch ciphertext age.'
		);
	}//end testRenameDoesNotResetKeyUpdatedAt()

	/**
	 * Re-submitting the identical key ciphertext MUST NOT reset keyUpdatedAt.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-password-age-tracking
	 */
	public function testUnchangedKeyDoesNotResetKeyUpdatedAt(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->typeService->method('resolveTypeForSecret')->willReturn('login-id');
		$stamp = new \DateTime('2020-01-01T00:00:00+00:00');
		$old = $this->makeSecret();
		$old->setKey('CIPHERTEXT');
		$old->setKeyUpdatedAt($stamp);
		$this->mapper->method('findById')->willReturn($old);
		$this->mapper->expects($this->once())->method('update');

		$secret = $this->service->update(
			id: 's-1',
			data: ['key' => 'CIPHERTEXT'],
			userId: 'alice',
		);

		$this->assertSame(
			$stamp->getTimestamp(),
			$secret->getKeyUpdatedAt()->getTimestamp(),
			'A no-op key re-submit must not un-stale the credential.'
		);
	}//end testUnchangedKeyDoesNotResetKeyUpdatedAt()

	/**
	 * Delete cascades to link shares and removes the secret.
	 *
	 * @return void
	 */
	public function testDeleteCascadesToLinkShares(): void {
		$this->mapper->method('findById')->willReturn($this->makeSecret());
		$this->linkShareService->expects($this->once())->method('deleteBySecretId')->with('s-1');
		$this->mapper->expects($this->once())->method('delete');

		$this->service->delete(id: 's-1', userId: 'alice');
	}//end testDeleteCascadesToLinkShares()

	/**
	 * Delete cascades to GroupShares and SecretDelegations when the
	 * optional mappers are wired (W29 §10.1).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/implement-user-sharing/tasks.md#task-10.1
	 */
	public function testDeleteCascadesToGroupSharesAndDelegations(): void {
		$groupShareMapper = $this->createMock(\OCA\Keepiq\Db\GroupShareMapper::class);
		$delegationMapper = $this->createMock(\OCA\Keepiq\Db\SecretDelegationMapper::class);
		$logger = $this->createStub(LoggerInterface::class);

		$service = new SecretService(
			mapper: $this->mapper,
			typeService: $this->typeService,
			suiteMapper: $this->suiteMapper,
			migrationService: $this->migrationService,
			linkShareService: $this->linkShareService,
			logger: $logger,
			db: $this->createStub(\OCP\IDBConnection::class),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
			shareSaveRequired: $this->createStub(ShareSaveRequiredGuard::class),
			secretRequestService: null,
			shareService: null,
			groupShareMapper: $groupShareMapper,
			secretDelegationMapper: $delegationMapper,
			deleteCascade: $this->createStub(SecretDeleteCascade::class),
		);

		$this->mapper->method('findById')->willReturn($this->makeSecret());
		$this->linkShareService->expects($this->once())->method('deleteBySecretId')->with('s-1');
		$groupShareMapper->expects($this->once())->method('deleteBySecret')->with('s-1');
		$delegationMapper->expects($this->once())->method('deleteBySecret')->with('s-1');
		$this->mapper->expects($this->once())->method('delete');

		$service->delete(id: 's-1', userId: 'alice');
	}//end testDeleteCascadesToGroupSharesAndDelegations()

	/**
	 * Fuzzy search matches an exact substring.
	 *
	 * @return void
	 */
	public function testFuzzyExactSubstring(): void {
		$this->mapper->method('searchByNameOrUrl')->willReturn([$this->makeSecret()]);
		$this->mapper->method('countByOwner')->willReturn(1);
		$this->mapper->method('findByOwner')->willReturn([$this->makeSecret()]);

		$matched = $this->service->fuzzyMatch(userId: 'alice', term: 'GitHub');
		$this->assertCount(1, $matched);
	}//end testFuzzyExactSubstring()

	/**
	 * Fuzzy search tolerates a one-character typo.
	 *
	 * @return void
	 */
	public function testFuzzyTypoDistanceOne(): void {
		// SQL pre-filter misses the typo; the Levenshtein pass must catch it.
		$this->mapper->method('searchByNameOrUrl')->willReturn([]);
		$this->mapper->method('countByOwner')->willReturn(1);
		$this->mapper->method('findByOwner')->willReturn([$this->makeSecret()]);

		$matched = $this->service->fuzzyMatch(userId: 'alice', term: 'Githb');
		$this->assertCount(1, $matched);
	}//end testFuzzyTypoDistanceOne()

	/**
	 * Fuzzy search returns nothing for an unrelated query.
	 *
	 * @return void
	 */
	public function testFuzzyNoMatch(): void {
		$this->mapper->method('searchByNameOrUrl')->willReturn([]);
		$this->mapper->method('countByOwner')->willReturn(1);
		$this->mapper->method('findByOwner')->willReturn([$this->makeSecret()]);

		$matched = $this->service->fuzzyMatch(userId: 'alice', term: 'xyzzyplugh');
		$this->assertCount(0, $matched);
	}//end testFuzzyNoMatch()

	/**
	 * The fuzzy scan is bounded: it MUST NOT ask the mapper for the user's
	 * entire vault in one call, and it MUST stop at the candidate ceiling
	 * even when the vault appears effectively inexhaustible. Regression guard
	 * for the unbounded `findByOwner($total)` bug this change fixes.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/bound-fuzzy-secret-search/tasks.md#task-2.1
	 */
	public function testFuzzyScanIsBoundedByCandidateCeiling(): void {
		$this->mapper->method('searchByNameOrUrl')->willReturn([]);

		// The mapper would happily return a full page forever; the service
		// must stop itself at FUZZY_SCAN_MAX_CANDIDATES.
		$requestedLimits = [];
		$fullPage = array_map(
			fn (int $i): Secret => $this->makeSecret(id: 'row-' . $i),
			range(1, SecretService::FUZZY_SCAN_PAGE_SIZE)
		);

		$this->mapper->method('findByOwner')->willReturnCallback(
			function (...$args) use (&$requestedLimits, $fullPage): array {
				// Signature: the filter, then the window (sort, direction, limit, offset).
				$requestedLimits[] = $args[1]->limit;
				return $fullPage;
			}
		);
		// countByOwner must NOT be used to drive an unbounded load anymore.
		$this->mapper->method('countByOwner')->willReturn(1000000);

		$this->service->fuzzyMatch(userId: 'alice', term: 'zzzznomatch');

		// Every page request used the fixed page size, never a full-vault limit.
		$this->assertNotEmpty($requestedLimits);
		foreach ($requestedLimits as $limit) {
			$this->assertSame(SecretService::FUZZY_SCAN_PAGE_SIZE, $limit);
		}

		// Total rows scanned never exceeds the candidate ceiling.
		$pagesScanned = count($requestedLimits);
		$this->assertLessThanOrEqual(
			SecretService::FUZZY_SCAN_MAX_CANDIDATES,
			($pagesScanned * SecretService::FUZZY_SCAN_PAGE_SIZE)
		);
	}//end testFuzzyScanIsBoundedByCandidateCeiling()

	/**
	 * A term that only matches on a row past the first scanned page is still
	 * found within the candidate ceiling (bounded, but not broken).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/bound-fuzzy-secret-search/tasks.md#task-2.2
	 */
	public function testFuzzyFindsMatchOnLaterPage(): void {
		$this->mapper->method('searchByNameOrUrl')->willReturn([]);
		$this->mapper->method('countByOwner')->willReturn(SecretService::FUZZY_SCAN_PAGE_SIZE + 1);

		// First page: 200 non-matching rows. Second page: the matching row.
		$filler = array_map(
			fn (int $i): Secret => $this->makeNamedSecret(id: 'filler-' . $i, name: 'Unrelated' . $i),
			range(1, SecretService::FUZZY_SCAN_PAGE_SIZE)
		);
		$target = $this->makeNamedSecret(id: 'target', name: 'GitHub');

		$this->mapper->method('findByOwner')->willReturnCallback(
			function (...$args) use ($filler, $target): array {
				$offset = $args[1]->offset;
				if ($offset === 0) {
					return $filler;
				}

				if ($offset === SecretService::FUZZY_SCAN_PAGE_SIZE) {
					return [$target];
				}

				return [];
			}
		);

		$matched = $this->service->fuzzyMatch(userId: 'alice', term: 'Githb');

		$ids = array_map(static fn (Secret $s): string => $s->getId(), $matched);
		$this->assertContains('target', $ids);
	}//end testFuzzyFindsMatchOnLaterPage()

	/**
	 * An empty search term returns an empty result set.
	 *
	 * @return void
	 */
	public function testSearchEmptyTerm(): void {
		$result = $this->service->search(userId: 'alice', term: '   ', query: new SecretListQuery(window: new SecretListWindow(page: 1, limit: 50)));
		$this->assertSame(0, $result['total']);
		$this->assertSame([], $result['items']);
	}//end testSearchEmptyTerm()

	/**
	 * A search with a non-positive limit pages with the default limit, and an
	 * empty scan page ends the Levenshtein stage at once.
	 *
	 * @return void
	 */
	public function testSearchClampsTheLimitAndStopsOnAnEmptyPage(): void {
		$this->mapper->method('searchByNameOrUrl')->willReturn([$this->makeSecret()]);
		$this->mapper->expects($this->once())->method('findByOwner')->willReturn([]);
		$this->suiteMapper->method('findById')->willReturn($this->makeSuite());

		$result = $this->service->search(userId: 'alice', term: ' GitHub ', query: new SecretListQuery(window: new SecretListWindow(page: 0, limit: 0)));

		$this->assertSame(1, $result['total']);
		$this->assertSame(1, $result['page']);
		$this->assertSame(50, $result['limit']);
		$this->assertSame('s-1', $result['items'][0]['id']);
		$this->assertSame([], $result['items'][0]['tags']);
	}//end testSearchClampsTheLimitAndStopsOnAnEmptyPage()

	/**
	 * The scan stops once the requested window is filled twice over, and the
	 * page returned is sliced from the matches.
	 *
	 * @return void
	 */
	public function testSearchStopsScanningOnceTheWindowIsFilledWithMargin(): void {
		$this->mapper->method('searchByNameOrUrl')->willReturn([]);
		$this->mapper->expects($this->once())->method('findByOwner')->willReturn([
			$this->makeNamedSecret(id: 'a', name: 'GitHub'),
			$this->makeNamedSecret(id: 'b', name: 'GitHub'),
			$this->makeNamedSecret(id: 'c', name: 'GitHub'),
			$this->makeNamedSecret(id: 'd', name: 'GitHub'),
		]);
		$this->suiteMapper->method('findById')->willReturn($this->makeSuite());

		$result = $this->service->search(userId: 'alice', term: 'GitHub', query: new SecretListQuery(window: new SecretListWindow(page: 2, limit: 1)));

		$this->assertSame(4, $result['total']);
		$this->assertCount(1, $result['items']);
		$this->assertSame('b', $result['items'][0]['id']);
	}//end testSearchStopsScanningOnceTheWindowIsFilledWithMargin()

	/**
	 * A search under a list filter keeps only the hits the same filtered list
	 * would show (folder, type incl. Passkey, star, tag), counts only those,
	 * and scans to the ceiling instead of stopping at the window.
	 *
	 * @return void
	 */
	public function testSearchKeepsTheListFilters(): void {
		$this->mapper->method('searchByNameOrUrl')->willReturn([
			$this->makeNamedSecret(id: 'a', name: 'GitHub'),
			$this->makeNamedSecret(id: 'b', name: 'GitHub'),
			$this->makeNamedSecret(id: 'c', name: 'GitHub'),
		]);
		$this->mapper->method('countByOwner')
			->willReturnCallback(fn (mixed ...$args): mixed => array_slice($args, 0, 1) == [new SecretListFilter('user', 'alice', 'folder-1', 'type-passkey', 'live', true, 'work')] ? 2 : null);
		$this->mapper->method('findByOwner')->willReturnCallback(
			function (SecretListFilter $filter, SecretRowWindow $window): array {
				if ($filter->typeId === null) {
					// The fuzzy scan's unfiltered page.
					return [];
				}

				$this->assertEquals(new SecretListFilter('user', 'alice', 'folder-1', 'type-passkey', 'live', true, 'work'), $filter);
				$this->assertEquals(new SecretRowWindow(limit: 2), $window);
				return [$this->makeNamedSecret(id: 'b', name: 'GitHub'), $this->makeNamedSecret(id: 'x', name: 'Other')];
			}
		);
		$this->suiteMapper->method('findById')->willReturn($this->makeSuite());

		$result = $this->service->search(userId: 'alice', term: 'GitHub', query: new SecretListQuery(filters: new SecretListFilters(folderId: 'folder-1', typeId: 'type-passkey', favourite: true, tag: ' Work '), window: new SecretListWindow(page: 1, limit: 10)));

		$this->assertSame(1, $result['total']);
		$this->assertSame(['b'], array_column($result['items'], 'id'));
	}//end testSearchKeepsTheListFilters()

	/**
	 * A filter nothing in the vault satisfies leaves no hits.
	 *
	 * @return void
	 */
	public function testSearchUnderAnEmptyFilterFindsNothing(): void {
		$this->mapper->method('searchByNameOrUrl')->willReturn([$this->makeNamedSecret(id: 'a', name: 'GitHub')]);
		$this->mapper->method('findByOwner')->willReturn([]);
		$this->mapper->method('countByOwner')->willReturn(0);

		$result = $this->service->search(userId: 'alice', term: 'GitHub', query: new SecretListQuery(filters: new SecretListFilters(typeId: 'type-passkey'), window: new SecretListWindow(page: 1, limit: 10)));

		$this->assertSame(0, $result['total']);
		$this->assertSame([], $result['items']);
	}//end testSearchUnderAnEmptyFilterFindsNothing()

	/**
	 * The star filter alone is a list filter too: only starred hits are kept.
	 *
	 * @return void
	 */
	public function testSearchUnderOnlyTheStarFilterKeepsOnlyStarredHits(): void {
		$this->mapper->method('searchByNameOrUrl')->willReturn([
			$this->makeNamedSecret(id: 'a', name: 'GitHub'),
			$this->makeNamedSecret(id: 'b', name: 'GitHub'),
		]);
		$this->mapper->method('countByOwner')->willReturn(1);
		$this->mapper->method('findByOwner')->willReturnCallback(
			function (SecretListFilter $filter): array {
				if ($filter->favourite !== true) {
					// The fuzzy scan's unfiltered page.
					return [];
				}

				return [$this->makeNamedSecret(id: 'b', name: 'GitHub')];
			}
		);
		$this->suiteMapper->method('findById')->willReturn($this->makeSuite());

		$result = $this->service->search(userId: 'alice', term: 'GitHub', query: new SecretListQuery(filters: new SecretListFilters(favourite: true), window: new SecretListWindow(page: 1, limit: 10)));

		$this->assertSame(1, $result['total']);
		$this->assertSame(['b'], array_column($result['items'], 'id'));
	}//end testSearchUnderOnlyTheStarFilterKeepsOnlyStarredHits()

	/**
	 * A typo matches a word of the url when the name does not match.
	 *
	 * @return void
	 */
	public function testFuzzyTypoMatchesAWordOfTheUrl(): void {
		$secret = $this->makeNamedSecret(id: 'u', name: 'Work');
		$secret->setUrl('https://gitlab.com');
		$this->mapper->method('searchByNameOrUrl')->willReturn([]);
		$this->mapper->method('countByOwner')->willReturn(1);
		$this->mapper->method('findByOwner')->willReturn([$secret]);

		$matched = $this->service->fuzzyMatch(userId: 'alice', term: 'gitlb');

		$this->assertSame(['u'], array_map(static fn (Secret $s): string => $s->getId(), $matched));
	}//end testFuzzyTypoMatchesAWordOfTheUrl()

	/**
	 * A typo matches a single word of a longer name, skipping the empty words
	 * that leading separators split off.
	 *
	 * @return void
	 */
	public function testFuzzyMatchesASingleWordOfTheName(): void {
		$this->mapper->method('searchByNameOrUrl')->willReturn([]);
		$this->mapper->method('findByOwner')->willReturn([$this->makeNamedSecret(id: 'w', name: '/ My GitHub account')]);

		$matched = $this->service->fuzzyMatch(userId: 'alice', term: 'Githb');

		$this->assertSame(['w'], array_map(static fn (Secret $s): string => $s->getId(), $matched));
	}//end testFuzzyMatchesASingleWordOfTheName()

	/**
	 * A listed secret whose suite row is gone is served blocked, without its
	 * ciphertext.
	 *
	 * @return void
	 */
	public function testListServesASecretWithAMissingSuiteBlocked(): void {
		$this->mapper->method('searchByNameOrUrl')->willReturn([$this->makeSecret()]);
		$this->mapper->method('findByOwner')->willReturn([]);
		$this->suiteMapper->method('findById')->willThrowException(new DoesNotExistException('gone'));

		$item = $this->service->search(userId: 'alice', term: 'GitHub', query: new SecretListQuery(window: new SecretListWindow(page: 1, limit: 10)))['items'][0];

		$this->assertTrue($item['blocked']);
		$this->assertSame('Encryption suite not found', $item['blockedReason']);
		$this->assertArrayNotHasKey('key', $item);
	}//end testListServesASecretWithAMissingSuiteBlocked()

	/**
	 * A secret that failed to migrate off a compromised suite says so instead
	 * of the generic suite reason.
	 *
	 * @return void
	 */
	public function testListExplainsAFailedCompromiseMigration(): void {
		$secret = $this->makeSecret();
		$secret->setMigrationError('decrypt failed');
		$this->mapper->method('searchByNameOrUrl')->willReturn([$secret]);
		$this->mapper->method('findByOwner')->willReturn([]);
		$this->suiteMapper->method('findById')->willReturn($this->makeSuite(status: 'compromised'));

		$item = $this->service->search(userId: 'alice', term: 'GitHub', query: new SecretListQuery(window: new SecretListWindow(page: 1, limit: 10)))['items'][0];

		$this->assertTrue($item['blocked']);
		$this->assertStringContainsString('did not migrate', $item['blockedReason']);
	}//end testListExplainsAFailedCompromiseMigration()

	/**
	 * createForApplication resolves the application's active suite and persists
	 * the row with owner_type=application.
	 *
	 * @return void
	 */
	public function testCreateForApplicationPersistsApplicationOwnedSecret(): void {
		$suite = $this->makeSuite(status: 'active', id: 'app-suite-1');
		$this->suiteMapper->expects($this->once())
			->method('findActiveByOwner')
			->with('application', 'app-1')
			->willReturn($suite);

		$this->typeService->method('resolveTypeForSecret')->willReturn('type-default');

		$captured = null;
		$this->mapper->expects($this->once())
			->method('insert')
			->willReturnCallback(
				static function (Secret $entity) use (&$captured) {
					$captured = $entity;
					return $entity;
				}
			);

		$result = $this->service->createForApplication(
			data: ['name' => 'PROD-DB', 'key' => 'cipher'],
			applicationId: 'app-1',
			writingUserId: 'alice',
		);

		$this->assertSame($captured, $result);
		$this->assertSame('application', $result->getOwnerType());
		$this->assertSame('app-1', $result->getOwnerId());
		$this->assertSame('app-suite-1', $result->getEncryptionSuiteId());
		$this->assertSame('PROD-DB', $result->getName());
	}//end testCreateForApplicationPersistsApplicationOwnedSecret()

	/**
	 * createForApplication blocks when the application has no active suite.
	 *
	 * @return void
	 *
	 */
	public function testCreateForApplicationRejectsMissingSuite(): void {
		$this->suiteMapper->expects($this->once())
			->method('findActiveByOwner')
			->willThrowException(new DoesNotExistException('no suite'));

		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(SuiteBlockedException::class);
		$this->expectExceptionMessage('No active EncryptionSuite for application app-1');

		$this->service->createForApplication(
			data: ['name' => 'X', 'key' => 'cipher'],
			applicationId: 'app-1',
			writingUserId: 'alice',
		);
	}//end testCreateForApplicationRejectsMissingSuite()

	/**
	 * An update based on an older version changes nothing and reports the
	 * current row; a matching base or no base updates as before
	 * (offline-edit-queue).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function testUpdateWithAStaleBaseChangesNothing(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$stored = $this->makeSecret();
		$stored->setName('Router');
		$stored->setUpdatedAt(new \DateTime('2026-10-02T10:00:00+00:00'));
		$this->mapper->method('findById')->willReturn($stored);
		$this->mapper->expects($this->never())->method('update');

		try {
			$this->service->update(
				id: 's-1',
				data: ['name' => 'Offline name', 'baseUpdatedAt' => '2026-10-01T09:00:00+00:00'],
				userId: 'alice',
			);
			$this->fail('A stale base must be refused');
		} catch (\OCA\Keepiq\Exception\StaleWriteException $e) {
			$this->assertSame($stored, $e->getCurrent());
		}

		$this->assertSame('Router', $stored->getName());
	}//end testUpdateWithAStaleBaseChangesNothing()

	/**
	 * A matching base (in any time zone) and an absent base both update.
	 *
	 * @return void
	 */
	public function testUpdateWithAMatchingOrAbsentBaseUpdates(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$stored = $this->makeSecret();
		$stored->setName('Router');
		$stored->setUpdatedAt(new \DateTime('2026-10-02T10:00:00+00:00'));
		$this->mapper->method('findById')->willReturn($stored);
		$this->mapper->expects($this->exactly(2))->method('update')->willReturnArgument(0);
		$locks = [];
		$this->mapper->expects($this->exactly(2))->method('advanceVersion')->willReturnCallback(
			static function (string $id, \DateTime $base, \DateTime $savedAt) use (&$locks): int {
				$locks[] = [$base->getTimestamp(), $savedAt->getTimestamp()];
				return 1;
			}
		);

		$this->service->update(
			id: 's-1',
			data: ['name' => 'Same base', 'baseUpdatedAt' => '2026-10-02T12:00:00+02:00'],
			userId: 'alice',
		);
		$this->assertSame('Same base', $stored->getName());

		$this->service->update(id: 's-1', data: ['name' => 'No base'], userId: 'alice');
		$this->assertSame('No base', $stored->getName());

		// Each update is locked against the version it read.
		$this->assertSame((new \DateTime('2026-10-02T10:00:00+00:00'))->getTimestamp(), $locks[0][0]);
		$this->assertSame($locks[0][1], $locks[1][0]);
	}//end testUpdateWithAMatchingOrAbsentBaseUpdates()

	/**
	 * The update with a base and the one without it.
	 *
	 * @return array<string,array{0:array<string,string>}>
	 */
	public static function baseOrNone(): array {
		return [
			'with a base'    => [['baseUpdatedAt' => '2026-10-02T10:00:00+00:00']],
			'without a base' => [[]],
		];
	}//end baseOrNone()

	/**
	 * A save that commits after the update's read but before its write moves
	 * the row: the compare-and-set finds it gone, and the update is refused
	 * and rolled back instead of overwriting the save, whether or not the
	 * client named a base.
	 *
	 * @param array<string,string> $base The client's base, if any
	 *
	 * @return void
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('baseOrNone')]
	public function testUpdateOverARowThatMovesAfterItsReadIsRefused(array $base): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$stored = $this->makeSecret();
		$stored->setName('Router');
		$stored->setUpdatedAt(new \DateTime('2026-10-02T10:00:00+00:00'));
		$this->mapper->method('findById')->willReturn($stored);
		$this->mapper->expects($this->once())->method('advanceVersion')->willReturn(0);
		$this->mapper->expects($this->never())->method('update');
		$versions = $this->createPartialMock(SecretVersionService::class, ['snapshot']);
		$versions->expects($this->never())->method('snapshot');
		$transaction = [];
		$db = $this->createStub(\OCP\IDBConnection::class);
		$db->method('beginTransaction')->willReturnCallback(static function () use (&$transaction): void {
			$transaction[] = 'begin';
		});
		$db->method('rollBack')->willReturnCallback(static function () use (&$transaction): void {
			$transaction[] = 'rollback';
		});
		$service = new SecretService(
			mapper: $this->mapper,
			typeService: $this->typeService,
			suiteMapper: $this->suiteMapper,
			migrationService: $this->migrationService,
			linkShareService: $this->linkShareService,
			logger: $this->createStub(LoggerInterface::class),
			versionService: $versions,
			db: $db,
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
			shareSaveRequired: $this->createStub(ShareSaveRequiredGuard::class),
		);

		try {
			$service->update(id: 's-1', data: ['key' => 'NEW-CIPHERTEXT'] + $base, userId: 'alice');
			$this->fail('A row that moved after the read must be refused');
		} catch (\OCA\Keepiq\Exception\StaleWriteException $e) {
			$this->assertSame('s-1', $e->getCurrent()->getId());
		}

		$this->assertSame(['begin', 'rollback'], $transaction);
	}//end testUpdateOverARowThatMovesAfterItsReadIsRefused()

	/**
	 * An update without a base still moves the row past its stored version,
	 * even within the same second, so an edit made on that version cannot
	 * pass the stale check afterwards.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function testUpdateWithoutABaseMovesTheRowPastItsStoredVersion(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$stored = $this->makeSecret();
		$version = (new \DateTime('+1 hour'))->getTimestamp();
		$stored->setUpdatedAt(new \DateTime('@'.$version));
		$this->mapper->method('findById')->willReturn($stored);
		$this->mapper->method('update')->willReturnArgument(0);
		$this->mapper->expects($this->once())->method('advanceVersion')
			->with('s-1', $this->anything(), $this->callback(static fn (\DateTime $at): bool => $at->getTimestamp() === $version + 1))
			->willReturn(1);

		$secret = $this->service->update(id: 's-1', data: ['name' => 'No base'], userId: 'alice');

		$this->assertSame($version + 1, $secret->getUpdatedAt()?->getTimestamp());
	}//end testUpdateWithoutABaseMovesTheRowPastItsStoredVersion()

	/**
	 * A share-save gives the row the version it already locked in, not "now".
	 *
	 * @return void
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
	 */
	public function testUpdateTakesTheVersionAShareSaveLockedIn(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->mapper->method('findById')->willReturn($this->makeSecret());
		$this->mapper->method('update')->willReturnArgument(0);
		$this->mapper->expects($this->never())->method('advanceVersion');
		$savedAt = new \DateTime('2030-01-01T00:00:01+00:00');

		$secret = $this->service->updateEdit(id: 's-1', edit: new SecretEdit(data: ['key' => 'NEW-CIPHERTEXT'], userId: 'alice', savedAt: $savedAt));

		$this->assertSame($savedAt->getTimestamp(), $secret->getUpdatedAt()?->getTimestamp());
	}//end testUpdateTakesTheVersionAShareSaveLockedIn()

	/**
	 * Setting an expiry moves the row off the version it read to one after
	 * it, even when the stored version sits ahead of now, so the version
	 * never goes back.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function testSetExpiryMovesTheRowPastItsStoredVersion(): void {
		$stored = $this->makeSecret();
		$version = (new \DateTime('+1 hour'))->getTimestamp();
		$stored->setUpdatedAt(new \DateTime('@'.$version));
		$this->mapper->method('findById')->willReturn($stored);
		$this->mapper->method('update')->willReturnArgument(0);
		$this->mapper->expects($this->once())->method('advanceVersion')
			->with(
				's-1',
				$this->callback(static fn (\DateTime $at): bool => $at->getTimestamp() === $version),
				$this->callback(static fn (\DateTime $at): bool => $at->getTimestamp() === $version + 1)
			)
			->willReturn(1);
		$expiry = new \DateTime('2027-01-01T00:00:00+00:00');

		$secret = $this->service->setExpiry(id: 's-1', expiresAt: $expiry, userId: 'alice');

		$this->assertSame($version + 1, $secret->getUpdatedAt()?->getTimestamp());
		$this->assertSame($expiry, $secret->getExpiresAt());
	}//end testSetExpiryMovesTheRowPastItsStoredVersion()

	/**
	 * A save that lands between the expiry's read and its write keeps its
	 * value, and the expiry is set once more on the row as it is now.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function testSetExpiryOverARowThatMovesIsSetOnTheCurrentRow(): void {
		$read = $this->makeSecret();
		$read->setUpdatedAt(new \DateTime('2026-10-02T10:00:00+00:00'));
		$moved = $this->makeSecret();
		$moved->setKey('SAVED-MEANWHILE');
		$moved->setUpdatedAt(new \DateTime('2026-10-02T10:00:01+00:00'));
		$this->mapper->method('findById')->willReturnOnConsecutiveCalls($read, $moved);
		$bases = [];
		$this->mapper->expects($this->exactly(2))->method('advanceVersion')->willReturnCallback(
			static function (string $id, \DateTime $base) use (&$bases): int {
				$bases[] = $base->getTimestamp();
				return (count($bases) === 1) ? 0 : 1;
			}
		);
		$this->mapper->expects($this->once())->method('update')->with($this->identicalTo($moved))->willReturnArgument(0);
		$expiry = new \DateTime('2027-01-01T00:00:00+00:00');

		$secret = $this->service->setExpiry(id: 's-1', expiresAt: $expiry, userId: 'alice');

		$this->assertSame($moved, $secret);
		$this->assertSame('SAVED-MEANWHILE', $secret->getKey());
		$this->assertSame($expiry, $secret->getExpiresAt());
		$this->assertSame([$read->getUpdatedAt()?->getTimestamp(), (new \DateTime('2026-10-02T10:00:01+00:00'))->getTimestamp()], $bases);
	}//end testSetExpiryOverARowThatMovesIsSetOnTheCurrentRow()

	/**
	 * loadForUpdate refuses what update() refuses, before any write.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
	 */
	public function testLoadForUpdateRefusesWhatUpdateRefuses(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$useOnly = $this->makeSecret();
		$useOnly->setUseOnly(true);
		$foreign = $this->makeSecret();
		$foreign->setOwnerId('mallory');
		$this->mapper->method('findById')->willReturnOnConsecutiveCalls($this->makeSecret(), $useOnly, $foreign);
		$this->mapper->expects($this->never())->method('update');

		$this->assertSame('s-1', $this->service->loadForUpdate(id: 's-1', fields: ['key'], userId: 'alice')->getId());
		foreach (['A use-only copy cannot be changed', 'Secret belongs to another user'] as $refusal) {
			try {
				$this->service->loadForUpdate(id: 's-1', fields: ['key'], userId: 'alice');
				$this->fail('Refusal expected: '.$refusal);
			} catch (ForbiddenException $e) {
				$this->assertSame($refusal, $e->getMessage());
			}
		}
	}//end testLoadForUpdateRefusesWhatUpdateRefuses()

	/**
	 * The service with a view-only guard that records the fields it is asked
	 * about and refuses any value change.
	 *
	 * @param array<int,string[]> $asked Receives the fields of each call
	 *
	 * @return SecretService
	 */
	private function serviceWithViewOnlyGuard(array &$asked): SecretService {
		$guard = $this->createMock(ViewOnlyCopyGuard::class);
		$guard->method('assertMayChangeValue')->willReturnCallback(
			static function (Secret $row, array $fields, string $userId) use (&$asked): void {
				$asked[] = $fields;
				if ($fields !== []) {
					throw new ViewOnlyCopyException();
				}
			}
		);

		return new SecretService(
			mapper: $this->mapper,
			typeService: $this->typeService,
			suiteMapper: $this->suiteMapper,
			migrationService: $this->migrationService,
			linkShareService: $this->linkShareService,
			logger: $this->createStub(LoggerInterface::class),
			db: $this->createStub(\OCP\IDBConnection::class),
			folderOwnership: $this->folderOwnership,
			viewOnlyCopies: $guard,
			shareSaveRequired: $this->createStub(ShareSaveRequiredGuard::class),
		);
	}//end serviceWithViewOnlyGuard()

	/**
	 * A new key, login or extra-field blob on a view-only copy is refused
	 * before anything is written (keepiq#1287).
	 *
	 * @return void
	 */
	public function testAValueChangeOfAViewOnlyCopyIsRefusedBeforeAnyWrite(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$stored = $this->makeSecret();
		$stored->setLogin('LOGIN');
		$this->mapper->method('findById')->willReturn($stored);
		$this->mapper->expects($this->never())->method('update');
		$asked = [];
		$service = $this->serviceWithViewOnlyGuard(asked: $asked);

		$changes = [
			['name' => 'Renamed', 'key' => 'NEW-CIPHERTEXT'],
			['login' => null],
			['additionalFields' => 'EXTRA'],
			['totp' => 'TOTP-CIPHERTEXT'],
			['passkeys' => 'PASSKEYS-CIPHERTEXT'],
		];
		foreach ($changes as $data) {
			try {
				$service->update(id: 's-1', data: $data, userId: 'alice');
				$this->fail('A value change of a view-only copy must be refused');
			} catch (ViewOnlyCopyException $e) {
				$this->assertSame(Secret::VIEW_ONLY_REFUSAL, $e->getMessage());
			}
		}

		$this->assertSame([['key'], ['login'], ['additionalFields'], ['totp'], ['passkeys']], $asked);
		$this->assertSame('GitHub', $stored->getName());
		$this->assertSame('CIPHERTEXT', $stored->getKey());
	}//end testAValueChangeOfAViewOnlyCopyIsRefusedBeforeAnyWrite()

	/**
	 * Filing and renaming a view-only copy still work, and so does an update
	 * that resends the stored value unchanged (keepiq#1287).
	 *
	 * @return void
	 */
	public function testAViewOnlyCopyIsStillFiledRenamedAndResentUnchanged(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$stored = $this->makeSecret();
		$this->mapper->method('findById')->willReturn($stored);
		$this->mapper->method('advanceVersion')->willReturn(1);
		$this->mapper->expects($this->exactly(2))->method('update')->willReturnArgument(0);
		$asked = [];
		$service = $this->serviceWithViewOnlyGuard(asked: $asked);

		$service->update(id: 's-1', data: ['folderId' => 'f-1'], userId: 'alice');
		$secret = $service->update(
			id: 's-1',
			data: ['name' => 'Renamed', 'key' => 'CIPHERTEXT', 'login' => '', 'additionalFields' => null, 'totp' => null, 'passkeys' => ''],
			userId: 'alice'
		);

		$this->assertSame([[], []], $asked);
		$this->assertSame('f-1', $secret->getFolderId());
		$this->assertSame('Renamed', $secret->getName());
	}//end testAViewOnlyCopyIsStillFiledRenamedAndResentUnchanged()

	/**
	 * Create stores the totp and passkeys ciphertext as sent, and leaves them
	 * null when a client does not send them (keepiq#1325).
	 *
	 * @return void
	 */
	public function testCreateStoresTotpAndPasskeys(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->suiteMapper->method('findActiveByOwner')->willReturn($this->makeSuite());
		$this->typeService->method('resolveTypeForSecret')->willReturn('login-id');

		$secret = $this->service->create(
			data: ['name' => 'GitHub', 'key' => 'CIPHERTEXT', 'totp' => 'TOTP-CIPHERTEXT', 'passkeys' => 'PASSKEYS-CIPHERTEXT'],
			userId: 'alice',
		);
		$this->assertSame('TOTP-CIPHERTEXT', $secret->getTotp());
		$this->assertSame('PASSKEYS-CIPHERTEXT', $secret->getPasskeys());
		$this->assertSame('TOTP-CIPHERTEXT', $secret->jsonSerialize()['totp']);
		$this->assertSame('PASSKEYS-CIPHERTEXT', $secret->jsonSerialize()['passkeys']);

		$legacy = $this->service->create(data: ['name' => 'Old client', 'key' => 'CIPHERTEXT'], userId: 'alice');
		$this->assertNull($legacy->getTotp());
		$this->assertNull($legacy->getPasskeys());
	}//end testCreateStoresTotpAndPasskeys()

	/**
	 * An update that names totp or passkeys sets them, an explicit null
	 * clears them, and an update that leaves them out keeps the stored
	 * values (keepiq#1325).
	 *
	 * @return void
	 */
	public function testUpdateSetsTotpAndPasskeysAndKeepsThemWhenAbsent(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$stored = $this->makeSecret();
		$stored->setTotp('OLD-TOTP');
		$stored->setPasskeys('OLD-PASSKEYS');
		$this->mapper->method('findById')->willReturn($stored);
		$this->mapper->method('advanceVersion')->willReturn(1);

		$secret = $this->service->update(id: 's-1', data: ['name' => 'Renamed', 'key' => 'NEW-CIPHERTEXT'], userId: 'alice');
		$this->assertSame('OLD-TOTP', $secret->getTotp());
		$this->assertSame('OLD-PASSKEYS', $secret->getPasskeys());

		$secret = $this->service->update(id: 's-1', data: ['totp' => 'NEW-TOTP', 'passkeys' => 'NEW-PASSKEYS'], userId: 'alice');
		$this->assertSame('NEW-TOTP', $secret->getTotp());
		$this->assertSame('NEW-PASSKEYS', $secret->getPasskeys());

		$secret = $this->service->update(id: 's-1', data: ['totp' => null, 'passkeys' => ''], userId: 'alice');
		$this->assertNull($secret->getTotp());
		$this->assertNull($secret->getPasskeys());
		$this->assertSame('NEW-CIPHERTEXT', $secret->getKey());
	}//end testUpdateSetsTotpAndPasskeysAndKeepsThemWhenAbsent()

	/**
	 * A rename that also carries a new totp or passkeys value does not send
	 * partner recipients a details notice: the value reaches them through
	 * the share-save, as for the other value fields.
	 *
	 * @return void
	 */
	public function testARenameWithANewTotpOrPasskeysSendsNoDetailsNotice(): void {
		$this->migrationService->method('isWriteLocked')->willReturn(false);
		$this->mapper->method('findById')->willReturnCallback(fn (): Secret => $this->makeSecret());
		$federated = $this->createMock(\OCA\Keepiq\Service\FederatedShareService::class);
		$federated->expects($this->once())->method('detailsChanged')->with('s-1', 'alice');
		$service = new SecretService(
			mapper: $this->mapper,
			typeService: $this->typeService,
			suiteMapper: $this->suiteMapper,
			migrationService: $this->migrationService,
			linkShareService: $this->linkShareService,
			logger: $this->createStub(LoggerInterface::class),
			db: $this->createStub(\OCP\IDBConnection::class),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
			shareSaveRequired: $this->createStub(ShareSaveRequiredGuard::class),
			folderOwnership: $this->folderOwnership,
			federatedShares: $federated,
		);

		$service->update(id: 's-1', data: ['name' => 'Renamed', 'totp' => 'NEW-TOTP'], userId: 'alice');
		$service->update(id: 's-1', data: ['name' => 'Renamed', 'passkeys' => 'NEW-PASSKEYS'], userId: 'alice');
		$service->update(id: 's-1', data: ['name' => 'Renamed'], userId: 'alice');
	}//end testARenameWithANewTotpOrPasskeysSendsNoDetailsNotice()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * A name that cannot be split into words is only compared as a whole: the per-word typo match is skipped.
	 *
	 * @return void
	 */
	public function testFuzzyWithoutWordSplitComparesOnlyTheWholeName(): void {
		$secret = $this->makeSecret();
		$secret->setName('Work GitHub Token');
		$secret->setUrl(null);
		$this->mapper->method('searchByNameOrUrl')->willReturn([]);
		$this->mapper->method('countByOwner')->willReturn(1);
		$this->mapper->method('findByOwner')->willReturn([$secret]);
		$this->assertCount(1, $this->service->fuzzyMatch(userId: 'alice', term: 'Githb'), 'the word "github" is one typo away');

		FunctionShadow::override('preg_split', static fn (): bool => false);

		$this->assertCount(0, $this->service->fuzzyMatch(userId: 'alice', term: 'Githb'));
	}//end testFuzzyWithoutWordSplitComparesOnlyTheWholeName()
}//end class
