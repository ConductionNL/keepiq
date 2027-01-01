<?php

/**
 * Unit tests for ExportController.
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

use OCA\Keepiq\Controller\ExportController;
use OCA\Keepiq\Event\SecretExportedEvent;
use OCA\Keepiq\Service\VaultPolicyService;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the client-reported export-event endpoint.
 */
#[AllowMockObjectsWithoutExpectations]
class ExportControllerTest extends TestCase {
	/**
	 * Build the controller + collaborators.
	 *
	 * @param string|null $userId The session user
	 *
	 * @return array{0:ExportController,1:IRequest,2:IEventDispatcher}
	 */
	private function build(?string $userId = 'alice', bool $banned = false): array {
		$request = $this->createMock(IRequest::class);
		$session = $this->createMock(IUserSession::class);
		$dispatcher = $this->createMock(IEventDispatcher::class);

		if ($userId !== null) {
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn($userId);
			$session->method('getUser')->willReturn($user);
		} else {
			$session->method('getUser')->willReturn(null);
		}

		$policies = $this->createMock(VaultPolicyService::class);
		$policies->method('appliesTo')->willReturnCallback(
			static fn (string $policy, string $userId): bool => $banned && $policy === VaultPolicyService::EXPORT_DISABLED
		);

		return [new ExportController($request, $session, $dispatcher, $policies), $request, $dispatcher];
	}//end build()

	/**
	 * Stub the three request params.
	 *
	 * @param IRequest $request The mocked request
	 * @param string $mode The mode param
	 * @param string $scope The scope param
	 * @param mixed $count The secretCount param
	 *
	 * @return void
	 */
	private function params(IRequest $request, string $mode, string $scope, $count): void {
		$request->method('getParam')->willReturnMap(
			[
				['mode', '', $mode],
				['scope', '', $scope],
				['secretCount', 0, $count],
			]
		);
	}//end params()

	/**
	 * A valid report dispatches SecretExportedEvent for the session user.
	 *
	 * @return void
	 */
	public function testValidReportDispatchesEvent(): void {
		[$controller, $request, $dispatcher] = $this->build('alice');
		$this->params($request, 'encrypted-backup', 'vault', 120);

		$captured = null;
		$dispatcher->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(
				function ($e) use (&$captured) {
					$captured = $e;

				}
			);

		$response = $controller->events();
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertInstanceOf(SecretExportedEvent::class, $captured);
		$this->assertSame('alice', $captured->getUserId());
		$this->assertSame('encrypted-backup', $captured->getMode());
		$this->assertSame(120, $captured->getSecretCount());
	}//end testValidReportDispatchesEvent()

	/**
	 * The `cxf` export mode is accepted and dispatched — the CXF export
	 * (cxf-import-export D5) reports through the same endpoint with its
	 * own mode value, carrying no secret material.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/cxf-import-export/spec.md#requirement-re-auth-gated-client-side-cxf-export
	 */
	public function testCxfModeAcceptedAndDispatched(): void {
		[$controller, $request, $dispatcher] = $this->build('alice');
		$this->params($request, 'cxf', 'vault', 7);
		$captured = null;
		$dispatcher->expects($this->once())->method('dispatchTyped')
			->willReturnCallback(
				function ($e) use (&$captured) {
					$captured = $e;
				}
			);

		$response = $controller->events();
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertInstanceOf(SecretExportedEvent::class, $captured);
		$this->assertSame('cxf', $captured->getMode());
		$this->assertSame(7, $captured->getSecretCount());
	}//end testCxfModeAcceptedAndDispatched()

	/**
	 * A CXP send of a selection is accepted and reported with its scope.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/portability-cxp-cross-provider-transfer/specs/portability-cxp/spec.md#requirement-choose-what-to-send
	 */
	public function testSelectionScopeAcceptedAndDispatched(): void {
		[$controller, $request, $dispatcher] = $this->build('alice');
		$this->params($request, 'cxp', 'selection', 3);
		$captured = null;
		$dispatcher->expects($this->once())->method('dispatchTyped')
			->willReturnCallback(
				function ($e) use (&$captured) {
					$captured = $e;
				}
			);

		$response = $controller->events();
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertInstanceOf(SecretExportedEvent::class, $captured);
		$this->assertSame('selection', $captured->getScope());
		$this->assertSame(3, $captured->getSecretCount());
	}//end testSelectionScopeAcceptedAndDispatched()

