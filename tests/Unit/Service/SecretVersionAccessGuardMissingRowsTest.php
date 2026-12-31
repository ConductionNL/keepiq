<?php

/**
 * Unit tests for the missing-row paths of SecretVersionAccessGuard.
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
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretVersion;
use OCA\Keepiq\Db\SecretVersionMapper;
use OCA\Keepiq\Service\SecretVersionAccessGuard;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A version that does not exist is "not found"; a suite that does not exist
 * does not lock the version.
 */
#[CoversClass(SecretVersionAccessGuard::class)]
#[UsesClass(Secret::class)]
#[UsesClass(SecretVersion::class)]
final class SecretVersionAccessGuardMissingRowsTest extends TestCase {
	/**
	 * A missing version is refused as not found, without reading the secret.
	 *
	 * @return void
	 */
	public function testAMissingVersionIsNotFound(): void {
		$versions = $this->createMock(SecretVersionMapper::class);
		$versions->expects($this->once())->method('findById')->with('v-1')->willThrowException(new DoesNotExistException('gone'));
		$secrets = $this->createMock(SecretMapper::class);
		$secrets->expects($this->never())->method('findById');

		$guard = new SecretVersionAccessGuard(
			mapper: $versions,
			secretMapper: $secrets,
			suiteMapper: $this->createStub(EncryptionSuiteMapper::class),
		);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Version not found');
		$guard->requireReadableVersion(versionId: 'v-1', userId: 'alice');
	}//end testAMissingVersionIsNotFound()

	/**
	 * A version whose suite row is gone is served: only a revoked or
	 * compromised suite locks it.
	 *
	 * @return void
	 */
	public function testAVersionOnAMissingSuiteIsServed(): void {
		$version = new SecretVersion();
		$version->setSecretId('s-1');
		$version->setEncryptionSuiteId('suite-gone');

		$secret = new Secret();
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');
		$secret->setUseOnly(false);

		$versions = $this->createStub(SecretVersionMapper::class);
		$versions->method('findById')->willReturnMap([['v-1', $version]]);
		$secrets = $this->createStub(SecretMapper::class);
		$secrets->method('findById')->willReturnMap([['s-1', $secret]]);
		$suites = $this->createMock(EncryptionSuiteMapper::class);
		$suites->expects($this->once())->method('findById')->with('suite-gone')->willThrowException(new DoesNotExistException('gone'));

		$guard = new SecretVersionAccessGuard(mapper: $versions, secretMapper: $secrets, suiteMapper: $suites);

		$this->assertSame(expected: $version, actual: $guard->requireReadableVersion(versionId: 'v-1', userId: 'alice'));
	}//end testAVersionOnAMissingSuiteIsServed()
}//end class
