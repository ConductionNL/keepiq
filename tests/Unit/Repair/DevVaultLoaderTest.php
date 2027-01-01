<?php

/**
 * Unit tests for DevVaultLoader.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Repair;

use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretListFilter;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Repair\DevVault;
use OCA\Keepiq\Repair\DevVaultLoader;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * Every dev seed starts from the dev user's active suite and secrets, and says what is missing when it cannot.
 *
 * @covers \OCA\Keepiq\Repair\DevVaultLoader
 * @covers \OCA\Keepiq\Repair\DevVault
 */
class DevVaultLoaderTest extends TestCase {
	/**
	 * A suite with an id.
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
	 * With a suite and secrets the loader returns the vault of the dev user.
	 *
	 * @return void
	 */
	public function testItLoadsTheDevUsersVault(): void {
		$suites = $this->createMock(EncryptionSuiteMapper::class);
		$suites->expects($this->once())->method('findActiveByOwner')->with('user', 'admin')->willReturn($this->suite('suite-1'));
		$secret = new Secret();
		$secrets = $this->createMock(SecretMapper::class);
		$secrets->expects($this->once())->method('findByOwner')->with(
			$this->callback(static fn (SecretListFilter $filter): bool => $filter->ownerType === 'user' && $filter->ownerId === 'admin')
		)->willReturn([$secret]);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->never())->method('info');

		$vault = (new DevVaultLoader(suiteMapper: $suites, secretMapper: $secrets))->load(output: $output, seedName: 'shares');

		$this->assertInstanceOf(DevVault::class, $vault);
		$this->assertSame(expected: 'suite-1', actual: $vault->suiteId);
		$this->assertSame(expected: [$secret], actual: $vault->secrets);
	}//end testItLoadsTheDevUsersVault()

	/**
	 * Without an active suite the loader says so, names the seed, and returns nothing.
	 *
	 * @return void
	 */
	public function testNoSuiteSkipsTheSeed(): void {
		$suites = $this->createStub(EncryptionSuiteMapper::class);
		$suites->method('findActiveByOwner')->willThrowException(new DoesNotExistException('none'));
		$secrets = $this->createMock(SecretMapper::class);
		$secrets->expects($this->never())->method('findByOwner');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Keepiq: no dev EncryptionSuite, skipping shares');

		$vault = (new DevVaultLoader(suiteMapper: $suites, secretMapper: $secrets))->load(output: $output, seedName: 'shares');

		$this->assertNull($vault);
	}//end testNoSuiteSkipsTheSeed()

	/**
	 * With a suite but no secrets the loader says so, names the seed, and returns nothing.
	 *
	 * @return void
	 */
	public function testNoSecretsSkipsTheSeed(): void {
		$suites = $this->createStub(EncryptionSuiteMapper::class);
		$suites->method('findActiveByOwner')->willReturn($this->suite('suite-1'));
		$secrets = $this->createStub(SecretMapper::class);
		$secrets->method('findByOwner')->willReturn([]);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Keepiq: no dev secrets, skipping delegations');

		$vault = (new DevVaultLoader(suiteMapper: $suites, secretMapper: $secrets))->load(output: $output, seedName: 'delegations');

		$this->assertNull($vault);
	}//end testNoSecretsSkipsTheSeed()
}//end class
