<?php

/**
 * Unit tests for how ExampleSetLoader installs a set through OpenRegister.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\ExampleSetLoader;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * The loader installs through OpenRegister's example-set service: start, run, read the status.
 */
#[AllowMockObjectsWithoutExpectations]
class ExampleSetLoaderInstallTest extends TestCase {
	/**
	 * Build the loader with OpenRegister enabled and the given service, or none.
	 *
	 * @param object|null $service The stand-in for OpenRegister's example-set service
	 *
	 * @return ExampleSetLoader
	 */
	private function loader(?object $service): ExampleSetLoader {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturnMap([['openregister', true]]);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturn($service !== null);
		$container->method('get')->willReturn($service);
		return new ExampleSetLoader($apps, $container);
	}//end loader()

	/**
	 * A stand-in for the service: start() answers $outcome, status() returns $run.
	 *
	 * @param string     $outcome What start() answers
	 * @param array|null $run     What status() returns
	 *
	 * @return object
	 */
	private function service(string $outcome, ?array $run): object {
		return new class($outcome, $run) {
			/**
			 * @var array<int, string>
			 */
			public array $calls = [];

			/**
			 * Constructor.
			 *
			 * @param string     $outcome What start() answers
			 * @param array|null $run     What status() returns
			 */
			public function __construct(private string $outcome, private ?array $run) {
			}

			/**
			 * Queue a run.
			 *
			 * @param string $action The action
			 * @param string $set    The set id
			 *
			 * @return array
			 */
			public function start(string $action, string $set): array {
				$this->calls[] = 'start:'.$action.':'.$set;
				return ['outcome' => $this->outcome, 'message' => 'A install of set "'.$set.'" is running, so this one was not started.', 'run' => null];
			}

			/**
			 * Perform the queued run.
			 *
			 * @param string $set The set id
			 *
			 * @return void
			 */
			public function runQueued(string $set): void {
				$this->calls[] = 'run:'.$set;
			}

			/**
			 * The last run.
			 *
			 * @param string $set The set id
			 *
			 * @return array|null
			 */
			public function status(string $set): ?array {
				$this->calls[] = 'status:'.$set;
				return $this->run;
			}
		};
	}//end service()

	/**
	 * The set is started, run in this request and read back with its passwords.
	 *
	 * @return void
	 */
	public function testInstallsThroughTheServiceAndHandsOutThePasswords(): void {
		$service = $this->service('queued', ['state' => 'done', 'ok' => true, 'result' => ['refusals' => []], 'passwords' => ['pieter' => 's3cret']]);

		$result = $this->loader($service)->load(ExampleSetLoader::SET_ZUIDDRECHT);

		$this->assertSame(['start:install:zuiddrecht', 'run:zuiddrecht', 'status:zuiddrecht'], $service->calls);
		$this->assertTrue($result['ok']);
		$this->assertSame(['pieter' => 's3cret'], $result['passwords']);
	}//end testInstallsThroughTheServiceAndHandsOutThePasswords()

	/**
	 * A refused set throws with the refusals.
	 *
	 * @return void
	 */
	public function testARefusedSetThrowsWithTheRefusals(): void {
		$service = $this->service('queued', ['state' => 'done', 'ok' => false, 'result' => ['refusals' => ['vault 1: no owner']]]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The set was refused: vault 1: no owner');
		$this->loader($service)->load(ExampleSetLoader::SET_ZUIDDRECHT);
	}//end testARefusedSetThrowsWithTheRefusals()

	/**
	 * A busy set passes on OpenRegister's own message and runs nothing.
	 *
	 * @return void
	 */
	public function testABusySetPassesOnWhy(): void {
		$service = $this->service('busy', null);

		try {
			$this->loader($service)->load(ExampleSetLoader::SET_ZUIDDRECHT);
			$this->fail('A busy set must not load.');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString('is running', $e->getMessage());
		}

		$this->assertSame(['start:install:zuiddrecht'], $service->calls);
	}//end testABusySetPassesOnWhy()

	/**
	 * A failed run throws with its message.
	 *
	 * @return void
	 */
	public function testAFailedRunThrows(): void {
		$service = $this->service('queued', ['state' => 'failed', 'ok' => false, 'message' => 'register missing']);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('register missing');
		$this->loader($service)->load(ExampleSetLoader::SET_ZUIDDRECHT);
	}//end testAFailedRunThrows()

	/**
	 * OpenRegister without the example-set service leaves the set unavailable.
	 *
	 * @return void
	 */
	public function testWithoutTheServiceTheSetIsUnavailable(): void {
		$this->assertFalse($this->loader(null)->isAvailable());
	}//end testWithoutTheServiceTheSetIsUnavailable()
}//end class
