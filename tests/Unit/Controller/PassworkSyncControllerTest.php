<?php

/**
 * Tests for PassworkSyncController: refusals keep their status and code.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\PassworkSyncController;
use OCA\Keepiq\Exception\PassworkSyncException;
use OCA\Keepiq\Service\Passwork\PassworkCallProxy;
use OCA\Keepiq\Service\Passwork\PassworkSyncMaps;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class PassworkSyncControllerTest extends TestCase {

	public function testTheCallPassesTheSignedInUserAndTheRequestThrough(): void {
		$proxy = $this->createMock(PassworkCallProxy::class);
		$proxy->expects(self::once())->method('call')
			->with('ruben', ['method' => 'GET', 'path' => '/api/v1/vaults', 'query' => [], 'body' => null, 'masterKeyHash' => 'h'])
			->willReturn(['status' => 200, 'body' => []]);

		$response = $this->controller(proxy: $proxy)->call(method: 'GET', path: '/api/v1/vaults', masterKeyHash: 'h');

		self::assertSame([200, ['status' => 200, 'body' => []]], [$response->getStatus(), $response->getData()]);
	}

	public function testARefusalKeepsItsStatusAndCode(): void {
		$proxy = $this->createStub(PassworkCallProxy::class);
		$proxy->method('call')->willThrowException(new PassworkSyncException(message: 'no', status: 403, check: 'forbidden'));

		$response = $this->controller(proxy: $proxy)->call(path: '/api/v1/vaults');

		self::assertSame([403, ['code' => 'forbidden', 'message' => 'no']], [$response->getStatus(), $response->getData()]);
	}

	public function testAStoppedItemWriteAnswers409(): void {
		$maps = $this->createStub(PassworkSyncMaps::class);
		$maps->method('saveItemMap')->willThrowException(new PassworkSyncException(message: 'stopped', status: 409, check: 'stopped'));

		$response = $this->controller(maps: $maps)->saveItem(passworkItemId: 'i1', vaultMapId: 'm1', secretId: 's1', fingerprint: 'f');

		self::assertSame(409, $response->getStatus());
	}

	private function controller(?PassworkCallProxy $proxy = null, ?PassworkSyncMaps $maps = null): PassworkSyncController {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('ruben');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new PassworkSyncController(
			request: $this->createStub(IRequest::class),
			userSession: $session,
			proxy: ($proxy ?? $this->createStub(PassworkCallProxy::class)),
			maps: ($maps ?? $this->createStub(PassworkSyncMaps::class)),
		);
	}
}
