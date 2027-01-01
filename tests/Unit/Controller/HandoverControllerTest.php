<?php

/**
 * Unit tests for HandoverController.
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

use OCA\Keepiq\Controller\HandoverController;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\ClientDirectory;
use OCA\Keepiq\Service\Handover\HandoverListService;
use OCA\Keepiq\Service\Handover\HandoverPermission;
use OCA\Keepiq\Service\Handover\HandoverService;
use OCA\Keepiq\Service\Handover\HandoverSettings;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The staff handover endpoints: only handover staff get through.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverControllerTest extends TestCase {
	/**
	 * @var IUserSession&MockObject
	 */
	private $session;

	/**
	 * @var HandoverPermission&MockObject
	 */
	private $permission;

	/**
	 * @var ClientDirectory&MockObject
	 */
	private $directory;

	/**
	 * @var HandoverService&MockObject
	 */
	private $service;

	/**
	 * @var HandoverListService&MockObject
	 */
	private $list;

	/**
	 * @var HandoverSettings&MockObject
	 */
	private $settings;

	/**
	 * Build the controller for a signed-in user, staff or not.
	 *
	 * @param boolean $staff Whether the user is handover staff
	 * @param array<string, mixed> $params The request body
	 *
	 * @return HandoverController
	 */
	private function controller(bool $staff = true, array $params = ['clientOrganisationId' => 'org-1']): HandoverController {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->session = $this->createMock(IUserSession::class);
		$this->session->method('getUser')->willReturn($user);
		$this->permission = $this->createMock(HandoverPermission::class);
		$this->permission->method('isHandoverStaff')->willReturn($staff);
		$this->directory = $this->createMock(ClientDirectory::class);
		$this->service = $this->createMock(HandoverService::class);
		$this->list = $this->createMock(HandoverListService::class);
		$this->settings = $this->createMock(HandoverSettings::class);
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn($params);
		return new HandoverController($request, $this->session, $this->settings, $this->permission, $this->directory, $this->service, $this->list);
	}//end controller()

	/**
	 * The context says whether the feature is on and whether the user is staff.
	 *
	 * @return void
	 */
	public function testContextReportsSettingsAndStaffFlag(): void {
		$controller = $this->controller();
		$this->settings->method('isEnabled')->willReturn(true);

		$data = $controller->context()->getData();
		$this->assertTrue($data['enabled']);
		$this->assertTrue($data['isStaff']);
		$this->assertSame(HandoverStatus::ALL, $data['statuses']);
	}//end testContextReportsSettingsAndStaffFlag()

	/**
	 * Someone who is not handover staff gets a not-found everywhere.
	 *
	 * @return void
	 */
	public function testNonStaffGetsNotFound(): void {
		$controller = $this->controller(false);

		foreach ([$controller->organisations(), $controller->index(), $controller->show('i-1'), $controller->remind('i-1'), $controller->export()] as $response) {
			$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		}
	}//end testNonStaffGetsNotFound()

	/**
	 * Staff list organisations, and environments and contacts need an organisation they may see.
	 *
	 * @return void
	 */
	public function testDirectoryEndpointsCheckTheClient(): void {
		$controller = $this->controller();
		$this->directory->method('organisations')->willReturn([['id' => 'org-1']]);
		$this->directory->method('organisation')->willReturnCallback(fn (string $uid, string $id): ?array => $id === 'org-1' ? ['id' => 'org-1'] : null);
		$this->directory->method('environments')->willReturn([['ref' => 'e']]);
		$this->directory->method('contacts')->willReturn([['ref' => 'c']]);

		$this->assertSame([['id' => 'org-1']], $controller->organisations()->getData()['results']);
		$this->assertSame([['ref' => 'e']], $controller->environments('org-1')->getData()['results']);
		$this->assertSame([['ref' => 'c']], $controller->contacts('org-1')->getData()['results']);
		$this->assertSame(404, $controller->environments('other')->getStatus());
		$this->assertSame('client', $controller->contacts('other')->getData()['check']);
	}//end testDirectoryEndpointsCheckTheClient()

	/**
	 * A draft that fails the rules is refused with its status and check before the service runs.
	 *
	 * @return void
	 */
	public function testCreateAnswersCreatedOrTheRefusal(): void {
		$controller = $this->controller();
		// A body that fails the draft rules is refused before the service runs.
		$refused = $controller->create();
		$this->assertSame(422, $refused->getStatus());
		$this->assertArrayHasKey('check', $refused->getData());
	}//end testCreateAnswersCreatedOrTheRefusal()

	/**
	 * The index, detail and export delegate to the list service.
	 *
	 * @return void
	 */
	public function testIndexShowAndExportDelegate(): void {
		$controller = $this->controller();
		$this->list->expects($this->once())->method('page')->with(['tab' => 'done', 'search' => 's', 'client' => 'c', 'type' => 't', 'page' => 2, 'limit' => 4])->willReturn(['total' => 0]);
		$this->list->method('detail')->willReturn(['item' => []]);

		$this->assertSame(['total' => 0], $controller->index('done', 's', 'c', 't', 2, 4)->getData());
		$this->assertSame(['item' => []], $controller->show('i-1')->getData());
	}//end testIndexShowAndExportDelegate()

	/**
	 * An offset names the page, so the manifest index that pages by offset reads the right rows.
	 *
	 * @return void
	 */
	public function testIndexTurnsAnOffsetIntoThePage(): void {
		$controller = $this->controller();
		$this->list->expects($this->once())->method('page')->with(['tab' => 'all', 'search' => '', 'client' => '', 'type' => '', 'page' => 3, 'limit' => 20])->willReturn(['total' => 0]);

		$this->assertSame(['total' => 0], $controller->index('all', '', '', '', 1, 20, 40)->getData());
	}//end testIndexTurnsAnOffsetIntoThePage()

	/**
	 * The export is a CSV download named for the app.
	 *
	 * @return void
	 */
	public function testExportIsACsvDownload(): void {
		if (class_exists('Symfony\\Component\\HttpFoundation\\HeaderUtils') === false) {
			$this->markTestSkipped('Download responses need the Nextcloud server tree.');
		}

		$controller = $this->controller();
		$this->list->method('csv')->willReturn("a,b\n");

		$export = $controller->export();
		$this->assertInstanceOf(DataDownloadResponse::class, $export);
		$this->assertSame('text/csv; charset=utf-8', $export->getHeaders()['Content-Type']);
	}//end testExportIsACsvDownload()

	/**
	 * Revoking and reminding answer with the service result or its refusal.
	 *
	 * @return void
	 */
	public function testRevokeAndRemind(): void {
		$controller = $this->controller();
		$item = new HandoverItem();
		$item->setStatus(HandoverStatus::REVOKED);
		$item->setRevokeReason('lost');
		$this->service->method('revoke')->willReturn($item);
		$this->service->method('remind')->willThrowException(new HandoverException(message: 'Slow down', status: 429, check: 'remind_limit'));

		$this->assertSame(['status' => 'revoked', 'revokeReason' => 'lost'], $controller->revoke('i-1', 'lost')->getData());
		$refused = $controller->remind('i-1');
		$this->assertSame(429, $refused->getStatus());
		$this->assertSame('remind_limit', $refused->getData()['check']);
	}//end testRevokeAndRemind()

	/**
	 * A valid draft answers 201 with the handover id and the item rows.
	 *
	 * @return void
	 */
	public function testCreateAnswersCreatedWithTheItemRows(): void {
		$body = [
			'clientOrganisationId' => 'org-1',
			'environmentRef' => 'env-1',
			'recipients' => ['portal:a'],
			'items' => [
				[
					'id' => '5b0c8f3e-7a1d-4c2e-9f00-1234567890ab',
					'secretId' => 'secret-1',
					'label' => 'API key',
					'type' => 'api_key',
					'fieldLabels' => ['Key'],
					'ciphertext' => base64_encode(random_bytes(64)),
					'nonce' => base64_encode(random_bytes(12)),
					'key' => base64_encode(random_bytes(32)),
				],
			],
			'expiryHours' => 24,
			'confirmationRequired' => true,
			'rotationAllowed' => true,
			'note' => '',
		];
		$controller = $this->controller(true, $body);
		$handover = new Handover();
		$handover->setId('h-1');
		$item = new HandoverItem();
		$item->setId('i-1');
		$item->setLabel('API key');
		$item->setStatus(HandoverStatus::SENT);
		$this->service->method('create')->willReturn(['handover' => $handover, 'items' => [$item]]);

		$response = $controller->create();
		$this->assertSame(201, $response->getStatus());
		$this->assertSame('h-1', $response->getData()['handoverId']);
		$this->assertSame('i-1', $response->getData()['items'][0]['id']);
		$this->assertNull($response->getData()['items'][0]['expiresAt']);
	}//end testCreateAnswersCreatedWithTheItemRows()
}//end class
