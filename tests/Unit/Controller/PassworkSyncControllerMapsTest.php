<?php

/**
 * Unit tests for the vault and item map endpoints of PassworkSyncController.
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

use OCA\Keepiq\Controller\PassworkSyncController;
use OCA\Keepiq\Db\PassworkItemMap;
use OCA\Keepiq\Db\PassworkVaultMap;
use OCA\Keepiq\Service\Passwork\PassworkCallProxy;
use OCA\Keepiq\Service\Passwork\PassworkSyncMaps;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The signed-in user's Passwork vault and item maps.
 */
#[AllowMockObjectsWithoutExpectations]
class PassworkSyncControllerMapsTest extends TestCase {
	/**
	 * @var PassworkSyncMaps&MockObject
	 */
	private $maps;

	/**
	 * Build the controller for user "ruben" with a request carrying the given parameters.
	 *
	 * @param array<string, mixed> $params The request parameters
	 *
	 * @return PassworkSyncController
	 */
	private function controller(array $params = []): PassworkSyncController {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('ruben');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(fn (string $key, mixed $default = null): mixed => $params[$key] ?? $default);
		$this->maps = $this->createMock(PassworkSyncMaps::class);
		return new PassworkSyncController($request, $session, $this->createStub(PassworkCallProxy::class), $this->maps);
	}//end controller()

	/**
	 * The vault maps and item maps come back as a results list for the signed-in user.
	 *
	 * @return void
	 */
	public function testListsAreAnsweredAsResults(): void {
		$controller = $this->controller();
		$this->maps->expects($this->once())->method('vaultMaps')->with('ruben')->willReturn([['id' => 'v-1']]);
		$this->maps->expects($this->once())->method('itemMaps')->with('ruben', 'v-1')->willReturn([['id' => 'i-1']]);

		$this->assertSame(['results' => [['id' => 'v-1']]], $controller->vaults()->getData());
		$this->assertSame(['results' => [['id' => 'i-1']]], $controller->items('v-1')->getData());
	}//end testListsAreAnsweredAsResults()

	/**
	 * Saving a vault map passes the team folder and the parsed enabled flag.
	 *
	 * @return void
	 */
	public function testSavingAVaultMapParsesTheEnabledFlag(): void {
		$controller = $this->controller(['enabled' => 'false']);
		$saved = new PassworkVaultMap();
		$saved->setId('v-1');
		$this->maps->expects($this->once())->method('saveVaultMap')
			->with('ruben', 'pw-1', ['teamFolderId' => 'tf-1', 'enabled' => false])
			->willReturn($saved);

		$response = $controller->saveVault('pw-1', 'tf-1');
		$this->assertSame(200, $response->getStatus());
		$this->assertSame('v-1', $response->getData()['id']);
	}//end testSavingAVaultMapParsesTheEnabledFlag()

	/**
	 * Saving an item map answers with the saved map.
	 *
	 * @return void
	 */
	public function testSavingAnItemMapAnswersWithTheMap(): void {
		$controller = $this->controller();
		$saved = new PassworkItemMap();
		$saved->setId('i-1');
		$this->maps->expects($this->once())->method('saveItemMap')
			->with('ruben', 'pw-i', ['vaultMapId' => 'v-1', 'secretId' => 's-1', 'fingerprint' => 'f', 'attachments' => []])
			->willReturn($saved);

		$this->assertSame('i-1', $controller->saveItem('pw-i', 'v-1', 's-1', 'f')->getData()['id']);
	}//end testSavingAnItemMapAnswersWithTheMap()
}//end class
