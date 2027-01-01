<?php

/**
 * Unit tests for the choices and refusals of ExampleSetLoader.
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

use OCA\Keepiq\Service\ExampleSetLoader;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * The example set loader offers one set and refuses what it cannot install.
 */
#[AllowMockObjectsWithoutExpectations]
class ExampleSetLoaderChoicesTest extends TestCase {
	/**
	 * Build the loader with OpenRegister enabled or not.
	 *
	 * @param boolean $enabled Whether OpenRegister is enabled
	 *
	 * @return ExampleSetLoader
	 */
	private function loader(bool $enabled): ExampleSetLoader {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturnMap([['openregister', $enabled]]);
		return new ExampleSetLoader($apps, $this->createStub(ContainerInterface::class));
	}//end loader()

	/**
	 * The only choice is the Zuiddrecht set.
	 *
	 * @return void
	 */
	public function testTheOnlyChoiceIsZuiddrecht(): void {
		$choices = $this->loader(true)->listChoices();

		$this->assertCount(1, $choices);
		$this->assertSame(ExampleSetLoader::SET_ZUIDDRECHT, $choices[0]['id']);
	}//end testTheOnlyChoiceIsZuiddrecht()

	/**
	 * Without OpenRegister the set is unavailable and loading is refused.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegisterTheSetIsUnavailable(): void {
		$loader = $this->loader(false);

		$this->assertFalse($loader->isAvailable());
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Enable it first');
		$loader->load(ExampleSetLoader::SET_ZUIDDRECHT);
	}//end testWithoutOpenRegisterTheSetIsUnavailable()

	/**
	 * An unknown set is refused before anything else.
	 *
	 * @return void
	 */
	public function testAnUnknownSetIsRefused(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Unknown example set: nope');
		$this->loader(true)->load('nope');
	}//end testAnUnknownSetIsRefused()
}//end class
