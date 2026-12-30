<?php

/**
 * Keepiq SecretRequestSuiteLockService Test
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
 * @spec openspec/specs/encryption-suites/spec.md#requirement-suite-migration
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Db\SecretRequestMapper;
use OCA\Keepiq\Service\SecretRequestSuiteLockService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Pending secret requests are locked while their suite migrates, and unlocked onto the right suite after.
 */
#[CoversClass(SecretRequestSuiteLockService::class)]
#[AllowMockObjectsWithoutExpectations]
class SecretRequestSuiteLockServiceTest extends TestCase {

	/**
	 * Mapper mock.
	 *
	 * @var SecretRequestMapper&MockObject
	 */
	private SecretRequestMapper $mapper;

	/**
	 * Logger mock.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * The service under test.
	 *
	 * @var SecretRequestSuiteLockService
	 */
	private SecretRequestSuiteLockService $service;

	/**
	 * Wire the service over mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(SecretRequestMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->service = new SecretRequestSuiteLockService(mapper: $this->mapper, logger: $this->logger);
	}//end setUp()

	/**
	 * Locking returns and logs the number of requests locked on the suite.
	 *
	 * @return void
	 */
	public function testLockLocksTheSuiteRequestsAndLogsTheCount(): void {
		$this->mapper->expects($this->once())->method('lockByEncryptionSuiteId')->with('suite-old')->willReturn(4);
		$this->logger->expects($this->once())
			->method('info')
			->with('Locked 4 pending secret requests for compromised suite suite-old', ['app' => 'keepiq']);

		$this->assertSame(expected: 4, actual: $this->service->lockByEncryptionSuiteId(encryptionSuiteId: 'suite-old'));
	}//end testLockLocksTheSuiteRequestsAndLogsTheCount()

	/**
	 * Unlocking in place leaves the requests on their suite.
	 *
	 * @return void
	 */
	public function testUnlockInPlaceUnlocksOnTheSameSuite(): void {
		$this->mapper->expects($this->once())->method('unlockByEncryptionSuiteId')->with('suite-a')->willReturn(2);
		$this->mapper->expects($this->never())->method('unlockAndUpdateSuite');
		$this->logger->expects($this->once())
			->method('info')
			->with('Unlocked 2 secret requests on suite suite-a', ['app' => 'keepiq']);

		$this->assertSame(expected: 2, actual: $this->service->unlockInPlace(encryptionSuiteId: 'suite-a'));
	}//end testUnlockInPlaceUnlocksOnTheSameSuite()

	/**
	 * Unlocking after a migration moves the requests onto the new suite.
	 *
	 * @return void
	 */
	public function testUnlockAndUpdateMovesTheRequestsToTheNewSuite(): void {
		$this->mapper->expects($this->once())->method('unlockAndUpdateSuite')->with('suite-old', 'suite-new')->willReturn(3);
		$this->logger->expects($this->once())
			->method('info')
			->with('Unlocked 3 secret requests by migrating suite suite-old -> suite-new', ['app' => 'keepiq']);

		$this->assertSame(
			expected: 3,
			actual: $this->service->unlockAndUpdateSuite(oldEncryptionSuiteId: 'suite-old', newEncryptionSuiteId: 'suite-new')
		);
	}//end testUnlockAndUpdateMovesTheRequestsToTheNewSuite()

	/**
	 * A blank suite id is refused before anything is changed.
	 *
	 * @return void
	 */
	public function testBlankSuiteIdsAreRefusedWithoutTouchingRows(): void {
		$this->mapper->expects($this->never())->method('lockByEncryptionSuiteId');
		$this->mapper->expects($this->never())->method('unlockByEncryptionSuiteId');
		$this->mapper->expects($this->never())->method('unlockAndUpdateSuite');

		$calls = [
			fn () => $this->service->lockByEncryptionSuiteId(encryptionSuiteId: ''),
			fn () => $this->service->unlockInPlace(encryptionSuiteId: ''),
			fn () => $this->service->unlockAndUpdateSuite(oldEncryptionSuiteId: '', newEncryptionSuiteId: 'suite-new'),
			fn () => $this->service->unlockAndUpdateSuite(oldEncryptionSuiteId: 'suite-old', newEncryptionSuiteId: ''),
		];
		foreach ($calls as $call) {
			try {
				$call();
				$this->fail(message: 'A blank suite id was accepted.');
			} catch (InvalidArgumentException $refusal) {
				$this->assertNotSame(expected: '', actual: $refusal->getMessage());
			}
		}
	}//end testBlankSuiteIdsAreRefusedWithoutTouchingRows()

	/**
	 * Moving requests onto the suite they are already on is refused; unlockInPlace is the way for that.
	 *
	 * @return void
	 */
	public function testTheSameOldAndNewSuiteIsRefused(): void {
		$this->mapper->expects($this->never())->method('unlockAndUpdateSuite');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('oldEncryptionSuiteId and newEncryptionSuiteId must differ');

		$this->service->unlockAndUpdateSuite(oldEncryptionSuiteId: 'suite-a', newEncryptionSuiteId: 'suite-a');
	}//end testTheSameOldAndNewSuiteIsRefused()
}//end class
