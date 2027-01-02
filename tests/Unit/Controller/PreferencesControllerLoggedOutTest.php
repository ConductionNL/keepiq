<?php

/**
 * Unit tests for PreferencesController without a session.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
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

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\PreferencesController;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Storing a preference without a session is refused with 401.
 */
#[CoversClass(PreferencesController::class)]
final class PreferencesControllerLoggedOutTest extends TestCase {
	/**
	 * No user, no write.
	 *
	 * @return void
	 */
	public function testSetPreferenceWithoutAUserIsUnauthorized(): void {
		$config = $this->createMock(IConfig::class);
		$config->expects($this->never())->method($this->anything());
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn(null);

		$controller = new PreferencesController(request: $this->createStub(IRequest::class), config: $config, userSession: $session);
		$response = $controller->setPreference(key: 'theme', value: 'dark');

		$this->assertSame(expected: Http::STATUS_UNAUTHORIZED, actual: $response->getStatus());
		$this->assertSame(expected: ['message' => 'Not logged in'], actual: $response->getData());
	}//end testSetPreferenceWithoutAUserIsUnauthorized()
}//end class
