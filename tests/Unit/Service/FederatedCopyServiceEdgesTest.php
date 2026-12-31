<?php

/**
 * FederatedCopyService: a recipient without a vault, a copy that is gone or is
 * not the recipient's read-only copy, removing a copy that is already gone, and
 * an unknown sender type falling back to the default type.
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
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\FederatedInbound;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Service\FederatedCopyService;
use OCA\Keepiq\Service\FederatedSharePuller;
use OCA\Keepiq\Service\SecretTypeService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Edges of the federated read-only copy.
 *
 * @spec openspec/specs/federated-sharing/spec.md
 */
#[CoversClass(FederatedCopyService::class)]
#[UsesClass(Secret::class)]
#[UsesClass(EncryptionSuite::class)]
#[UsesClass(FederatedInbound::class)]
#[AllowMockObjectsWithoutExpectations]
class FederatedCopyServiceEdgesTest extends TestCase {

	/**
	 * The secret mapper double.
	 *
	 * @var SecretMapper&MockObject
	 */
	private SecretMapper&MockObject $secrets;

	/**
	 * The suite mapper double.
	 *
	 * @var EncryptionSuiteMapper&MockObject
	 */
	private EncryptionSuiteMapper&MockObject $suites;

	/**
	 * The type service double.
	 *
	 * @var SecretTypeService&MockObject
	 */
	private SecretTypeService&MockObject $types;

	/**
	 * The puller double.
	 *
	 * @var FederatedSharePuller&MockObject
	 */
	private FederatedSharePuller&MockObject $puller;

	/**
	 * Set up the doubles; the puller answers a login named "Wiki".
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->secrets = $this->createMock(SecretMapper::class);
		$this->suites = $this->createMock(EncryptionSuiteMapper::class);
		$this->types = $this->createMock(SecretTypeService::class);
		$this->puller = $this->createMock(FederatedSharePuller::class);
		$this->puller->method('pull')->willReturn([
			'typeId' => 'type-of-the-sender',
			'name' => 'Wiki',
			'url' => null,
			'key' => 'K',
			'login' => null,
			'additionalFields' => null,
		]);
	}//end setUp()

	/**
	 * The service under test.
	 *
	 * @return FederatedCopyService
	 */
	private function service(): FederatedCopyService {
		return new FederatedCopyService(puller: $this->puller, secretMapper: $this->secrets, suiteMapper: $this->suites, typeService: $this->types);
	}//end service()

	/**
	 * An inbound share for bob of copy c1.
	 *
	 * @return FederatedInbound
	 */
	private static function inbound(): FederatedInbound {
		$row = new FederatedInbound();
		$row->setRecipientUid('bob');
		$row->setSenderCloudId('alice@other.example');
		$row->setSecretId('c1');
		return $row;
	}//end inbound()

	/**
	 * A recipient without a vault gets no copy.
	 *
	 * @return void
	 */
	public function testARecipientWithoutAVaultGetsNoCopy(): void {
		$this->suites->method('findActiveByOwner')->willThrowException(new DoesNotExistException('none'));
		$this->secrets->expects($this->never())->method('insert');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('no_suite');
		$this->service()->pullNew(row: self::inbound());
	}//end testARecipientWithoutAVaultGetsNoCopy()

	/**
	 * A type of the sender this server does not know falls back to the default type.
	 *
	 * @return void
	 */
	public function testAnUnknownSenderTypeFallsBackToTheDefault(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-bob');
		$this->suites->method('findActiveByOwner')->willReturn($suite);
		$this->types->method('resolveTypeForSecret')->willReturnCallback(
			static fn (?string $typeId): string => $typeId === null ? 'type-login' : throw new InvalidArgumentException('Unknown secret type')
		);
		$this->secrets->method('insert')->willReturnArgument(0);

		$copy = $this->service()->pullNew(row: self::inbound());

		$this->assertSame('type-login', $copy->getTypeId());
		$this->assertTrue($copy->getReadOnly());
	}//end testAnUnknownSenderTypeFallsBackToTheDefault()

	/**
	 * A refresh of a copy that is gone, or that is not bob's read-only copy, is copy_missing.
	 *
	 * @return void
	 */
	public function testARefreshNeedsTheRecipientsReadOnlyCopy(): void {
		$writable = new Secret();
		$writable->setOwnerId('bob');
		$writable->setReadOnly(false);
		$someoneElses = new Secret();
		$someoneElses->setOwnerId('mallory');
		$someoneElses->setReadOnly(true);
		$this->secrets->method('findById')->willReturnOnConsecutiveCalls(
			$this->throwException(new DoesNotExistException('none')),
			$writable,
			$someoneElses
		);
		$this->secrets->expects($this->never())->method('update');
		$this->puller->expects($this->never())->method('pull');

		for ($i = 0; $i < 3; $i++) {
			try {
				$this->service()->refresh(row: self::inbound());
				$this->fail('Expected copy_missing');
			} catch (RuntimeException $exception) {
				$this->assertSame('copy_missing', $exception->getMessage());
			}
		}
	}//end testARefreshNeedsTheRecipientsReadOnlyCopy()

	/**
	 * Removing a copy that is already gone is not an error.
	 *
	 * @return void
	 */
	public function testRemovingAGoneCopyIsQuiet(): void {
		$this->secrets->method('findById')->willThrowException(new DoesNotExistException('none'));
		$this->secrets->expects($this->never())->method('delete');

		$this->service()->remove(row: self::inbound());
	}//end testRemovingAGoneCopyIsQuiet()
}//end class
