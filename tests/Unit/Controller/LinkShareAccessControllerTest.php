<?php

/**
 * Unit tests for LinkShareAccessController.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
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

namespace OCA\Keepiq\Tests\Unit\Controller;

use DateTime;
use OCA\Keepiq\Controller\LinkShareAccessController;
use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Service\LinkShareAboutService;
use OCA\Keepiq\Service\LinkShareService;
use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for LinkShareAccessController.
 */
#[AllowMockObjectsWithoutExpectations]
class LinkShareAccessControllerTest extends TestCase {

	/**
	 * The controller under test.
	 *
	 * @var LinkShareAccessController
	 */
	private LinkShareAccessController $controller;

	/**
	 * The mocked link share service.
	 *
	 * @var LinkShareService&Stub
	 */
	private LinkShareService&MockObject $linkShareService;

	/**
	 * The mocked about service.
	 *
	 * @var LinkShareAboutService&MockObject
	 */
	private LinkShareAboutService&Stub $aboutService;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$request = $this->createStub(IRequest::class);
		$this->linkShareService = $this->createMock(LinkShareService::class);
		$this->aboutService = $this->createStub(LinkShareAboutService::class);

		$this->controller = new LinkShareAccessController(
			request: $request,
			linkShareService: $this->linkShareService,
			aboutService: $this->aboutService,
		);
	}//end setUp()

	/**
	 * Build a LinkShare entity for assertions.
	 *
	 * @return LinkShare
	 */
	private function makeShare(): LinkShare {
		$share = new LinkShare();
		$share->setId('ls-1');
		$share->setSecretId('secret-1');
		$share->setToken('tok-1');
		$share->setEncryptedSecretSnapshot('the-blob');
		$share->setArgon2idSalt('the-salt');
		$share->setUsageLimit(3);
		$share->setUsageCount(1);
		$share->setCreatedBy('alice');
		$share->setCreatedAt(new DateTime());

		return $share;
	}//end makeShare()

	/**
	 * Test Phase 1 returns the blob and salt the service served.
	 *
	 * @return void
	 */
	public function testShowReturnsBlobForValidToken(): void {
		$this->linkShareService->expects($this->once())
			->method('serve')
			->with('tok-1')
			->willReturn($this->makeShare()->jsonSerializePublic());

		$response = $this->controller->show('tok-1');
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('the-blob', $data['encryptedSecretSnapshot']);
		$this->assertSame('the-salt', $data['argon2idSalt']);
		// Public payload must never leak owner identity.
		$this->assertArrayNotHasKey('createdBy', $data);
	}//end testShowReturnsBlobForValidToken()

	/**
	 * Test Phase 1 returns a uniform 404 when the service refuses the serve.
	 *
	 * @return void
	 */
	public function testShowReturnsNotFoundForInvalidToken(): void {
		$this->linkShareService->method('serve')
			->willThrowException(new RuntimeException('Link not found or expired'));

		$response = $this->controller->show('missing');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame('Link not found or expired', $response->getData()['message']);
	}//end testShowReturnsNotFoundForInvalidToken()

	/**
	 * Test Phase 2 confirm increments usage and returns remaining count.
	 *
	 * @return void
	 */
	public function testConfirmReturnsUsage(): void {
		$share = $this->makeShare();
		$share->setUsageCount(2);
		$this->linkShareService->method('confirmAccess')->willReturnMap([['tok-1', $share]]);

		$response = $this->controller->confirm('tok-1');
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(2, $data['usageCount']);
		$this->assertSame(3, $data['usageLimit']);
		$this->assertSame(1, $data['remaining']);
	}//end testConfirmReturnsUsage()

	/**
	 * Test Phase 2 confirm returns 404 when the token is invalid or exhausted.
	 *
	 * @return void
	 */
	public function testConfirmReturnsNotFound(): void {
		$this->linkShareService->method('confirmAccess')
			->willThrowException(new RuntimeException('Link not found or expired'));

		$response = $this->controller->confirm('missing');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testConfirmReturnsNotFound()
	public function testAboutReturnsTheMetadata(): void {
		$this->aboutService->method('about')->willReturnMap([['tok', ['senderName' => 'Noor de Vries', 'label' => 'Beheeraccount Nextcloud']]]);

		$response = $this->controller->about(token: 'tok');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('Noor de Vries', $response->getData()['senderName']);
	}//end testAboutReturnsTheMetadata()

	public function testAboutOnADeadTokenIsTheGeneric404(): void {
		$this->aboutService->method('about')->willThrowException(new \RuntimeException('Link not found or expired'));

		$response = $this->controller->about(token: 'dead');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['message' => 'Link not found or expired'], $response->getData());
	}//end testAboutOnADeadTokenIsTheGeneric404()
}//end class
