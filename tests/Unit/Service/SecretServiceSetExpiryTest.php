<?php

/**
 * SecretService per-secret expiry tests (rotation-expiry-policies).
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

use DateTime;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\FolderOwnershipGuard;
use OCA\Keepiq\Service\LinkShareService;
use OCA\Keepiq\Service\MigrationService;
use OCA\Keepiq\Service\SecretService;
use OCA\Keepiq\Service\SecretTypeService;
use OCA\Keepiq\Service\ShareSaveRequiredGuard;
use OCA\Keepiq\Service\ViewOnlyCopyGuard;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The per-secret expiry: the owner sets it without touching the ciphertext or
 * key_updated_at, and nobody else can set it.
 *
 * @spec openspec/specs/rotation-expiry-policies/spec.md#requirement-per-secret-expiry-without-ciphertext-change
 */
class SecretServiceSetExpiryTest extends TestCase {

	/**
	 * @var SecretMapper&Stub
	 */
	private SecretMapper&MockObject $mapper;

	/**
	 * @var EncryptionSuiteMapper&MockObject
	 */
	private EncryptionSuiteMapper&Stub $suiteMapper;

	/**
	 * The service under test.
	 *
	 * @var SecretService
	 */
	private SecretService $service;

	/**
	 * Wire the service over mocks, as SecretServiceFolderOwnershipTest does.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(SecretMapper::class);
		$this->suiteMapper = $this->createStub(EncryptionSuiteMapper::class);
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setStatus('active');
		$this->suiteMapper->method('findActiveByOwner')->willReturn($suite);

		$typeService = $this->createStub(SecretTypeService::class);
		$typeService->method('resolveTypeForSecret')->willReturn('login-id');
		$migrationService = $this->createStub(MigrationService::class);
		$migrationService->method('isWriteLocked')->willReturn(false);

		$aliceFolder = new Folder();
		$aliceFolder->setId('folder-alice');
		$aliceFolder->setName('Private');
		$aliceFolder->setOwnerType('user');
		$aliceFolder->setOwnerId('alice');
		$folderMapper = $this->createStub(FolderMapper::class);
		$folderMapper->method('findById')->willReturnCallback(
			static function (string $id) use ($aliceFolder): Folder {
				if ($id === 'folder-alice') {
					return $aliceFolder;
				}

				throw new DoesNotExistException('Folder not found');
			}
		);

		// Positional on purpose: the guard is the constructor's last argument.
		$this->service = new SecretService(
			$this->mapper,
			$typeService,
			$this->suiteMapper,
			$migrationService,
			$this->createStub(LinkShareService::class),
			$this->createStub(LoggerInterface::class),
			$this->createStub(\OCP\IDBConnection::class),
			$this->createStub(ViewOnlyCopyGuard::class),
			$this->createStub(ShareSaveRequiredGuard::class),
			null,
			null,
			null,
			null,
			null,
			null,
			null,
			null,
			null,
			new AuditEventFactory(),
			new FolderOwnershipGuard($folderMapper),
		);
	}//end setUp()

	/**
	 * A secret owned by bob with a key last changed on 1 October.
	 *
	 * @return Secret
	 */
	private function bobsSecret(): Secret {
		$secret = new Secret();
		$secret->setId('secret-bob');
		$secret->setName('Bob mail');
		$secret->setKey('CIPHERTEXT');
		$secret->setOwnerType('user');
		$secret->setOwnerId('bob');
		$secret->setEncryptionSuiteId('suite-1');
		$secret->setKeyUpdatedAt(new DateTime('2026-10-01T09:00:00+00:00'));
		$secret->setUpdatedAt(new DateTime('2026-10-01T09:00:00+00:00'));
		return $secret;
	}//end bobsSecret()

	/**
	 * The owner sets an expiry: it is stored, the key and key_updated_at stay as they were.
	 *
	 * @return void
	 */
	public function testTheOwnerSetsAnExpiryWithoutTouchingTheKey(): void {
		$this->mapper->method('findById')->willReturn($this->bobsSecret());
		$this->mapper->method('advanceVersion')->willReturn(1);
		$stored = [];
		$this->mapper->expects($this->once())->method('update')->willReturnCallback(
			static function (Secret $secret) use (&$stored): Secret {
				$stored[] = clone $secret;
				return $secret;
			}
		);

		$when = new DateTime('2027-01-31T00:00:00+00:00');
		$this->service->setExpiry(id: 'secret-bob', expiresAt: $when, userId: 'bob');

		$row = $stored[0];
		$this->assertEquals($when, $row->getExpiresAt());
		$this->assertSame('CIPHERTEXT', $row->getKey());
		$this->assertEquals(new DateTime('2026-10-01T09:00:00+00:00'), $row->getKeyUpdatedAt());
	}//end testTheOwnerSetsAnExpiryWithoutTouchingTheKey()

	/**
	 * Alice cannot set an expiry on bob's secret, and nothing is stored.
	 *
	 * @return void
	 */
	public function testAnotherUserCannotSetAnExpiry(): void {
		$this->mapper->method('findById')->willReturn($this->bobsSecret());
		$this->mapper->expects($this->never())->method('update');
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(ForbiddenException::class);
		$this->service->setExpiry(id: 'secret-bob', expiresAt: new DateTime('2027-01-31T00:00:00+00:00'), userId: 'alice');
	}//end testAnotherUserCannotSetAnExpiry()
}//end class
