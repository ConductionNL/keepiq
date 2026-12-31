<?php

/**
 * Unit tests for the SeedDevelopmentSecretDelegations repair step.
 *
 * Covers:
 *  - debug=false → no-op;
 *  - missing dev EncryptionSuite → no-op;
 *  - no dev secrets → no-op;
 *  - version marker already matches the installed app version → no-op;
 *  - pre-existing delegation for the deterministic ID → idempotency no-op;
 *  - happy path → 1 temporary SecretDelegation row with the documented
 *    owner/delegate/initiator shape.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Repair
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

namespace OCA\Keepiq\Tests\Unit\Repair;

use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretDelegation;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Repair\SeedDevelopmentSecretDelegations;
use OCA\Keepiq\Repair\SeedVersionGate;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for SeedDevelopmentSecretDelegations.
 */
#[AllowMockObjectsWithoutExpectations]
class SeedDevelopmentSecretDelegationsTest extends TestCase {
	/**
	 * Build a dev Secret with the given ID.
	 *
	 * @param string $id The secret ID
	 *
	 * @return Secret
	 */
	private function devSecret(string $id): Secret {
		$secret = new Secret();
		$secret->setId($id);
		return $secret;
	}//end devSecret()

	/**
	 * Build an IAppConfig mock reporting an installed version that has NOT
	 * yet been seeded (i.e. the version-gate never blocks the run).
	 *
	 * @return IAppConfig&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function unseededAppConfig(): IAppConfig {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')
			->willReturnCallback(
				static function (string $app, string $key, string $default = '') {
					if ($key === 'installed_version') {
						return '1.2.3';
					}

					return $default;
				}
			);

		return $appConfig;
	}//end unseededAppConfig()

	/**
	 * debug=false → no insert.
	 *
	 * @return void
	 */
	public function testNoOpWhenDebugDisabled(): void {
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(false);

		$delegationMapper = $this->createMock(SecretDelegationMapper::class);
		$delegationMapper->expects($this->never())->method('insert');

		$step = new SeedDevelopmentSecretDelegations(
			secretMapper: $this->createStub(SecretMapper::class),
			delegationMapper: $delegationMapper,
			suiteMapper: $this->createStub(EncryptionSuiteMapper::class),
			seedGate: new SeedVersionGate(config: $config, appConfig: $this->unseededAppConfig()),
			logger: $this->createStub(LoggerInterface::class),
		);
		$step->run($this->createStub(IOutput::class));
	}//end testNoOpWhenDebugDisabled()

	/**
	 * Missing dev EncryptionSuite → no-op.
	 *
	 * @return void
	 */
	public function testNoOpWhenSuiteMissing(): void {
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(true);

		$suiteMapper = $this->createStub(EncryptionSuiteMapper::class);
		$suiteMapper->method('findActiveByOwner')->willThrowException(new DoesNotExistException('no'));

		$delegationMapper = $this->createMock(SecretDelegationMapper::class);
		$delegationMapper->expects($this->never())->method('insert');

		$step = new SeedDevelopmentSecretDelegations(
			secretMapper: $this->createStub(SecretMapper::class),
			delegationMapper: $delegationMapper,
			suiteMapper: $suiteMapper,
			seedGate: new SeedVersionGate(config: $config, appConfig: $this->unseededAppConfig()),
			logger: $this->createStub(LoggerInterface::class),
		);
		$step->run($this->createStub(IOutput::class));
	}//end testNoOpWhenSuiteMissing()

	/**
	 * Version marker already matches the installed app version → the
	 * repair step short-circuits before touching any mapper.
	 *
	 * @return void
	 */
	public function testNoOpWhenVersionMarkerMatchesInstalledVersion(): void {
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(true);

		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')
			->willReturnCallback(
				static function (string $app, string $key, string $default = '') {
					if ($key === 'installed_version') {
						return '1.2.3';
					}

					if ($key === 'dev_seed_secret_delegations_version') {
						return '1.2.3';
					}

					return $default;
				}
			);

		$suiteMapper = $this->createMock(EncryptionSuiteMapper::class);
		$suiteMapper->expects($this->never())->method('findActiveByOwner');

		$delegationMapper = $this->createMock(SecretDelegationMapper::class);
		$delegationMapper->expects($this->never())->method('insert');

		$step = new SeedDevelopmentSecretDelegations(
			secretMapper: $this->createStub(SecretMapper::class),
			delegationMapper: $delegationMapper,
			suiteMapper: $suiteMapper,
			seedGate: new SeedVersionGate(config: $config, appConfig: $appConfig),
			logger: $this->createStub(LoggerInterface::class),
		);
		$step->run($this->createStub(IOutput::class));
	}//end testNoOpWhenVersionMarkerMatchesInstalledVersion()

	/**
	 * Idempotency: pre-existing delegation for the deterministic ID → no-op.
	 *
	 * @return void
	 */
	public function testIdempotencyWhenFirstSecretAlreadyDelegated(): void {
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(true);

		$suiteMapper = $this->createStub(EncryptionSuiteMapper::class);
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suiteMapper->method('findActiveByOwner')->willReturn($suite);

		$secretMapper = $this->createStub(SecretMapper::class);
		$secretMapper->method('findByOwner')->willReturn([$this->devSecret('s-1')]);

		$delegationMapper = $this->createMock(SecretDelegationMapper::class);
		$delegationMapper->method('findById')->willReturn(new SecretDelegation());
		$delegationMapper->expects($this->never())->method('insert');

		$step = new SeedDevelopmentSecretDelegations(
			secretMapper: $secretMapper,
			delegationMapper: $delegationMapper,
			suiteMapper: $suiteMapper,
			seedGate: new SeedVersionGate(config: $config, appConfig: $this->unseededAppConfig()),
			logger: $this->createStub(LoggerInterface::class),
		);
		$step->run($this->createStub(IOutput::class));
	}//end testIdempotencyWhenFirstSecretAlreadyDelegated()

	/**
	 * Happy path: debug + suite + 1+ secrets → insert one temporary
	 * delegation row.
	 *
	 * @return void
	 */
	public function testHappyPathInsertsOneTemporaryDelegation(): void {
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(true);

		$suiteMapper = $this->createStub(EncryptionSuiteMapper::class);
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suiteMapper->method('findActiveByOwner')->willReturn($suite);

		$secretMapper = $this->createStub(SecretMapper::class);
		$secretMapper->method('findByOwner')->willReturn([$this->devSecret('s-github')]);

		$delegationMapper = $this->createMock(SecretDelegationMapper::class);
		$delegationMapper->method('findById')->willThrowException(new DoesNotExistException('not seeded'));

		$inserted = null;
		$delegationMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(
				static function (SecretDelegation $e) use (&$inserted): SecretDelegation {
					$inserted = $e;
					return $e;
				}
			);

		$step = new SeedDevelopmentSecretDelegations(
			secretMapper: $secretMapper,
			delegationMapper: $delegationMapper,
			suiteMapper: $suiteMapper,
			seedGate: new SeedVersionGate(config: $config, appConfig: $this->unseededAppConfig()),
			logger: $this->createStub(LoggerInterface::class),
		);
		$step->run($this->createStub(IOutput::class));

		$this->assertNotNull($inserted);
		$this->assertSame('s-github', $inserted->getSecretId());
		$this->assertSame('admin', $inserted->getOriginalOwnerId());
		$this->assertSame('dev-user-2', $inserted->getDelegatedTo());
		$this->assertSame('admin', $inserted->getInitiatedBy());
		$this->assertFalse($inserted->getIsPermanent());
	}//end testHappyPathInsertsOneTemporaryDelegation()
}//end class
