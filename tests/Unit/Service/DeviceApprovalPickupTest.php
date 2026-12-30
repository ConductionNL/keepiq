<?php

/**
 * DeviceApprovalService: the pending listing and the pickup of a lapsed request.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use OCA\Keepiq\Db\DeviceApproval;
use OCA\Keepiq\Db\DeviceApprovalMapper;
use OCA\Keepiq\Service\DeviceApprovalService;
use OCA\Keepiq\Service\NotificationService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The pending listing reads open requests as of now; a lapsed open request
 * is picked up as expired, without its sealed key and without a write.
 */
class DeviceApprovalPickupTest extends TestCase {

	/**
	 * The request mapper.
	 *
	 * @var DeviceApprovalMapper&MockObject
	 */
	private DeviceApprovalMapper&MockObject $mapper;

	/**
	 * The service under test.
	 *
	 * @var DeviceApprovalService
	 */
	private DeviceApprovalService $service;

	/**
	 * Build the service over a mocked mapper.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(DeviceApprovalMapper::class);
		$this->service = new DeviceApprovalService(
			mapper: $this->mapper,
			notifications: $this->createStub(NotificationService::class),
			appConfig: $this->createStub(IAppConfig::class),
			random: $this->createStub(ISecureRandom::class),
			eventDispatcher: $this->createStub(IEventDispatcher::class),
		);
	}//end setUp()

	/**
	 * The pending listing asks the mapper for the user's requests open now.
	 *
	 * @return void
	 */
	public function testPendingListsTheUsersOpenRequests(): void {
		$open = [new DeviceApproval()];
		$before = new DateTime();
		$this->mapper->expects($this->once())
			->method('findPendingForUser')
			->with('alice', $this->callback(static fn (DateTime $now): bool => $now >= $before && $now <= new DateTime()))
			->willReturn($open);

		$this->assertSame($open, $this->service->pending('alice'));
	}//end testPendingListsTheUsersOpenRequests()

	/**
	 * An approved request past its expiry is picked up as expired, unwritten.
	 *
	 * @return void
	 */
	public function testPickupOfALapsedApprovedRequestIsExpired(): void {
		$request = new DeviceApproval();
		$request->setId('req-1');
		$request->setUserId('alice');
		$request->setRequestSecretHash(hash('sha256', 'secret'));
		$request->setStatus(DeviceApproval::STATUS_APPROVED);
		$request->setExpiresAt(new DateTime('-1 minute'));
		$this->mapper->method('findById')->willReturnMap([['req-1', $request]]);
		$this->mapper->expects($this->never())->method('update');

		$this->assertSame(
			['status' => DeviceApproval::STATUS_EXPIRED],
			$this->service->pickup(id: 'req-1', userId: 'alice', requestSecret: 'secret')
		);
	}//end testPickupOfALapsedApprovedRequestIsExpired()
}//end class
