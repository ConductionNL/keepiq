<?php

/**
 * Unit tests for MigrationWorkService.
 *
 * Two things are locked here. First the per-record authorization: a
 * re-encryption write MUST be refused unless the row is bound to the
 * migration's old suite AND owned by the migration's owner. Both halves matter
 * — the owner half stops one user re-encrypting another's rows, and the suite
 * half stops a replayed or stale request overwriting ciphertext that has
 * already migrated.
 *
 * Second the `possibly_compromised_at` lifecycle on the raise side: set on every
 * committed secret, idempotent on retry, never set for a row that failed.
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

use OCA\Keepiq\Db\MigrationFailureKey;
use DateTime;
use OCA\Keepiq\Db\AttachmentGrant;
use OCA\Keepiq\Db\AttachmentGrantMapper;
use OCA\Keepiq\Db\MigrationFailure;
use OCA\Keepiq\Db\MigrationFailureMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretVersion;
use OCA\Keepiq\Db\SecretVersionMapper;
use OCA\Keepiq\Db\SuiteMigration;
use OCA\Keepiq\Db\SuiteOwnerRef;
use OCA\Keepiq\Exception\FieldsNotReencryptedException;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\EmergencyEnvelopeInvalidationService;
use OCA\Keepiq\Service\MigrationRecordRef;
use OCA\Keepiq\Service\MigrationWorkService;
use OCA\Keepiq\Service\ResealedFields;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for MigrationWorkService.
 */
#[AllowMockObjectsWithoutExpectations]
class MigrationWorkServiceTest extends TestCase {

	/**
	 * A foreign owner id. The nil UUID is used deliberately so the fixture can
	 * never be mistaken for a real account.
	 *
	 * @var string
	 */
	private const FOREIGN_OWNER = '00000000-0000-0000-0000-000000000000';

	private MigrationWorkService $service;

	private SecretMapper&MockObject $secretMapper;

	private SecretVersionMapper&MockObject $versionMapper;

	private AttachmentGrantMapper&MockObject $grantMapper;

	/**
	 * Per-record failure accounting.
	 *
	 * @var MigrationFailureMapper&MockObject
	 */
	private MigrationFailureMapper&MockObject $failureMapper;

	/**
	 * Counts re-enveloped emergency contacts for the abort gate.
	 *
	 * @var EmergencyEnvelopeInvalidationService&MockObject
	 */
	private EmergencyEnvelopeInvalidationService&MockObject $emergencyService;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->secretMapper = $this->createMock(SecretMapper::class);
		$this->versionMapper = $this->createMock(SecretVersionMapper::class);
		$this->grantMapper = $this->createMock(AttachmentGrantMapper::class);

		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnCallback(
			static fn (string $app, string $key, int $default = 0): int => $default
		);

		$this->failureMapper = $this->createMock(MigrationFailureMapper::class);
		// Unconfigured, countUsableForGrantorSuite auto-returns 0 (int return type),
		// so existing count tests are unaffected; tests that care stub it explicitly.
		$this->emergencyService = $this->createMock(EmergencyEnvelopeInvalidationService::class);

