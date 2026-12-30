<?php

/**
 * Unit tests for SettingsControllerFactory.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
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

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\SettingsController;
use OCA\Keepiq\Controller\SettingsControllerFactory;
use OCA\Keepiq\Service\AdminAreaAuthorizer;
use OCA\Keepiq\Service\SettingsService;
use OCA\Keepiq\Service\TwoFactorGate;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The factory builds the settings controller from the container and asks it for each service it needs.
 *
 * @covers \OCA\Keepiq\Controller\SettingsControllerFactory
 */
class SettingsControllerFactoryTest extends TestCase {
	/**
	 * Invoking the factory returns a controller and fetches exactly the five services by class.
	 *
	 * @return void
	 */
	public function testItBuildsTheControllerFromTheContainer(): void {
		$services = [
			IRequest::class => $this->createMock(IRequest::class),
			SettingsService::class => $this->createMock(SettingsService::class),
			IUserSession::class => $this->createMock(IUserSession::class),
			AdminAreaAuthorizer::class => $this->createMock(AdminAreaAuthorizer::class),
			TwoFactorGate::class => $this->createMock(TwoFactorGate::class),
		];
		$asked = [];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($services, &$asked): object {
				$asked[] = $id;
				return $services[$id];
			}
		);

		$controller = (new SettingsControllerFactory())($container);

		$this->assertInstanceOf(SettingsController::class, $controller);
		$this->assertEqualsCanonicalizing(expected: array_keys($services), actual: $asked);
	}//end testItBuildsTheControllerFromTheContainer()
}//end class
