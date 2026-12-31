<?php

/**
 * Unit tests for DepositFoldersController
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

use OCA\Keepiq\Controller\DepositFoldersController;
use OCA\Keepiq\Service\Handover\DepositFolders;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The admin endpoint reads and writes the deposit folder per client.
 */
#[AllowMockObjectsWithoutExpectations]
class DepositFoldersControllerTest extends TestCase {
	/**
	 * The mocked deposit folder store.
	 *
	 * @var DepositFolders&MockObject
	 */
	private DepositFolders&MockObject $folders;

	/**
	 * The controller under test.
	 *
	 * @var DepositFoldersController
	 */
	private DepositFoldersController $controller;

	/**
	 * Build the controller over a mocked store.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->folders = $this->createMock(DepositFolders::class);
		$this->controller = new DepositFoldersController(
			request: $this->createStub(IRequest::class),
			folders: $this->folders,
		);
	}//end setUp()

	/**
	 * A folder is stored for the client and the map comes back.
	 *
	 * @return void
	 */
	public function testUpdateSetsTheFolder(): void {
		$this->folders->expects($this->once())->method('set')->with('c-zd', 'f-klanten');
		$this->folders->method('all')->willReturn(['c-zd' => 'f-klanten']);

		$response = $this->controller->update(clientId: 'c-zd', folderId: 'f-klanten');

		$this->assertSame(expected: 200, actual: $response->getStatus());
		$this->assertEquals(expected: (object)['c-zd' => 'f-klanten'], actual: $response->getData()['folders']);
	}//end testUpdateSetsTheFolder()

	/**
	 * An empty folder id clears the client's folder.
	 *
	 * @return void
	 */
	public function testUpdateClearsWithAnEmptyFolder(): void {
		$this->folders->expects($this->once())->method('set')->with('c-zd', null);
		$this->folders->method('all')->willReturn([]);

		$this->assertSame(expected: 200, actual: $this->controller->update(clientId: 'c-zd', folderId: '')->getStatus());
	}//end testUpdateClearsWithAnEmptyFolder()

	/**
	 * A blank client id is refused and nothing is written.
	 *
	 * @return void
	 */
	public function testUpdateRefusesABlankClient(): void {
		$this->folders->expects($this->never())->method('set');

		$this->assertSame(expected: 422, actual: $this->controller->update(clientId: ' ', folderId: 'f')->getStatus());
	}//end testUpdateRefusesABlankClient()

	/**
	 * The index lists the map.
	 *
	 * @return void
	 */
	public function testIndexListsTheFolders(): void {
		$this->folders->method('all')->willReturn(['c-zd' => 'f-klanten']);

		$this->assertEquals(expected: (object)['c-zd' => 'f-klanten'], actual: $this->controller->index()->getData()['folders']);
	}//end testIndexListsTheFolders()
}//end class
