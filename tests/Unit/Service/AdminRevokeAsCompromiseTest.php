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

use OCA\Keepiq\Db\AuditEntryMapper;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Service\AdminSuiteRevocationService;
use OCA\Keepiq\Service\CompromiseBlastRadius;
use OCA\Keepiq\Service\CompromiseContainmentService;
use OCA\Keepiq\Service\EmergencyEnvelopeInvalidationService;
use OCA\Keepiq\Service\EncryptionSuiteService;
use OCA\Keepiq\Service\MigrationService;
use OCA\Keepiq\Service\SuiteRevocation;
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
}//end class
