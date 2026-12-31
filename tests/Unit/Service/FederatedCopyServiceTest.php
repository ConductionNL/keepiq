<?php

/**
 * Keepiq FederatedCopyService Test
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
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\FederatedInbound;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRowWindow;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Service\FederatedCopyService;
use OCA\Keepiq\Service\FederatedSharePuller;
use OCA\Keepiq\Service\SecretTypeService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The local read-only copy of a federated share: made, refreshed and removed.
 */
#[CoversClass(FederatedCopyService::class)]
#[UsesClass(EncryptionSuite::class)]
#[UsesClass(FederatedInbound::class)]
#[UsesClass(Secret::class)]
#[UsesClass(SecretRowWindow::class)]
#[UsesTrait(StringPrimaryKey::class)]
class FederatedCopyServiceTest extends TestCase {

	/**
	 * The puller.
	 *
	 * @var FederatedSharePuller&MockObject
	 */
	private FederatedSharePuller&MockObject $puller;

	/**
	 * The secret mapper.
	 *
	 * @var SecretMapper&MockObject
	 */
	private SecretMapper&MockObject $secrets;

	/**
	 * The suite mapper.
	 *
	 * @var EncryptionSuiteMapper&MockObject
	 */
	private EncryptionSuiteMapper&MockObject $suites;

	/**
	 * The type service.
	 *
	 * @var SecretTypeService&MockObject
	 */
	private SecretTypeService&MockObject $types;

	/**
	 * The service under test.
	 *
	 * @var FederatedCopyService
	 */
	private FederatedCopyService $service;

	/**
	 * Build the service over mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->puller  = $this->createMock(type: FederatedSharePuller::class);
		$this->secrets = $this->createMock(type: SecretMapper::class);
		$this->suites  = $this->createMock(type: EncryptionSuiteMapper::class);
		$this->types   = $this->createMock(type: SecretTypeService::class);
		$this->service = new FederatedCopyService(
			puller: $this->puller,
			secretMapper: $this->secrets,
			suiteMapper: $this->suites,
			typeService: $this->types
		);
	}//end setUp()

	/**
	 * An inbound row for a recipient, optionally pointing at a copy.
	 *
	 * @param string|null $secretId The copy's ID
	 *
	 * @return FederatedInbound
	 */
	private function row(?string $secretId=null): FederatedInbound {
		$row = new FederatedInbound();
		$row->setRecipientUid('alice');
		$row->setSenderCloudId('bob@remote.example');
		$row->setSecretId($secretId);

		return $row;
	}//end row()

	/**
	 * What the puller answers for a share.
	 *
	 * @param string $name The secret's name
	 *
	 * @return array<string, mixed>
	 */
	private function answer(string $name='Wifi'): array {
		return [
			'typeId'           => 'password',
			'name'             => $name,
			'url'              => 'https://wifi.example',
			'key'              => 'sealed-key',
			'login'            => 'sealed-login',
			'additionalFields' => 'sealed-fields',
			'totp'             => null,
			'passkeys'         => null,
		];
	}//end answer()

	/**
	 * A pulled share becomes a read-only copy owned by the recipient, in their active suite.
	 *
	 * @return void
	 */
	public function testPullNewInsertsAReadOnlyCopyForTheRecipient(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$this->puller->method('pull')->willReturn($this->answer());
		$this->suites->expects($this->once())->method('findActiveByOwner')->with('user', 'alice')->willReturn($suite);
		$this->types->method('resolveTypeForSecret')->with('password', 'alice')->willReturn('type-password');
		$this->secrets->expects($this->once())->method('insert')->willReturnArgument(0);

		$copy = $this->service->pullNew($this->row());

		$this->assertSame(expected: 'alice', actual: $copy->getOwnerId());
		$this->assertSame(expected: 'user', actual: $copy->getOwnerType());
		$this->assertSame(expected: 'suite-1', actual: $copy->getEncryptionSuiteId());
		$this->assertSame(expected: 'type-password', actual: $copy->getTypeId());
		$this->assertTrue(condition: $copy->getReadOnly());
		$this->assertSame(expected: 'bob@remote.example', actual: $copy->getFederatedSource());
		$this->assertNull(actual: $copy->getFolderId());
		$this->assertSame(expected: 'Wifi', actual: $copy->getName());
		$this->assertSame(expected: 'sealed-key', actual: $copy->getKey());
	}//end testPullNewInsertsAReadOnlyCopyForTheRecipient()

