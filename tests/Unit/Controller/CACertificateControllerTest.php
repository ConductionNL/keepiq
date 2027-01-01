<?php

/**
 * Unit tests for CACertificateController.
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

use OCA\Keepiq\Controller\CACertificateController;
use OCA\Keepiq\Service\CertificateAuthorityService;
use OCA\Keepiq\Settings\AdminSettings;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * Tests for CACertificateController.
 */
#[AllowMockObjectsWithoutExpectations]
class CACertificateControllerTest extends TestCase {

	private CACertificateController $controller;

	private CertificateAuthorityService&MockObject $caService;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$request = $this->createStub(IRequest::class);
		$this->caService = $this->createMock(CertificateAuthorityService::class);

		$this->controller = new CACertificateController(
			$request,
			$this->caService,
		);
	}//end setUp()

	/**
	 * Test getStatus returns CA status.
	 *
	 * @return void
	 */
	public function testGetStatusReturnsCaStatus(): void {
		$statusData = [
			'status' => 'healthy',
			'root' => ['id' => 'root-1', 'type' => 'root'],
			'intermediate' => ['id' => 'int-1', 'type' => 'intermediate'],
		];

		$this->caService->method('getStatus')
			->willReturn($statusData);

		$response = $this->controller->getStatus();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('healthy', $response->getData()['status']);
	}//end testGetStatusReturnsCaStatus()

	/**
	 * The lifecycle health route returns the same status payload.
	 *
	 * @return void
	 */
	public function testHealthReturnsTheCaStatus(): void {
		$statusData = ['status' => 'expiring_soon', 'issued' => ['user' => 3]];
		$this->caService->expects($this->once())->method('getStatus')->willReturn($statusData);

		$response = $this->controller->health();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($statusData, $response->getData());
	}//end testHealthReturnsTheCaStatus()

	/**
	 * Test retryBootstrap delegates and returns status.
	 *
	 * @return void
	 */
	public function testRetryBootstrapReturnsStatus(): void {
		$statusData = [
			'status' => 'healthy',
			'root' => ['id' => 'root-1'],
			'intermediate' => ['id' => 'int-1'],
		];

		$this->caService->expects($this->once())->method('retryBootstrap');
		$this->caService->method('getStatus')->willReturn($statusData);

		$response = $this->controller->retryBootstrap();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('healthy', $response->getData()['status']);
	}//end testRetryBootstrapReturnsStatus()

	/**
	 * Test retryBootstrap returns 500 on failure.
	 *
	 * @return void
	 */
	public function testRetryBootstrapReturns500OnFailure(): void {
		$this->caService->method('retryBootstrap')
			->willThrowException(new RuntimeException('Bootstrap failed'));

		$response = $this->controller->retryBootstrap();

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('Bootstrap failed', $response->getData()['message']);
	}//end testRetryBootstrapReturns500OnFailure()

	/**
	 * Test renewIntermediate returns count and status.
	 *
	 * @return void
	 */
	public function testRenewIntermediateReturnsCountAndStatus(): void {
		// The admin endpoint is the compromise path: it must revoke the old
		// intermediate, never take the scheduled (non-revoking) rollover.
		$this->caService->expects($this->once())->method('renewIntermediateRevokingOld')
			->willReturn(5);
		$this->caService->expects($this->never())->method('renewIntermediate');

		$statusData = [
			'status' => 'healthy',
			'root' => ['id' => 'root-1'],
			'intermediate' => ['id' => 'int-2'],
		];
		$this->caService->method('getStatus')->willReturn($statusData);

		$response = $this->controller->renewIntermediate();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertSame(5, $data['resignedCount']);
		$this->assertArrayHasKey('status', $data);
		$this->assertStringContainsString('5', $data['message']);
	}//end testRenewIntermediateReturnsCountAndStatus()

	/**
	 * Test renewIntermediate returns 500 on failure.
	 *
	 * @return void
	 */
	public function testRenewIntermediateReturns500OnFailure(): void {
		$this->caService->method('renewIntermediateRevokingOld')
			->willThrowException(new RuntimeException('Renew failed'));

		$response = $this->controller->renewIntermediate();

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}//end testRenewIntermediateReturns500OnFailure()

	/**
	 * Test renewRoot returns count and status.
	 *
	 * @return void
	 */
	public function testRenewRootReturnsCountAndStatus(): void {
		$this->caService->method('renewRoot')->willReturn(
			['resignedCount' => 10, 'announced' => false, 'rootFingerprint' => str_repeat('ab', 32)]
		);

		$statusData = [
			'status' => 'healthy',
			'root' => ['id' => 'root-2'],
			'intermediate' => ['id' => 'int-3'],
		];
		$this->caService->method('getStatus')->willReturn($statusData);

		$response = $this->controller->renewRoot();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertSame(10, $data['resignedCount']);
		$this->assertFalse($data['announced']);
		$this->assertSame(str_repeat('ab', 32), $data['rootFingerprint']);
		$this->assertSame(
			'Root renewed, 10 suites re-signed. Partners were not told: each has to re-pin this server by hand after an out-of-band fingerprint check.',
			$data['message']
		);
		$this->assertArrayHasKey('status', $data);
	}//end testRenewRootReturnsCountAndStatus()

	/**
	 * An announced renewal's message says nothing about re-pinning.
	 *
	 * @return void
	 */
	public function testAnAnnouncedRenewalReportsAPlainSuccess(): void {
		$this->caService->method('renewRoot')->willReturn(
			['resignedCount' => 3, 'announced' => true, 'rootFingerprint' => str_repeat('cd', 32)]
		);
		$this->caService->method('getStatus')->willReturn(['status' => 'healthy']);

		$data = $this->controller->renewRoot()->getData();

		$this->assertSame('Root renewed, 3 suites re-signed', $data['message']);
		$this->assertTrue($data['announced']);
		$this->assertSame(str_repeat('cd', 32), $data['rootFingerprint']);
	}//end testAnAnnouncedRenewalReportsAPlainSuccess()

	/**
	 * Test renewRoot returns 500 on failure.
	 *
	 * @return void
	 */
	public function testRenewRootReturns500OnFailure(): void {
		$this->caService->method('renewRoot')
			->willThrowException(new RuntimeException('Root renew failed'));

		$response = $this->controller->renewRoot();

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}//end testRenewRootReturns500OnFailure()

	/**
	 * A regular user must be refused on every CA write (keepiq#741).
	 *
	 * The "renew root" button in the CA health section now calls renewRoot().
	 * Nextcloud's SecurityMiddleware refuses a non-admin before the method runs
	 * ONLY because the dispatched method itself declares
	 * #[AuthorizedAdminSetting(AdminSettings::class)] and does not declare
	 * #[NoAdminRequired]. Dropping the first, or adding the second, would let
	 * any logged-in user re-sign every suite under a new root.
	 *
	 * @return void
	 */
	public function testCaWritesRefuseARegularUser(): void {
		$checked = 0;

		foreach (['renewRoot', 'renewIntermediate', 'retryBootstrap'] as $method) {
			$reflection = new ReflectionMethod(CACertificateController::class, $method);
			$admin      = $reflection->getAttributes(AuthorizedAdminSetting::class);

			$this->assertCount(1, $admin, sprintf('CACertificateController::%s() must declare #[AuthorizedAdminSetting]', $method));
			$this->assertSame([AdminSettings::class], $admin[0]->getArguments());
			$this->assertCount(
				0,
				$reflection->getAttributes(NoAdminRequired::class),
				sprintf('CACertificateController::%s() must not be open to non-admins', $method)
			);
			$checked++;
		}

		// Positive control: the assertions above only mean something if they ran.
		$this->assertSame(3, $checked);
	}//end testCaWritesRefuseARegularUser()
}//end class
