<?php

/**
 * Unit tests for AppSiteAssociationController.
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

use OCA\Keepiq\Controller\AppSiteAssociationController;
use OCA\Keepiq\Service\AppLinkSettings;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The association file Apple fetches for the iOS universal links.
 *
 */
#[CoversClass(AppSiteAssociationController::class)]
#[UsesClass(AppLinkSettings::class)]
#[AllowMockObjectsWithoutExpectations]
class AppSiteAssociationControllerTest extends TestCase {

	/**
	 * Build the controller over an app config that answers with the given Team ID.
	 *
	 * @param string $teamId The stored Team ID
	 *
	 * @return AppSiteAssociationController
	 */
	private function controller(string $teamId): AppSiteAssociationController {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($key === 'ios_team_id') ? $teamId : $default
		);

		return new AppSiteAssociationController(request: $this->createStub(IRequest::class), appConfig: $config);
	}//end controller()

	/**
	 * With a Team ID the file names the app and the Send link path.
	 *
	 * @return void
	 */
	public function testTeamIdSetServesTheAssociation(): void {
		$response = $this->controller(teamId: 'ABCDE12345')->document();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(
			[
				'applinks' => [
					'details' => [
						[
							'appIDs' => ['ABCDE12345.nl.conduction.keepiq'],
							'components' => [['/' => '/apps/keepiq/public/send/*']],
						],
					],
				],
			],
			$response->getData()
		);
	}//end testTeamIdSetServesTheAssociation()

	/**
	 * Without a Team ID the route answers 404 and carries no association.
	 *
	 * @return void
	 */
	public function testNoTeamIdAnswersNotFound(): void {
		$response = $this->controller(teamId: '')->document();

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame([], $response->getData());
	}//end testNoTeamIdAnswersNotFound()

	/**
	 * The file only claims Send links, never another path of the app.
	 *
	 * @return void
	 */
	public function testOnlyTheSendLinkPathIsClaimed(): void {
		$data = $this->controller(teamId: 'ABCDE12345')->document()->getData();

		$components = $data['applinks']['details'][0]['components'];
		$this->assertCount(1, $components);
		$this->assertStringStartsWith('/apps/keepiq/public/send/', $components[0]['/']);
	}//end testOnlyTheSendLinkPathIsClaimed()
}//end class