		$this->service = new MigrationWorkService(
			secretMapper: $this->secretMapper,
			versionMapper: $this->versionMapper,
			grantMapper: $this->grantMapper,
			failureMapper: $this->failureMapper,
			db: $this->createStub(IDBConnection::class),
			appConfig: $appConfig,
			logger: $this->createStub(LoggerInterface::class),
			emergencyService: $this->emergencyService
		);
	}//end setUp()

	/**
	 * Build an in-progress migration from old-suite to new-suite.
	 *
	 * @return SuiteMigration
	 */
	private function makeMigration(): SuiteMigration {
		$migration = new SuiteMigration();
		$migration->setId('migration-1');
		$migration->setOldSuiteId('old-suite');
		$migration->setNewSuiteId('new-suite');
		$migration->setStatus('in_progress');

		return $migration;
	}//end makeMigration()

	/**
	 * Build a secret owned by `alice` and bound to a suite.
	 *
	 * @param string $suiteId The suite the secret is bound to
	 * @param string $ownerId The owning user id
	 *
	 * @return Secret
	 */
	private function makeSecret(string $suiteId = 'old-suite', string $ownerId = 'alice'): Secret {
		$secret = new Secret();
		$secret->setId('secret-1');
		$secret->setName('example');
		$secret->setOwnerType('user');
		$secret->setOwnerId($ownerId);
		$secret->setEncryptionSuiteId($suiteId);
		$secret->setKey('OLD-KEY-CIPHERTEXT');

		return $secret;
	}//end makeSecret()

	/**
	 * Build a version of `secret-1` bound to the old suite.
	 *
	 * @return SecretVersion
	 */
	private function makeVersion(): SecretVersion {
		$version = new SecretVersion();
		$version->setId('version-1');
		$version->setSecretId('secret-1');
		$version->setVersionNumber(1);
		$version->setEncryptionSuiteId('old-suite');
		$version->setKey('OLD-V-KEY-CIPHERTEXT');

		return $version;
	}//end makeVersion()

	/**
	 * Test a secret owned by another user is refused.
	 *
	 * @return void
	 */
	public function testCommitSecretRefusesForeignOwner(): void {
		$this->secretMapper->method('findById')
			->willReturn($this->makeSecret(ownerId: self::FOREIGN_OWNER));

		// Nothing may be written when the guard fails.
		$this->secretMapper->expects($this->never())->method('update');

		$this->expectException(ForbiddenException::class);

		$this->commitSecret(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			secretId: 'secret-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: null,
			additionalFields: null
		);
	}//end testCommitSecretRefusesForeignOwner()

	/**
	 * Test a secret already migrated to the new suite is refused.
	 *
	 * @return void
	 */
	public function testCommitSecretRefusesRowNotOnOldSuite(): void {
		// Already re-pointed: a replayed request must not overwrite the good
		// new ciphertext with a stale re-encryption.
		$this->secretMapper->method('findById')
			->willReturn($this->makeSecret(suiteId: 'new-suite'));

		$this->secretMapper->expects($this->never())->method('update');

		$this->expectException(ForbiddenException::class);

		$this->commitSecret(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			secretId: 'secret-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: null,
			additionalFields: null
		);
	}//end testCommitSecretRefusesRowNotOnOldSuite()

	/**
	 * Test a missing secret is reported as not found, not forbidden.
	 *
	 * @return void
	 */
	public function testCommitSecretReportsMissingRow(): void {
		$this->secretMapper->method('findById')
			->willThrowException(new DoesNotExistException('nope'));

		$this->expectException(NotFoundException::class);

		$this->commitSecret(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			secretId: 'secret-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: null,
			additionalFields: null
		);
	}//end testCommitSecretReportsMissingRow()

	/**
	 * Test a committed secret is re-pointed, flagged and cleared of any prior
	 * error, all in one write.
	 *
	 * @return void
	 */
	public function testCommitSecretRepointsAndFlags(): void {
		$secret = $this->makeSecret();
		$secret->setMigrationError('secrets: an earlier attempt failed');

		$this->secretMapper->method('findById')->willReturn($secret);
		$this->secretMapper->method('update')->willReturnArgument(0);

		$result = $this->commitSecret(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			secretId: 'secret-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: 'NEW-LOGIN-CIPHERTEXT',
			additionalFields: null
		);

		$this->assertSame('NEW-KEY-CIPHERTEXT', $result->getKey());
		$this->assertSame('NEW-LOGIN-CIPHERTEXT', $result->getLogin());
		$this->assertNull($result->getAdditionalFields());
		$this->assertSame('new-suite', $result->getEncryptionSuiteId());
		$this->assertNotNull($result->getPossiblyCompromisedAt());
	}//end testCommitSecretRepointsAndFlags()

	/**
	 * Committing a record clears ONLY that record's failure.
	 *
	 * The second blocker on #219: commitSecret blanket-nulled
	 * `secrets.migration_error`, and commitVersion / commitAttachmentGrant
	 * cleared the same column on the owning secret. Because one secret owns its
	 * head plus N versions plus M grants, whichever record was written last
	 * won — so committing a sibling erased a failure that had already been
	 * recorded, reclassifying a genuinely failed record as "not yet attempted".
	 *
	 * @return void
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-migration-covers-every-suite-bound-store
	 */
	public function testCommittingAVersionDoesNotClearASiblingsFailure(): void {
		$version = new SecretVersion();
		$version->setId('version-2');
		$version->setSecretId('secret-1');
		$version->setEncryptionSuiteId('old-suite');
		$version->setKey('OLD');

		$this->versionMapper->method('findById')->willReturn($version);
		$this->versionMapper->method('update')->willReturnArgument(0);
		$this->secretMapper->method('findById')->willReturn($this->makeSecret());

		// Scoped to (migration, versions, version-2) and nothing else. A call
		// naming the secret head or another version would be the old bug.
		$this->failureMapper->expects($this->once())
			->method('clearRecord')
			->with('migration-1', 'versions', 'version-2');

		$this->commitVersion(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			versionId: 'version-2',
			key: 'NEW',
			login: null,
			additionalFields: null
		);
	}//end testCommittingAVersionDoesNotClearASiblingsFailure()

	/**
	 * Test the migration does not reset the ciphertext-age clock.
	 *
	 * The value is re-sealed, not replaced, so presenting it as freshly rotated
	 * would be a lie — and precisely the opposite of what the flag says.
	 *
	 * @return void
	 */
	public function testCommitSecretLeavesKeyUpdatedAtAlone(): void {
		$stamp = new DateTime('2020-01-01T00:00:00+00:00');
		$secret = $this->makeSecret();
		$secret->setKeyUpdatedAt($stamp);

		$this->secretMapper->method('findById')->willReturn($secret);
		$this->secretMapper->method('update')->willReturnArgument(0);

		$result = $this->commitSecret(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			secretId: 'secret-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: null,
			additionalFields: null
		);

		$this->assertSame($stamp, $result->getKeyUpdatedAt());
	}//end testCommitSecretLeavesKeyUpdatedAtAlone()

	/**
	 * Test raising the flag is idempotent across a retry.
	 *
	 * The timestamp records when the value was first known to be exposed; a
	 * retry must not push it forward and make the exposure look newer.
	 *
	 * @return void
	 */
	public function testFlagRaisingIsIdempotent(): void {
		$original = new DateTime('2026-01-01T00:00:00+00:00');
		$secret = $this->makeSecret();
		$secret->setPossiblyCompromisedAt($original);

		$this->secretMapper->method('findById')->willReturn($secret);
		$this->secretMapper->method('update')->willReturnArgument(0);

		$result = $this->commitSecret(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			secretId: 'secret-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: null,
			additionalFields: null
		);

		$this->assertSame($original, $result->getPossiblyCompromisedAt());
	}//end testFlagRaisingIsIdempotent()

	/**
	 * Test a failed record is never flagged.
	 *
	 * @return void
	 */
	public function testFailedRecordIsNotFlagged(): void {
		$secret = $this->makeSecret();

		$this->secretMapper->method('findById')->willReturn($secret);
		$this->secretMapper->method('update')->willReturnArgument(0);
		$this->failureMapper->method('record')->willReturn(new MigrationFailure());

		$this->service->recordFailure(
			record: new MigrationRecordRef(migration: $this->makeMigration(), ownerId: 'alice', recordId: 'secret-1'),
			store: 'secrets',
			message: 'Re-encrypted key did not decrypt back to the original value'
		);

		$this->assertNull($secret->getPossiblyCompromisedAt());
	}//end testFailedRecordIsNotFlagged()

	/**
	 * Test a version failure is recorded on the owning secret, store-prefixed.
	 *
	 * `migration_error` exists only on keepiq_secrets, so this is where a
	 * version or grant failure has to land.
	 *
	 * @return void
	 */
	public function testVersionFailureIsRecordedAgainstTheVersion(): void {
		$version = new SecretVersion();
		$version->setId('version-1');
		$version->setSecretId('secret-1');
		$version->setEncryptionSuiteId('old-suite');

		$secret = $this->makeSecret();

		$this->versionMapper->method('findById')->willReturn($version);
		$this->secretMapper->method('findById')->willReturn($secret);
		$this->secretMapper->method('update')->willReturnArgument(0);

		// The failing VERSION is the unit of accounting; the owning secret is
		// carried only so the acknowledgement list can name it. Recording
		// against the secret is the first blocker: once its head had migrated,
		// the version was invisible to both completion gates.
		$this->failureMapper->expects($this->once())
			->method('record')
			->with(
				new MigrationFailureKey(migrationId: 'migration-1', store: 'versions', recordId: 'version-1'),
				'secret-1',
				'round-trip mismatch'
			)
			->willReturn(new MigrationFailure());

		$secretId = $this->service->recordFailure(
			record: new MigrationRecordRef(migration: $this->makeMigration(), ownerId: 'alice', recordId: 'version-1'),
			store: 'versions',
			message: 'round-trip mismatch'
		);

		$this->assertSame('secret-1', $secretId);
	}//end testVersionFailureIsRecordedAgainstTheVersion()

	/**
	 * Test a version whose owning secret belongs to someone else is refused.
	 *
	 * Ownership is resolved through the secret because a version row has no
	 * owner column of its own.
	 *
	 * @return void
	 */
	public function testCommitVersionRefusesForeignOwner(): void {
		$version = new SecretVersion();
		$version->setId('version-1');
		$version->setSecretId('secret-1');
		$version->setEncryptionSuiteId('old-suite');

		$this->versionMapper->method('findById')->willReturn($version);
		$this->secretMapper->method('findById')
			->willReturn($this->makeSecret(ownerId: self::FOREIGN_OWNER));

		$this->versionMapper->expects($this->never())->method('update');

		$this->expectException(ForbiddenException::class);

		$this->commitVersion(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			versionId: 'version-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: null,
			additionalFields: null
		);
	}//end testCommitVersionRefusesForeignOwner()

	/**
	 * Test a version already on the new suite is refused.
	 *
	 * @return void
	 */
	public function testCommitVersionRefusesRowNotOnOldSuite(): void {
		$version = new SecretVersion();
		$version->setId('version-1');
		$version->setSecretId('secret-1');
		$version->setEncryptionSuiteId('new-suite');

		$this->versionMapper->method('findById')->willReturn($version);
		$this->versionMapper->expects($this->never())->method('update');

		$this->expectException(ForbiddenException::class);

		$this->commitVersion(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			versionId: 'version-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: null,
			additionalFields: null
		);
	}//end testCommitVersionRefusesRowNotOnOldSuite()

	/**
	 * Test a version whose head has already migrated is still accepted.
	 *
	 * Versions carry their own encryption_suite_id and migrate independently of
	 * their head, so the guard must check the version's suite and the secret's
	 * OWNERSHIP — not the secret's suite.
	 *
	 * @return void
	 */
	public function testCommitVersionAcceptedWhenHeadAlreadyMigrated(): void {
		$version = new SecretVersion();
		$version->setId('version-1');
		$version->setSecretId('secret-1');
		$version->setEncryptionSuiteId('old-suite');

		$this->versionMapper->method('findById')->willReturn($version);
		$this->versionMapper->method('update')->willReturnArgument(0);
		// The head is already on the new suite.
		$this->secretMapper->method('findById')->willReturn($this->makeSecret(suiteId: 'new-suite'));

		$result = $this->commitVersion(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			versionId: 'version-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: null,
			additionalFields: null
		);

		$this->assertSame('new-suite', $result->getEncryptionSuiteId());
	}//end testCommitVersionAcceptedWhenHeadAlreadyMigrated()

	/**
	 * Test a grant addressed to another recipient is refused.
	 *
	 * Re-pointing somebody else's grant would seal that recipient out of the
	 * attachment, so recipient scoping is the guard even on a secret this user
	 * owns.
	 *
	 * @return void
	 */
	public function testCommitGrantRefusesForeignRecipient(): void {
		$grant = new AttachmentGrant();
		$grant->setId('grant-1');
		$grant->setSecretId('secret-1');
		$grant->setRecipientType('user');
		$grant->setRecipientId(self::FOREIGN_OWNER);
		$grant->setEncryptionSuiteId('old-suite');

		$this->grantMapper->method('findById')->willReturn($grant);
		$this->grantMapper->expects($this->never())->method('update');

		$this->expectException(ForbiddenException::class);

		$this->service->commitAttachmentGrant(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			grantId: 'grant-1',
			wrappedFileKey: 'NEW-WRAPPED-KEY'
		);
	}//end testCommitGrantRefusesForeignRecipient()

	/**
	 * Test a grant already on the new suite is refused.
	 *
	 * @return void
	 */
	public function testCommitGrantRefusesRowNotOnOldSuite(): void {
		$grant = new AttachmentGrant();
		$grant->setId('grant-1');
		$grant->setSecretId('secret-1');
		$grant->setRecipientType('user');
		$grant->setRecipientId('alice');
		$grant->setEncryptionSuiteId('new-suite');

		$this->grantMapper->method('findById')->willReturn($grant);
		$this->grantMapper->expects($this->never())->method('update');

		$this->expectException(ForbiddenException::class);

		$this->service->commitAttachmentGrant(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			grantId: 'grant-1',
			wrappedFileKey: 'NEW-WRAPPED-KEY'
		);
	}//end testCommitGrantRefusesRowNotOnOldSuite()

	/**
	 * Test a committed grant is re-wrapped and re-pointed.
	 *
	 * @return void
	 */
	public function testCommitGrantRewrapsAndRepoints(): void {
		$grant = new AttachmentGrant();
		$grant->setId('grant-1');
		$grant->setSecretId('secret-1');
		$grant->setRecipientType('user');
		$grant->setRecipientId('alice');
		$grant->setEncryptionSuiteId('old-suite');
		$grant->setWrappedFileKey('OLD-WRAPPED-KEY');

		$this->grantMapper->method('findById')->willReturn($grant);
		$this->grantMapper->method('update')->willReturnArgument(0);
		$this->secretMapper->method('findById')->willReturn($this->makeSecret());

		$result = $this->service->commitAttachmentGrant(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			grantId: 'grant-1',
			wrappedFileKey: 'NEW-WRAPPED-KEY'
		);

		$this->assertSame('NEW-WRAPPED-KEY', $result->getWrappedFileKey());
		$this->assertSame('new-suite', $result->getEncryptionSuiteId());
	}//end testCommitGrantRewrapsAndRepoints()

	/**
	 * A grant whose owning secret is gone is still committed; there is just
	 * no secret to flag.
	 *
	 * @return void
	 */
	public function testCommitGrantOfAVanishedSecretFlagsNothing(): void {
		$grant = new AttachmentGrant();
		$grant->setId('grant-1');
		$grant->setSecretId('secret-gone');
		$grant->setRecipientType('user');
		$grant->setRecipientId('alice');
		$grant->setEncryptionSuiteId('old-suite');
		$grant->setWrappedFileKey('OLD-WRAPPED-KEY');

		$this->grantMapper->method('findById')->willReturn($grant);
		$this->grantMapper->expects($this->once())->method('update')->willReturnArgument(0);
		$this->secretMapper->expects($this->once())->method('findById')->with('secret-gone')->willThrowException(new DoesNotExistException('gone'));
		$this->secretMapper->expects($this->never())->method('update');

		$result = $this->service->commitAttachmentGrant(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			grantId: 'grant-1',
			wrappedFileKey: 'NEW-WRAPPED-KEY'
		);

		$this->assertSame('new-suite', $result->getEncryptionSuiteId());
	}//end testCommitGrantOfAVanishedSecretFlagsNothing()

	/**
	 * A grant failure is recorded against the grant, naming its owning secret.
	 *
	 * @return void
	 */
	public function testGrantFailureIsRecordedAgainstTheGrant(): void {
		$grant = new AttachmentGrant();
		$grant->setId('grant-1');
		$grant->setSecretId('secret-1');
		$grant->setRecipientType('user');
		$grant->setRecipientId('alice');
		$grant->setEncryptionSuiteId('old-suite');

		$this->grantMapper->method('findById')->willReturn($grant);
		$this->failureMapper->expects($this->once())
			->method('record')
			->with(new MigrationFailureKey(migrationId: 'migration-1', store: 'attachmentGrants', recordId: 'grant-1'), 'secret-1', 'unwrap failed')
			->willReturn(new MigrationFailure());

		$secretId = $this->service->recordFailure(
			record: new MigrationRecordRef(migration: $this->makeMigration(), ownerId: 'alice', recordId: 'grant-1'),
			store: 'attachmentGrants',
			message: 'unwrap failed'
		);

		$this->assertSame('secret-1', $secretId);
	}//end testGrantFailureIsRecordedAgainstTheGrant()

	/**
	 * Test an unknown store is refused rather than guessed at.
	 *
	 * @return void
	 */
	public function testRecordFailureRefusesUnknownStore(): void {
		$this->expectException(ForbiddenException::class);

		$this->service->recordFailure(
			record: new MigrationRecordRef(migration: $this->makeMigration(), ownerId: 'alice', recordId: 'share-1'),
			store: 'linkShares',
			message: 'nope'
		);
	}//end testRecordFailureRefusesUnknownStore()

	/**
	 * Test outstanding counts add up across the three re-encrypted stores.
	 *
	 * @return void
	 */
	public function testCountOutstandingSumsTheThreeStores(): void {
		$this->secretMapper->method('countBySuiteForOwner')->willReturn(4);
		$this->versionMapper->method('countBySuiteForOwner')->willReturn(7);
		$this->grantMapper->method('countBySuiteForRecipient')->willReturn(2);

		$counts = $this->service->countOutstanding(
			migration: $this->makeMigration(),
			ownerId: 'alice'
		);

		$this->assertSame(4, $counts['secrets']);
		$this->assertSame(7, $counts['versions']);
		$this->assertSame(2, $counts['attachmentGrants']);
		$this->assertSame(13, $counts['total']);
	}//end testCountOutstandingSumsTheThreeStores()

	/**
	 * Test the work list re-encrypts the window and reports the rest as drops.
	 *
	 * Head plus the 5 most recent, per the version-history spec: a secret with
	 * 12 outstanding snapshots yields 5 to migrate and 7 to drop.
	 *
	 * @return void
	 */
	public function testListWorkAppliesTheVersionWindow(): void {
		$versions = [];
		for ($number = 12; $number >= 1; $number--) {
			$version = new SecretVersion();
			$version->setId('version-' . $number);
			$version->setSecretId('secret-1');
			$version->setVersionNumber($number);
			$version->setEncryptionSuiteId('old-suite');
			$version->setKey('V' . $number . '-CIPHERTEXT');
			$versions[] = $version;
		}

		$this->secretMapper->method('findBySuiteForOwner')->willReturn([]);
		$this->grantMapper->method('findBySuiteForRecipient')->willReturn([]);
		$this->versionMapper->method('findSecretIdsWithSuiteVersionsForOwner')->willReturn(['secret-1']);
		$this->versionMapper->method('findBySecretAndSuite')->willReturn($versions);
		$this->secretMapper->method('countBySuiteForOwner')->willReturn(0);
		$this->versionMapper->method('countBySuiteForOwner')->willReturn(12);
		$this->grantMapper->method('countBySuiteForRecipient')->willReturn(0);

		$work = $this->service->listWork(
			migration: $this->makeMigration(),
			ownerId: 'alice'
		);

		$this->assertSame(5, $this->service->getVersionWindow());
		$this->assertCount(5, $work['versions']['records']);
		$this->assertSame(7, $work['versions']['dropCandidates']);

		// Newest first: the window keeps versions 12 down to 8.
		$this->assertSame('version-12', $work['versions']['records'][0]['id']);
		$this->assertSame('version-8', $work['versions']['records'][4]['id']);
	}//end testListWorkAppliesTheVersionWindow()

	/**
	 * Test the work list carries ciphertext and no decrypted value.
	 *
	 * @return void
	 */
	public function testListWorkCarriesCiphertextOnly(): void {
		$this->secretMapper->method('findBySuiteForOwner')->willReturn([$this->makeSecret()]);
		$this->grantMapper->method('findBySuiteForRecipient')->willReturn([]);
		$this->versionMapper->method('findSecretIdsWithSuiteVersionsForOwner')->willReturn([]);
		$this->secretMapper->method('countBySuiteForOwner')->willReturn(1);
		$this->versionMapper->method('countBySuiteForOwner')->willReturn(0);
		$this->grantMapper->method('countBySuiteForRecipient')->willReturn(0);

		$work = $this->service->listWork(
			migration: $this->makeMigration(),
			ownerId: 'alice'
		);

		$record = $work['secrets']['records'][0];

		// The blob is passed through exactly as stored — the server performs no
		// decryption anywhere in this path (ADR-003).
		$this->assertSame('OLD-KEY-CIPHERTEXT', $record['key']);
		$this->assertSame(1, $work['totalRemaining']);

		// Plaintext organisational metadata is fine; a decrypted value is not.
		$this->assertSame(
			['id', 'name', 'key', 'login', 'additionalFields', 'totp', 'passkeys'],
			array_keys($record)
		);
	}//end testListWorkCarriesCiphertextOnly()

	/**
	 * Test the work list carries the TOTP and passkeys ciphertexts of secrets and versions.
	 *
	 * @return void
	 */
	public function testListWorkCarriesTotpAndPasskeys(): void {
		$secret = $this->makeSecret();
		$secret->setTotp('OLD-TOTP-CIPHERTEXT');
		$secret->setPasskeys('OLD-PASSKEYS-CIPHERTEXT');

		$version = $this->makeVersion();
		$version->setTotp('OLD-V-TOTP-CIPHERTEXT');
		// Recorded while the field was empty: listed as null, as a head's is.
		$version->setPasskeys('');

		$this->secretMapper->method('findBySuiteForOwner')->willReturn([$secret]);
		$this->grantMapper->method('findBySuiteForRecipient')->willReturn([]);
		$this->versionMapper->method('findSecretIdsWithSuiteVersionsForOwner')->willReturn(['secret-1']);
		$this->versionMapper->method('findBySecretAndSuite')->willReturn([$version]);

		$work = $this->service->listWork(
			migration: $this->makeMigration(),
			ownerId: 'alice'
		);

		$secretRecord = $work['secrets']['records'][0];
		$this->assertSame('OLD-TOTP-CIPHERTEXT', $secretRecord['totp']);
		$this->assertSame('OLD-PASSKEYS-CIPHERTEXT', $secretRecord['passkeys']);

		$versionRecord = $work['versions']['records'][0];
		$this->assertSame('OLD-V-TOTP-CIPHERTEXT', $versionRecord['totp']);
		$this->assertArrayHasKey('passkeys', $versionRecord);
		$this->assertNull($versionRecord['passkeys']);
	}//end testListWorkCarriesTotpAndPasskeys()

	/**
	 * Test a commit replaces the stored TOTP and passkeys ciphertexts with the re-encrypted ones.
	 *
	 * @return void
	 */
	public function testCommitReEncryptsTotpAndPasskeys(): void {
		$secret = $this->makeSecret();
		$secret->setTotp('OLD-TOTP-CIPHERTEXT');
		$secret->setPasskeys('OLD-PASSKEYS-CIPHERTEXT');

		$version = $this->makeVersion();
		$version->setTotp('OLD-V-TOTP-CIPHERTEXT');
		$version->setPasskeys('OLD-V-PASSKEYS-CIPHERTEXT');

		$this->secretMapper->method('findById')->willReturn($secret);
		$this->secretMapper->method('update')->willReturnArgument(0);
		$this->versionMapper->method('findById')->willReturn($version);
		$this->versionMapper->method('update')->willReturnArgument(0);

		$committedSecret = $this->commitSecret(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			secretId: 'secret-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: null,
			additionalFields: null,
			totp: 'NEW-TOTP-CIPHERTEXT',
			passkeys: 'NEW-PASSKEYS-CIPHERTEXT'
		);
		$committedVersion = $this->commitVersion(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			versionId: 'version-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: null,
			additionalFields: null,
			totp: 'NEW-V-TOTP-CIPHERTEXT',
			passkeys: 'NEW-V-PASSKEYS-CIPHERTEXT'
		);

		$this->assertSame('NEW-TOTP-CIPHERTEXT', $committedSecret->getTotp());
		$this->assertSame('NEW-PASSKEYS-CIPHERTEXT', $committedSecret->getPasskeys());
		$this->assertSame('new-suite', $committedSecret->getEncryptionSuiteId());
		$this->assertSame('NEW-V-TOTP-CIPHERTEXT', $committedVersion->getTotp());
		$this->assertSame('NEW-V-PASSKEYS-CIPHERTEXT', $committedVersion->getPasskeys());
		$this->assertSame('new-suite', $committedVersion->getEncryptionSuiteId());
	}//end testCommitReEncryptsTotpAndPasskeys()

	/**
	 * Test a secret commit that omits a stored field is refused and writes nothing.
	 *
	 * @return void
	 */
	public function testCommitSecretRefusesWhenStoredFieldNotReencrypted(): void {
		$secret = $this->makeSecret();
		$secret->setTotp('OLD-TOTP-CIPHERTEXT');
		$secret->setPasskeys('OLD-PASSKEYS-CIPHERTEXT');

		$this->secretMapper->method('findById')->willReturn($secret);
		$this->secretMapper->expects($this->never())->method('update');

		try {
			$this->commitSecret(
				migration: $this->makeMigration(),
				ownerId: 'alice',
				secretId: 'secret-1',
				key: 'NEW-KEY-CIPHERTEXT',
				login: null,
				additionalFields: null,
				totp: 'NEW-TOTP-CIPHERTEXT'
			);
			$this->fail('A stored passkeys value left out of the commit must be refused');
		} catch (FieldsNotReencryptedException $exception) {
			$this->assertSame(['passkeys'], $exception->getFields());
		}

		// The record is untouched, so it stays whole on the old suite.
		$this->assertSame('old-suite', $secret->getEncryptionSuiteId());
		$this->assertSame('OLD-KEY-CIPHERTEXT', $secret->getKey());
	}//end testCommitSecretRefusesWhenStoredFieldNotReencrypted()

	/**
	 * Test a version commit from a client that predates the fields is refused when the version holds one.
	 *
	 * @return void
	 */
	public function testCommitVersionRefusesWhenStoredFieldNotReencrypted(): void {
		$version = $this->makeVersion();
		$version->setTotp('OLD-V-TOTP-CIPHERTEXT');

		$this->versionMapper->method('findById')->willReturn($version);
		$this->secretMapper->method('findById')->willReturn($this->makeSecret());
		$this->versionMapper->expects($this->never())->method('update');

		$this->expectException(FieldsNotReencryptedException::class);

		$this->commitVersion(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			versionId: 'version-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: null,
			additionalFields: null
		);
	}//end testCommitVersionRefusesWhenStoredFieldNotReencrypted()

	/**
	 * Test a legacy-only commit succeeds on records that hold no TOTP or passkeys, which stay null.
	 *
	 * @return void
	 */
	public function testLegacyCommitSucceedsWhenNewFieldsAreNull(): void {
		$secret = $this->makeSecret();
		$version = $this->makeVersion();

		$this->secretMapper->method('findById')->willReturn($secret);
		$this->secretMapper->method('update')->willReturnArgument(0);
		$this->versionMapper->method('findById')->willReturn($version);
		$this->versionMapper->method('update')->willReturnArgument(0);

		$committedSecret = $this->commitSecret(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			secretId: 'secret-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: 'NEW-LOGIN-CIPHERTEXT',
			additionalFields: 'NEW-FIELDS-CIPHERTEXT'
		);
		$committedVersion = $this->commitVersion(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			versionId: 'version-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: null,
			additionalFields: null
		);

		$this->assertSame('new-suite', $committedSecret->getEncryptionSuiteId());
		$this->assertNull($committedSecret->getTotp());
		$this->assertNull($committedSecret->getPasskeys());
		$this->assertSame('new-suite', $committedVersion->getEncryptionSuiteId());
		$this->assertNull($committedVersion->getTotp());
		$this->assertNull($committedVersion->getPasskeys());
	}//end testLegacyCommitSucceedsWhenNewFieldsAreNull()

	/**
	 * Test a commit that sends a TOTP seed or passkeys for a record holding none is refused, and nothing is written:
	 * re-encrypting an empty field cannot produce a value.
	 *
	 * @return void
	 */
	public function testACommitCannotPlantAFieldTheRecordDoesNotHold(): void {
		$secret = $this->makeSecret();
		$version = $this->makeVersion();
		$version->setPasskeys('');
		$this->secretMapper->method('findById')->willReturn($secret);
		$this->versionMapper->method('findById')->willReturn($version);
		$this->secretMapper->expects($this->never())->method('update');
		$this->versionMapper->expects($this->never())->method('update');

		$commits = [
			fn () => $this->commitSecret(
				migration: $this->makeMigration(),
				ownerId: 'alice',
				secretId: 'secret-1',
				key: 'NEW-KEY-CIPHERTEXT',
				login: null,
				additionalFields: null,
				totp: 'PLANTED-TOTP'
			),
			fn () => $this->commitVersion(
				migration: $this->makeMigration(),
				ownerId: 'alice',
				versionId: 'version-1',
				key: 'NEW-KEY-CIPHERTEXT',
				login: null,
				additionalFields: null,
				passkeys: 'PLANTED-PASSKEYS'
			),
		];
		foreach ($commits as $commit) {
			try {
				$commit();
				$this->fail('A value for a field the record does not hold was committed');
			} catch (\InvalidArgumentException $exception) {
				$this->assertStringContainsString('holds no value', $exception->getMessage());
			}
		}

		$this->assertNull($secret->getTotp());
		$this->assertSame('old-suite', $secret->getEncryptionSuiteId());
		$this->assertSame('', $version->getPasskeys());
	}//end testACommitCannotPlantAFieldTheRecordDoesNotHold()

	/**
	 * Test an empty string counts as not sent: it is refused next to a stored value and never written.
	 *
	 * @return void
	 */
	public function testAnEmptyFieldInACommitCountsAsNotSent(): void {
		$secret = $this->makeSecret();
		$secret->setTotp('OLD-TOTP-CIPHERTEXT');

		$this->secretMapper->method('findById')->willReturn($secret);
		$this->secretMapper->method('update')->willReturnArgument(0);

		try {
			$this->commitSecret(
				migration: $this->makeMigration(),
				ownerId: 'alice',
				secretId: 'secret-1',
				key: 'NEW-KEY-CIPHERTEXT',
				login: null,
				additionalFields: null,
				totp: '',
				passkeys: ''
			);
			$this->fail('An empty totp next to a stored one must be refused');
		} catch (FieldsNotReencryptedException $exception) {
			$this->assertSame(['totp'], $exception->getFields());
		}

		$this->assertSame('OLD-TOTP-CIPHERTEXT', $secret->getTotp());
		$this->assertSame('old-suite', $secret->getEncryptionSuiteId());

		$secret->setTotp(null);
		$committed = $this->commitSecret(
			migration: $this->makeMigration(),
			ownerId: 'alice',
			secretId: 'secret-1',
			key: 'NEW-KEY-CIPHERTEXT',
			login: null,
			additionalFields: null,
			totp: '',
			passkeys: ''
		);
		$this->assertNull($committed->getTotp());
		$this->assertNull($committed->getPasskeys());
	}//end testAnEmptyFieldInACommitCountsAsNotSent()

	/**
	 * countCommitted sums the owner's rows now on the NEW suite across the three
	 * suite-bound stores — the count the abort gate uses to decide whether any
	 * record has already moved.
	 *
	 * @return void
	 */
	public function testCountCommittedSumsNewSuiteRowsAcrossStores(): void {
		$migration = new SuiteMigration();
		$migration->setId('migration-1');
		$migration->setOldSuiteId('old-suite');
		$migration->setNewSuiteId('new-suite');

		$this->secretMapper->method('countBySuiteForOwner')
			->willReturnMap([['new-suite', 'user', 'alice', 2]]);
		$this->versionMapper->method('countBySuiteForOwner')
			->willReturnMap([['new-suite', 'user', 'alice', 1]]);
		$this->grantMapper->method('countBySuiteForRecipient')
			->willReturnMap([['new-suite', 'user', 'alice', 3]]);

		$this->assertSame(6, $this->service->countCommitted($migration, 'alice'));
	}//end testCountCommittedSumsNewSuiteRowsAcrossStores()

	/**
	 * Nothing on the new suite means nothing has been committed — the state in
	 * which abort is allowed.
	 *
	 * @return void
	 */
	public function testCountCommittedIsZeroWhenNothingMoved(): void {
		$migration = new SuiteMigration();
		$migration->setId('migration-1');
		$migration->setOldSuiteId('old-suite');
		$migration->setNewSuiteId('new-suite');

		$this->secretMapper->method('countBySuiteForOwner')->willReturn(0);
		$this->versionMapper->method('countBySuiteForOwner')->willReturn(0);
		$this->grantMapper->method('countBySuiteForRecipient')->willReturn(0);

		$this->assertSame(0, $this->service->countCommitted($migration, 'alice'));
	}//end testCountCommittedIsZeroWhenNothingMoved()

	/**
	 * A re-enveloped emergency contact on the new suite counts as committed even
	 * when no secret/version/grant has moved — the abort-blocker Wilco flagged.
	 * The re-envelope overwrote the old envelope, so aborting past it would strand
	 * the contact on a discarded suite; counting it here makes abort refuse.
	 *
	 * @return void
	 */
	public function testCountCommittedCountsReEnvelopedEmergencyContacts(): void {
		$migration = new SuiteMigration();
		$migration->setId('migration-1');
		$migration->setOldSuiteId('old-suite');
		$migration->setNewSuiteId('new-suite');

		// Nothing else has moved — the empty/low-secret vault case.
		$this->secretMapper->method('countBySuiteForOwner')->willReturn(0);
		$this->versionMapper->method('countBySuiteForOwner')->willReturn(0);
		$this->grantMapper->method('countBySuiteForRecipient')->willReturn(0);
		// Two contacts have been re-enveloped onto the new suite.
		$this->emergencyService->method('countUsableForGrantorSuite')
			->willReturnMap([['new-suite', 2]]);

		$this->assertSame(2, $this->service->countCommitted($migration, 'alice'));
	}//end testCountCommittedCountsReEnvelopedEmergencyContacts()
	/**
	 * Build a recorded failure of one record.
	 *
	 * @param string $recordId The failing record
	 * @param string $store The store it lives in
	 * @param string $secretId The owning secret
	 * @param string $message The recorded error
	 *
	 * @return MigrationFailure
	 */
	private function makeFailure(string $recordId, string $store, string $secretId, string $message): MigrationFailure {
		$failure = new MigrationFailure();
		$failure->setMigrationId('migration-1');
		$failure->setRecordId($recordId);
		$failure->setStore($store);
		$failure->setSecretId($secretId);
		$failure->setMessage($message);

		return $failure;
	}//end makeFailure()

	/**
	 * The unrecoverable list names every failing RECORD, resolves each owning
	 * secret's name once, and carries null for a secret that is gone.
	 *
	 * @return void
	 */
	public function testListUnrecoverableNamesEachFailingRecord(): void {
		$this->failureMapper->expects($this->once())->method('findByMigration')
			->with('migration-1')
			->willReturn([
				$this->makeFailure(recordId: 'secret-1', store: 'secrets', secretId: 'secret-1', message: 'bad tag'),
				$this->makeFailure(recordId: 'version-9', store: 'versions', secretId: 'secret-1', message: 'short iv'),
				$this->makeFailure(recordId: 'grant-3', store: 'attachmentGrants', secretId: 'secret-gone', message: 'unwrap failed'),
			]);

		$named = new Secret();
		$named->setId('secret-1');
		$named->setName('Router admin');
		$this->secretMapper->expects($this->exactly(2))->method('findById')->willReturnCallback(
			static function (string $id) use ($named): Secret {
				if ($id === 'secret-1') {
					return $named;
				}

				throw new DoesNotExistException('');
			}
		);

		$this->assertSame(
			[
				['id' => 'secret-1', 'store' => 'secrets', 'secretId' => 'secret-1', 'name' => 'Router admin', 'error' => 'bad tag'],
				['id' => 'version-9', 'store' => 'versions', 'secretId' => 'secret-1', 'name' => 'Router admin', 'error' => 'short iv'],
				['id' => 'grant-3', 'store' => 'attachmentGrants', 'secretId' => 'secret-gone', 'name' => null, 'error' => 'unwrap failed'],
			],
			$this->service->listUnrecoverable(migration: $this->makeMigration())
		);
	}//end testListUnrecoverableNamesEachFailingRecord()

	/**
	 * With no recorded failures the list is empty and no secret is loaded.
	 *
	 * @return void
	 */
	public function testListUnrecoverableIsEmptyWithoutFailures(): void {
		$this->failureMapper->method('findByMigration')->willReturn([]);
		$this->secretMapper->expects($this->never())->method('findById');

		$this->assertSame([], $this->service->listUnrecoverable(migration: $this->makeMigration()));
	}//end testListUnrecoverableIsEmptyWithoutFailures()

	/**
	 * The acknowledgement threshold is the mapper's uncapped count for this
	 * migration, and clearing the accounting deletes this migration's rows.
	 *
	 * @return void
	 */
	public function testUnrecoverableCountAndClearAreScopedToTheMigration(): void {
		$this->failureMapper->expects($this->once())->method('countByMigration')->with('migration-1')->willReturn(742);
		$this->failureMapper->expects($this->once())->method('deleteByMigration')->with('migration-1');

		$migration = $this->makeMigration();
		$this->assertSame(742, $this->service->countUnrecoverable(migration: $migration));
		$this->service->clearFailureAccounting(migration: $migration);
	}//end testUnrecoverableCountAndClearAreScopedToTheMigration()

	/**
	 * Build a service with a configured version window and an observable logger.
	 *
	 * @param int $window The configured window
	 * @param LoggerInterface $logger The logger
	 *
	 * @return MigrationWorkService
	 */
	private function serviceWithWindow(int $window, LoggerInterface $logger): MigrationWorkService {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturn($window);

		return new MigrationWorkService(
			secretMapper: $this->secretMapper,
			versionMapper: $this->versionMapper,
			grantMapper: $this->grantMapper,
			failureMapper: $this->failureMapper,
			db: $this->createStub(IDBConnection::class),
			appConfig: $appConfig,
			logger: $logger,
			emergencyService: $this->emergencyService
		);
	}//end serviceWithWindow()

	/**
	 * Build the old-suite version rows of a secret, newest first.
	 *
	 * @param string $secretId The secret
	 * @param int $count How many rows
	 *
	 * @return array<int,SecretVersion>
	 */
	private function makeVersions(string $secretId, int $count): array {
		$versions = [];
		for ($i = 0; $i < $count; $i++) {
			$version = new SecretVersion();
			$version->setId($secretId . '-v' . ($count - $i));
			$version->setSecretId($secretId);
			$versions[] = $version;
		}

		return $versions;
	}//end makeVersions()

	/**
	 * Versions beyond the window are dropped, newest kept; the scan repeats
	 * until a pass drops nothing, and the total is logged once.
	 *
	 * @return void
	 */
	public function testDropVersionsBeyondWindowKeepsTheNewestAndCountsTheRest(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info')->with(
			'Keepiq: dropped version history beyond the migration window',
			['migrationId' => 'migration-1', 'dropped' => 3, 'window' => 2]
		);
		$service = $this->serviceWithWindow(window: 2, logger: $logger);

		$this->versionMapper->expects($this->exactly(2))->method('findSecretIdsWithSuiteVersionsForOwner')
			->with(new SuiteOwnerRef(encryptionSuiteId: 'old-suite', ownerType: 'user', ownerId: 'alice'), 200)
			->willReturn(['secret-a', 'secret-b']);
		$this->versionMapper->method('findBySecretAndSuite')->willReturnOnConsecutiveCalls(
			$this->makeVersions(secretId: 'secret-a', count: 4),
			$this->makeVersions(secretId: 'secret-b', count: 3),
			$this->makeVersions(secretId: 'secret-a', count: 2),
			$this->makeVersions(secretId: 'secret-b', count: 2),
		);
		$deleted = [];
		$this->versionMapper->method('delete')->willReturnCallback(
			static function (SecretVersion $version) use (&$deleted): SecretVersion {
				$deleted[] = $version->getId();
				return $version;
			}
		);

		$this->assertSame(3, $service->dropVersionsBeyondWindow(migration: $this->makeMigration(), ownerId: 'alice'));
		$this->assertSame(['secret-a-v2', 'secret-a-v1', 'secret-b-v1'], $deleted);
	}//end testDropVersionsBeyondWindowKeepsTheNewestAndCountsTheRest()

	/**
	 * With no old-suite versions nothing is dropped and nothing is logged.
	 *
	 * @return void
	 */
	public function testDropVersionsBeyondWindowWithNothingToDrop(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('info');
		$service = $this->serviceWithWindow(window: 5, logger: $logger);

		$this->versionMapper->expects($this->once())->method('findSecretIdsWithSuiteVersionsForOwner')->willReturn([]);
		$this->versionMapper->expects($this->never())->method('delete');

		$this->assertSame(0, $service->dropVersionsBeyondWindow(migration: $this->makeMigration(), ownerId: 'alice'));
	}//end testDropVersionsBeyondWindowWithNothingToDrop()
	/**
	 * Commit a re-encrypted secret through the parameter-object API.
	 *
	 * @param SuiteMigration $migration The migration
	 * @param string $ownerId The acting user
	 * @param string $secretId The secret to re-point
	 * @param string $key The new key ciphertext
	 * @param string|null $login The new login ciphertext
	 * @param string|null $additionalFields The new additional-fields ciphertext
	 * @param string|null $totp The new TOTP ciphertext
	 * @param string|null $passkeys The new passkeys ciphertext
	 *
	 * @return Secret
	 */
	private function commitSecret(
		SuiteMigration $migration,
		string $ownerId,
		string $secretId,
		string $key,
		?string $login,
		?string $additionalFields,
		?string $totp = null,
		?string $passkeys = null,
	): Secret {
		return $this->service->commitResealedSecret(
			record: new MigrationRecordRef(migration: $migration, ownerId: $ownerId, recordId: $secretId),
			fields: new ResealedFields(key: $key, login: $login, additionalFields: $additionalFields, totp: $totp, passkeys: $passkeys)
		);
	}//end commitSecret()

	/**
	 * Commit a re-encrypted version through the parameter-object API.
	 *
	 * @param SuiteMigration $migration The migration
	 * @param string $ownerId The acting user
	 * @param string $versionId The version to re-point
	 * @param string $key The new key ciphertext
	 * @param string|null $login The new login ciphertext
	 * @param string|null $additionalFields The new additional-fields ciphertext
	 * @param string|null $totp The new TOTP ciphertext
	 * @param string|null $passkeys The new passkeys ciphertext
	 *
	 * @return SecretVersion
	 */
	private function commitVersion(
		SuiteMigration $migration,
		string $ownerId,
		string $versionId,
		string $key,
		?string $login,
		?string $additionalFields,
		?string $totp = null,
		?string $passkeys = null,
	): SecretVersion {
		return $this->service->commitResealedVersion(
			record: new MigrationRecordRef(migration: $migration, ownerId: $ownerId, recordId: $versionId),
			fields: new ResealedFields(key: $key, login: $login, additionalFields: $additionalFields, totp: $totp, passkeys: $passkeys)
		);
	}//end commitVersion()

}//end class
