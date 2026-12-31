<?php

/**
 * Keepiq ApplicationDataCleanupService Test
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/application-mgmt/spec.md#requirement-delete-application
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRequestMapper;
use OCA\Keepiq\Db\SecretRowWindow;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Db\SuiteMigrationMapper;
use OCA\Keepiq\Service\ApplicationDataCleanupService;
use OCA\Keepiq\Service\SecretChildDataCleaner;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The data half of the delete-application cascade, on its own.
 */
#[CoversClass(ApplicationDataCleanupService::class)]
#[UsesClass(EncryptionSuite::class)]
#[UsesClass(Secret::class)]
#[UsesClass(SecretRowWindow::class)]
#[UsesTrait(StringPrimaryKey::class)]
class ApplicationDataCleanupServiceTest extends TestCase {

	/**
	 * Connection mock.
	 *
	 * @var IDBConnection&MockObject
	 */
	private IDBConnection $db;

	/**
	 * Secret mapper mock.
	 *
	 * @var SecretMapper&MockObject
	 */
	private SecretMapper $secretMapper;

	/**
	 * Suite mapper mock.
	 *
	 * @var EncryptionSuiteMapper&MockObject
	 */
	private EncryptionSuiteMapper $suiteMapper;

	/**
	 * Request mapper mock.
	 *
	 * @var SecretRequestMapper&MockObject
	 */
	private SecretRequestMapper $requestMapper;

	/**
	 * Migration mapper mock.
	 *
	 * @var SuiteMigrationMapper&MockObject
	 */
	private SuiteMigrationMapper $migrationMapper;

	/**
	 * Child-data cleaner mock.
	 *
	 * @var SecretChildDataCleaner&MockObject
	 */
	private SecretChildDataCleaner $childData;

	/**
	 * The service under test.
	 *
	 * @var ApplicationDataCleanupService
	 */
	private ApplicationDataCleanupService $service;

	/**
	 * Wire the service over mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->db = $this->createMock(IDBConnection::class);
		$this->secretMapper = $this->createMock(SecretMapper::class);
		$this->suiteMapper = $this->createMock(EncryptionSuiteMapper::class);
		$this->requestMapper = $this->createMock(SecretRequestMapper::class);
		$this->migrationMapper = $this->createMock(SuiteMigrationMapper::class);
		$this->childData = $this->createMock(SecretChildDataCleaner::class);

		$this->service = new ApplicationDataCleanupService(
			db: $this->db,
			secretMapper: $this->secretMapper,
			suiteMapper: $this->suiteMapper,
			requestMapper: $this->requestMapper,
			migrationMapper: $this->migrationMapper,
			childData: $this->childData,
		);
	}//end setUp()

	/**
	 * A secret with the given id.
	 *
	 * @param string $id The secret id
	 *
	 * @return Secret
	 */
	private function secret(string $id): Secret {
		$secret = new Secret();
		$secret->setId($id);

		return $secret;
	}//end secret()

	/**
	 * A suite with the given id.
	 *
	 * @param string $id The suite id
	 *
	 * @return EncryptionSuite
	 */
	private function suite(string $id): EncryptionSuite {
		$suite = new EncryptionSuite();
		$suite->setId($id);

		return $suite;
	}//end suite()

	/**
	 * Every secret loses its child data and requests, the suites lose their
	 * migration records, and the counts say what went.
	 *
	 * @return void
	 */
	public function testRemovesEverythingTheApplicationOwnsAndCountsIt(): void {
		$this->secretMapper->expects($this->once())
			->method('findAllByOwner')
			->with('application', 'app-7')
			->willReturn([$this->secret('s1'), $this->secret('s2')]);

		$purged = [];
		$this->childData->expects($this->exactly(2))
			->method('purgeForSecret')
			->willReturnCallback(static function (string $secretId) use (&$purged): void {
				$purged[] = $secretId;
			});
		$requestsOfSecrets = [];
		$this->requestMapper->expects($this->exactly(2))
			->method('deleteBySecretId')
			->willReturnCallback(static function (string $secretId) use (&$requestsOfSecrets): void {
				$requestsOfSecrets[] = $secretId;
			});

		$this->secretMapper->expects($this->once())->method('deleteByOwnerApplication')->with('app-7')->willReturn(2);
		$this->requestMapper->expects($this->once())->method('deleteByCreatedBy')->with('application:app-7')->willReturn(3);

		$first = $this->suite('suite-a');
		$second = $this->suite('suite-b');
		$this->suiteMapper->expects($this->once())
			->method('findByOwner')
			->with('application', 'app-7')
			->willReturn([$first, $second]);
		$this->migrationMapper->expects($this->once())->method('deleteBySuiteIds')->with(['suite-a', 'suite-b']);
		$deleted = [];
		$this->suiteMapper->expects($this->exactly(2))
			->method('delete')
			->willReturnCallback(static function (EncryptionSuite $suite) use (&$deleted): EncryptionSuite {
				$deleted[] = $suite->getId();
				return $suite;
			});

		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->db->expects($this->never())->method('rollBack');

		$removed = $this->service->removeFor(applicationId: 'app-7');

		$this->assertSame(['secrets' => 2, 'suites' => 2, 'requests' => 3], $removed);
		$this->assertSame(['s1', 's2'], $purged);
		$this->assertSame(['s1', 's2'], $requestsOfSecrets);
		$this->assertSame(['suite-a', 'suite-b'], $deleted);
	}//end testRemovesEverythingTheApplicationOwnsAndCountsIt()

	/**
	 * An application with nothing attributed to it still commits, with zero counts.
	 *
	 * @return void
	 */
	public function testAnApplicationWithoutDataCommitsWithZeroCounts(): void {
		$this->secretMapper->method('findAllByOwner')->willReturn([]);
		$this->secretMapper->method('deleteByOwnerApplication')->willReturn(0);
		$this->requestMapper->method('deleteByCreatedBy')->willReturn(0);
		$this->suiteMapper->method('findByOwner')->willReturn([]);

		$this->childData->expects($this->never())->method('purgeForSecret');
		$this->requestMapper->expects($this->never())->method('deleteBySecretId');
		$this->suiteMapper->expects($this->never())->method('delete');
		$this->migrationMapper->expects($this->once())->method('deleteBySuiteIds')->with([]);
		$this->db->expects($this->once())->method('commit');

		$this->assertSame(['secrets' => 0, 'suites' => 0, 'requests' => 0], $this->service->removeFor(applicationId: 'empty'));
	}//end testAnApplicationWithoutDataCommitsWithZeroCounts()

	/**
	 * A step that fails late rolls the whole transaction back and rethrows the same error.
	 *
	 * @return void
	 */
	public function testALateFailureRollsBackAndRethrows(): void {
		$this->secretMapper->method('findAllByOwner')->willReturn([$this->secret('s1')]);
		$this->secretMapper->method('deleteByOwnerApplication')->willReturn(1);
		$this->requestMapper->method('deleteByCreatedBy')->willReturn(0);
		$this->suiteMapper->method('findByOwner')->willReturn([$this->suite('suite-a')]);
		$failure = new RuntimeException('suite delete failed');
		$this->suiteMapper->method('delete')->willThrowException($failure);

		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		try {
			$this->service->removeFor(applicationId: 'app-7');
			$this->fail('The failure must reach the caller.');
		} catch (RuntimeException $caught) {
			$this->assertSame($failure, $caught);
		}
	}//end testALateFailureRollsBackAndRethrows()
}//end class
