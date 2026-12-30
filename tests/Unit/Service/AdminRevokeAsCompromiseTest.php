<?php

/**
 * A compromise force-revoke runs the containment over the revoked suite.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/encryption-suites/spec.md#requirement-administrator-force-revocation
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\AuditEntry;
use OCA\Keepiq\Db\AuditEntryMapper;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\SuiteMigration;
use OCA\Keepiq\Service\AdminSuiteRevocationService;
use OCA\Keepiq\Service\CompromiseBlastRadius;
use OCA\Keepiq\Service\CompromiseContainmentService;
use OCA\Keepiq\Service\EmergencyEnvelopeInvalidationService;
use OCA\Keepiq\Service\EncryptionSuiteService;
use OCA\Keepiq\Service\MigrationService;
use OCA\Keepiq\Service\SuiteRevocation;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * With markCompromised the suite is revoked as compromised, and the secrets
 * sealed under it are collected BEFORE the revoke and then contained (stamped,
 * flagged and their owners told: CompromiseContainmentServiceTest).
 */
class AdminRevokeAsCompromiseTest extends TestCase {

	/**
	 * The containment runs over exactly the named suite's radius.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#scenario-administrator-marks-the-revocation-as-a-compromise
	 */
	public function testTheRevokedSuiteIsCollectedAndContained(): void {
		$order = [];
		$suite = new EncryptionSuite();
		$suite->setId('suite-a');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$suite->setStatus('revoked');

		$suites = $this->createMock(EncryptionSuiteService::class);
		$suites->expects($this->once())->method('revokeSuite')
			->with(
				'suite-a',
				$this->callback(
					static fn (SuiteRevocation $revocation): bool => $revocation->reason === 'key leaked'
						&& $revocation->revokedBy === 'admin'
						&& $revocation->contactsDestroyed === 0
						&& $revocation->isCompromise()
				)
			)
			->willReturnCallback(static function () use (&$order, $suite): EncryptionSuite {
				$order[] = 'revoke';
				return $suite;
			});
		$migrations = $this->createMock(MigrationService::class);
		$migrations->method('findInProgressForSuite')->willReturn(null);
		$emergency = $this->createMock(EmergencyEnvelopeInvalidationService::class);
		$emergency->method('countUsableForGrantorSuite')->willReturn(0);

		$radius = new CompromiseBlastRadius();
		$containment = $this->createMock(CompromiseContainmentService::class);
		$containment->expects($this->once())->method('collect')->with(['suite-a'])
			->willReturnCallback(static function () use (&$order, $radius): CompromiseBlastRadius {
				$order[] = 'collect';
				return $radius;
			});
		$containment->expects($this->once())->method('contain')
			->with($this->identicalTo($radius), $this->identicalTo($suite), 'admin')
			->willReturnCallback(static function () use (&$order): array {
				$order[] = 'contain';
				return ['stamped' => 2, 'flagged' => 2, 'notified' => 2, 'failed' => 0];
			});

		$service = new AdminSuiteRevocationService(
			suiteService: $suites,
			migrationService: $migrations,
			emergencyService: $emergency,
			containment: $containment,
			auditEntries: $this->createMock(AuditEntryMapper::class),
			logger: new NullLogger(),
		);

		$data = $service->revokeAsCompromise(suiteId: 'suite-a', reason: 'key leaked', adminUid: 'admin');

		$this->assertSame(['collect', 'revoke', 'contain'], $order);
		$this->assertSame(2, $data['cascade']['stamped']);
		$this->assertFalse($data['cascadeIncomplete']);
	}//end testTheRevokedSuiteIsCollectedAndContained()

	/**
	 * What the newest containment audit entry must say for a retry to only finish the migration.
	 *
	 * @return array<string,array{0:string|null,1:bool}> The stored metadata (null: no entry), and whether the containment is skipped
	 */
	public static function containmentRecords(): array {
		return [
			'no entry' => [null, false],
			'no failure count' => ['{}', false],
			'failed containment step' => ['{"failed":1}', false],
			'clean containment' => ['{"failed":0}', true],
			'only the migration end failed' => ['{"failed":1,"migrationEndFailed":true}', true],
			'a step failed besides the migration end' => ['{"failed":2,"migrationEndFailed":true}', false],
		];
	}//end containmentRecords()

	/**
	 * A retry skips the containment only when the audit trail shows it completed.
	 *
	 * @param string|null $metadata The stored metadata of the newest entry, null for none
	 * @param bool        $skipped  Whether the containment is not collected again
	 *
	 * @return void
	 */
	#[DataProvider('containmentRecords')]
	public function testARetryFinishesOnlyAFullyContainedSuite(?string $metadata, bool $skipped): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-a');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$suite->setStatus('revoked');
		$migration = new SuiteMigration();
		$migration->setOldSuiteId('suite-a');
		$migration->setNewSuiteId('suite-b');
		$migration->setStartedAt(new DateTime('2026-01-01'));

		$entries = [];
		if ($metadata !== null) {
			$entry = new AuditEntry();
			$entry->setMetadata($metadata);
			$entries = [$entry];
		}

		$suites = $this->createMock(EncryptionSuiteService::class);
		$suites->method('getSuite')->willReturn($suite);
		$suites->method('revokeSuite')->willReturn($suite);
		$migrations = $this->createMock(MigrationService::class);
		$migrations->method('findInProgressForSuite')->willReturn($migration);
		$audit = $this->createMock(AuditEntryMapper::class);
		$audit->method('findFiltered')->willReturn($entries);
		$containment = $this->createMock(CompromiseContainmentService::class);
		$containment->expects($skipped === true ? $this->never() : $this->once())->method('collect')
			->willReturn(new CompromiseBlastRadius());
		$containment->method('contain')->willReturn(['stamped' => 0, 'flagged' => 0, 'notified' => 0, 'failed' => 0]);

		$service = new AdminSuiteRevocationService(
			suiteService: $suites,
			migrationService: $migrations,
			emergencyService: $this->createMock(EmergencyEnvelopeInvalidationService::class),
			containment: $containment,
			auditEntries: $audit,
			logger: new NullLogger(),
		);

		$data = $service->revokeAsCompromise(suiteId: 'suite-a', reason: 'key leaked', adminUid: 'admin');

		$this->assertSame($skipped, ($data['containmentAlreadyRan'] ?? false) === true);
	}//end testARetryFinishesOnlyAFullyContainedSuite()
}//end class
