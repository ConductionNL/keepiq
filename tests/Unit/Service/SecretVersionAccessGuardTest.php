<?php

/**
 * Unit tests for SecretVersionAccessGuard: who may read a secret's versions.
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
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretVersion;
use OCA\Keepiq\Db\SecretVersionMapper;
use OCA\Keepiq\Service\SecretVersionAccessGuard;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/changes/secret-version-history/specs/secret-version-history/spec.md
 */
#[AllowMockObjectsWithoutExpectations]
class SecretVersionAccessGuardTest extends TestCase {
	private SecretVersionMapper&Stub $versions;
	private SecretMapper&Stub $secrets;
	private EncryptionSuiteMapper&MockObject $suites;
	private SecretVersionAccessGuard $guard;

	protected function setUp(): void {
		$this->versions = $this->createStub(SecretVersionMapper::class);
		$this->secrets = $this->createStub(SecretMapper::class);
		$this->suites = $this->createMock(EncryptionSuiteMapper::class);
		$this->guard = new SecretVersionAccessGuard($this->versions, $this->secrets, $this->suites);
	}//end setUp()

	private function secret(string $ownerType = 'user', string $ownerId = 'alice', bool $useOnly = false): Secret {
		$secret = new Secret();
		$secret->setOwnerType($ownerType);
		$secret->setOwnerId($ownerId);
		$secret->setUseOnly($useOnly);
		return $secret;
	}//end secret()

	private function version(?string $suiteId = null): SecretVersion {
		$version = new SecretVersion();
		$version->setSecretId('secret-1');
		$version->setEncryptionSuiteId($suiteId);
		return $version;
	}//end version()

	public function testIsOwnedForTheUserWhoOwnsIt(): void {
		$this->secrets->method('findById')->willReturn($this->secret());
		$this->assertTrue($this->guard->isOwned('secret-1', 'alice'));
	}//end testIsOwnedForTheUserWhoOwnsIt()

	public function testIsNotOwnedByAnotherUser(): void {
		$this->secrets->method('findById')->willReturn($this->secret());
		$this->assertFalse($this->guard->isOwned('secret-1', 'bob'));
	}//end testIsNotOwnedByAnotherUser()

	public function testIsNotOwnedWhenTheOwnerIsNotAUser(): void {
		$this->secrets->method('findById')->willReturn($this->secret(ownerType: 'application', ownerId: 'alice'));
		$this->assertFalse($this->guard->isOwned('secret-1', 'alice'));
	}//end testIsNotOwnedWhenTheOwnerIsNotAUser()

	public function testIsNotOwnedWhenTheSecretIsMissing(): void {
		$this->secrets->method('findById')->willThrowException(new DoesNotExistException('gone'));
		$this->assertFalse($this->guard->isOwned('secret-1', 'alice'));
	}//end testIsNotOwnedWhenTheSecretIsMissing()

	public function testReturnsTheVersionToItsOwner(): void {
		$version = $this->version();
		$this->versions->method('findById')->willReturn($version);
		$this->secrets->method('findById')->willReturn($this->secret());

		$this->assertSame($version, $this->guard->requireReadableVersion('v1', 'alice'));
	}//end testReturnsTheVersionToItsOwner()

	public function testReportsAMissingVersionAsNotFound(): void {
		$this->versions->method('findById')->willThrowException(new DoesNotExistException('gone'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Version not found');
		$this->guard->requireReadableVersion('v1', 'alice');
	}//end testReportsAMissingVersionAsNotFound()

	public function testReportsAnotherUsersVersionAsNotFound(): void {
		$this->versions->method('findById')->willReturn($this->version());
		$this->secrets->method('findById')->willReturn($this->secret());

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Version not found');
		$this->guard->requireReadableVersion('v1', 'mallory');
	}//end testReportsAnotherUsersVersionAsNotFound()

	public function testRefusesVersionsOfAUseOnlyCopy(): void {
		$this->versions->method('findById')->willReturn($this->version());
		$this->secrets->method('findById')->willReturn($this->secret(useOnly: true));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('use-only copy are not available');
		$this->guard->requireReadableVersion('v1', 'alice');
	}//end testRefusesVersionsOfAUseOnlyCopy()

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function suiteStatuses(): array {
		return [
			'revoked' => ['revoked', true],
			'compromised' => ['compromised', true],
			'active' => ['active', false],
		];
	}//end suiteStatuses()

	#[DataProvider('suiteStatuses')]
	public function testLocksAVersionWhoseSuiteWasRevokedOrCompromised(string $status, bool $locked): void {
		$suite = new EncryptionSuite();
		$suite->setStatus($status);
		$version = $this->version('suite-1');
		$this->versions->method('findById')->willReturn($version);
		$this->secrets->method('findById')->willReturn($this->secret());
		$this->suites->method('findById')->with('suite-1')->willReturn($suite);

		if ($locked === true) {
			$this->expectException(InvalidArgumentException::class);
			$this->expectExceptionMessage('encryption suite was revoked');
		}

		$this->assertSame($version, $this->guard->requireReadableVersion('v1', 'alice'));
	}//end testLocksAVersionWhoseSuiteWasRevokedOrCompromised()

	public function testAMissingSuiteDoesNotLockTheVersion(): void {
		$version = $this->version('suite-1');
		$this->versions->method('findById')->willReturn($version);
		$this->secrets->method('findById')->willReturn($this->secret());
		$this->suites->method('findById')->willThrowException(new DoesNotExistException('gone'));

		$this->assertSame($version, $this->guard->requireReadableVersion('v1', 'alice'));
	}//end testAMissingSuiteDoesNotLockTheVersion()

	public function testAVersionWithoutASuiteIsNeverLocked(): void {
		$version = $this->version('');
		$this->versions->method('findById')->willReturn($version);
		$this->secrets->method('findById')->willReturn($this->secret());
		$this->suites->expects($this->never())->method('findById');

		$this->assertSame($version, $this->guard->requireReadableVersion('v1', 'alice'));
	}//end testAVersionWithoutASuiteIsNeverLocked()
}//end class