	/**
	 * A completed CXP export is recorded as a SecretExportedEvent with mode
	 * cxp, and the event carries the mode, scope and count only: no secret
	 * name, value or ciphertext, whatever else the request carried.
	 *
	 * @spec openspec/specs/cxp-transfer/spec.md#scenario-event-records-the-sealed-transfer-without-secret-material
	 *
	 * @return void
	 */
	public function testACxpExportIsRecordedWithoutSecretMaterial(): void {
		[$controller, $request, $dispatcher] = $this->build('alice');
		$request->method('getParam')->willReturnMap(
			[
				['mode', '', 'cxp'],
				['scope', '', 'vault'],
				['secretCount', 0, 4],
				['names', null, ['Bank', 'Wiki']],
				['envelope', null, 'SEALED-CIPHERTEXT'],
			]
		);
		$request->method('getParams')->willReturn(
			['mode' => 'cxp', 'scope' => 'vault', 'secretCount' => 4, 'names' => ['Bank', 'Wiki'], 'envelope' => 'SEALED-CIPHERTEXT']
		);
		$captured = null;
		$dispatcher->expects($this->once())->method('dispatchTyped')
			->willReturnCallback(
				function ($e) use (&$captured) {
					$captured = $e;
				}
			);

		$response = $controller->events();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertInstanceOf(SecretExportedEvent::class, $captured);
		$this->assertSame('cxp', $captured->getMode());
		$this->assertSame(['mode' => 'cxp', 'scope' => 'vault', 'secretCount' => 4], $captured->getMetadata());
		$serialized = (string)json_encode([$captured->getMetadata(), $response->getData()]);
		foreach (['Bank', 'Wiki', 'SEALED-CIPHERTEXT'] as $material) {
			$this->assertStringNotContainsString($material, $serialized);
		}
	}//end testACxpExportIsRecordedWithoutSecretMaterial()

	/**
	 * An invalid mode is rejected with 400 and no event.
	 *
	 * @return void
	 */
	public function testInvalidModeRejected(): void {
		[$controller, $request, $dispatcher] = $this->build('alice');
		$this->params($request, 'bogus-mode', 'vault', 1);
		$dispatcher->expects($this->never())->method('dispatchTyped');

		$response = $controller->events();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}//end testInvalidModeRejected()

	/**
	 * An invalid scope is rejected with 400.
	 *
	 * @return void
	 */
	public function testInvalidScopeRejected(): void {
		[$controller, $request, $dispatcher] = $this->build('alice');
		$this->params($request, 'plaintext-csv', 'everything', 1);
		$dispatcher->expects($this->never())->method('dispatchTyped');

		$response = $controller->events();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}//end testInvalidScopeRejected()

	/**
	 * Unauthenticated requests are rejected.
	 *
	 * @return void
	 */
	public function testUnauthorized(): void {
		[$controller] = $this->build(null);
		$response = $controller->events();
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}//end testUnauthorized()

	/**
	 * admin-vault-policies §2.1: with the export ban on, every one of the
	 * four modes is refused with 403 export_disabled_by_policy and no export
	 * event is recorded, so the browser offers no file.
	 *
	 * @return void
	 */
	public function testExportBanRefusesEveryMode(): void {
		foreach (['encrypted-backup', 'plaintext-csv', 'cxf', 'cxp'] as $mode) {
			[$controller, $request, $dispatcher] = $this->build(userId: 'erin', banned: true);
			$this->params($request, $mode, 'all', 3);
			$dispatcher->expects($this->never())->method('dispatchTyped');

			$response = $controller->events();

			$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus(), $mode);
			$this->assertSame('export_disabled_by_policy', $response->getData()['code'], $mode);
		}
	}//end testExportBanRefusesEveryMode()
}//end class