	/**
	 * A recipient without an active suite cannot receive a copy, and nothing is stored.
	 *
	 * @return void
	 */
	public function testPullNewRefusesWhenTheRecipientHasNoSuite(): void {
		$this->puller->method('pull')->willReturn($this->answer());
		$this->suites->method('findActiveByOwner')->willThrowException(new DoesNotExistException(''));
		$this->secrets->expects($this->never())->method('insert');

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'no_suite');

		$this->service->pullNew($this->row());
	}//end testPullNewRefusesWhenTheRecipientHasNoSuite()

	/**
	 * An unknown type falls back to the default type for the recipient.
	 *
	 * @return void
	 */
	public function testPullNewFallsBackToTheDefaultTypeWhenTheTypeIsUnknown(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$this->puller->method('pull')->willReturn($this->answer());
		$this->suites->method('findActiveByOwner')->willReturn($suite);
		$this->types->method('resolveTypeForSecret')->willReturnCallback(
			static function (?string $typeId, string $userId): string {
				if ($typeId !== null) {
					throw new InvalidArgumentException('unknown type');
				}

				return 'type-default';
			}
		);
		$this->secrets->method('insert')->willReturnArgument(0);

		$copy = $this->service->pullNew($this->row());

		$this->assertSame(expected: 'type-default', actual: $copy->getTypeId());
	}//end testPullNewFallsBackToTheDefaultTypeWhenTheTypeIsUnknown()

	/**
	 * A refresh overwrites the copy's content with the newly pulled share.
	 *
	 * @return void
	 */
	public function testRefreshOverwritesTheCopyWithTheNewAnswer(): void {
		$copy = new Secret();
		$copy->setOwnerId('alice');
		$copy->setReadOnly(true);
		$copy->setName('Old name');
		$this->secrets->method('findById')->with('copy-1')->willReturn($copy);
		$this->puller->method('pull')->willReturn($this->answer(name: 'New name'));
		$this->secrets->expects($this->once())->method('update')->with($copy)->willReturnArgument(0);

		$result = $this->service->refresh($this->row(secretId: 'copy-1'));

		$this->assertSame(expected: 'New name', actual: $result->getName());
		$this->assertSame(expected: 'sealed-key', actual: $result->getKey());
	}//end testRefreshOverwritesTheCopyWithTheNewAnswer()

	/**
	 * A row whose copy is gone cannot be refreshed.
	 *
	 * @return void
	 */
	public function testRefreshReportsAMissingCopy(): void {
		$this->secrets->method('findById')->willThrowException(new DoesNotExistException(''));
		$this->secrets->expects($this->never())->method('update');

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'copy_missing');

		$this->service->refresh($this->row(secretId: 'copy-1'));
	}//end testRefreshReportsAMissingCopy()

	/**
	 * A secret that is not the recipient's read-only copy is never touched.
	 *
	 * @return void
	 */
	public function testRefreshRefusesASecretThatIsNotTheRecipientsReadOnlyCopy(): void {
		$other = new Secret();
		$other->setOwnerId('mallory');
		$other->setReadOnly(true);
		$writable = new Secret();
		$writable->setOwnerId('alice');
		$writable->setReadOnly(false);
		$this->secrets->method('findById')->willReturnOnConsecutiveCalls($other, $writable);
		$this->secrets->expects($this->never())->method('update');

		foreach (['other owner', 'writable'] as $case) {
			try {
				$this->service->refresh($this->row(secretId: 'copy-1'));
				$this->fail(message: 'Expected copy_missing for '.$case);
			} catch (RuntimeException $e) {
				$this->assertSame(expected: 'copy_missing', actual: $e->getMessage());
			}
		}
	}//end testRefreshRefusesASecretThatIsNotTheRecipientsReadOnlyCopy()

	/**
	 * Removing deletes the recipient's copy.
	 *
	 * @return void
	 */
	public function testRemoveDeletesTheCopy(): void {
		$copy = new Secret();
		$copy->setOwnerId('alice');
		$copy->setReadOnly(true);
		$this->secrets->method('findById')->willReturn($copy);
		$this->secrets->expects($this->once())->method('delete')->with($copy);

		$this->service->remove($this->row(secretId: 'copy-1'));
	}//end testRemoveDeletesTheCopy()

	/**
	 * Removing a copy that is already gone is not an error.
	 *
	 * @return void
	 */
	public function testRemoveIgnoresACopyThatIsAlreadyGone(): void {
		$this->secrets->method('findById')->willThrowException(new DoesNotExistException(''));
		$this->secrets->expects($this->never())->method('delete');

		$this->service->remove($this->row(secretId: 'copy-1'));
		$this->addToAssertionCount(count: 1);
	}//end testRemoveIgnoresACopyThatIsAlreadyGone()
}
