<?php

/**
 * Unit tests for ShareRequestService.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Service\NotificationService;
use OCA\Keepiq\Service\ShareRequestService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for ShareRequestService.
 */
#[AllowMockObjectsWithoutExpectations]
class ShareRequestServiceTest extends TestCase {

	/**
	 * Service under test.
	 *
	 * @var ShareRequestService
	 */
	private ShareRequestService $service;

	/**
	 * @var ShareTargetMapper&MockObject
	 */
	private ShareTargetMapper $shareTargetMapper;

	/**
	 * @var SecretMapper&MockObject
	 */
	private SecretMapper $secretMapper;

	/**
	 * @var NotificationService&MockObject
	 */
	private NotificationService $notificationService;

	/**
	 * Set up fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->shareTargetMapper = $this->createMock(ShareTargetMapper::class);
		$this->secretMapper = $this->createMock(SecretMapper::class);
		$this->notificationService = $this->createMock(NotificationService::class);
		$logger = $this->createStub(LoggerInterface::class);

		$this->service = new ShareRequestService(
			shareTargetMapper: $this->shareTargetMapper,
			secretMapper: $this->secretMapper,
			notificationService: $this->notificationService,
			logger: $logger
		);
	}//end setUp()

	/**
	 * Helper: build an owner Secret.
	 *
	 * @param string $id Secret ID
	 * @param string $ownerId Owner UID
	 *
	 * @return Secret
	 */
	private function makeOwnerSecret(string $id, string $ownerId): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setOwnerType('user');
		$secret->setOwnerId($ownerId);
		$secret->setName('demo');
		return $secret;
	}//end makeOwnerSecret()

	/**
	 * Test submitShareRequest fires a notification at the owner when the
	 * requester holds a share.
	 *
	 * @return void
	 */
	public function testSubmitShareRequestFiresOwnerNotification(): void {
		$secret = $this->makeOwnerSecret('src-1', 'alice');
		$this->secretMapper->method('findById')->willReturn($secret);
		$this->shareTargetMapper->method('findBySourceSecretAndTargetUser')
			->willReturn(new ShareTarget());

		$this->notificationService->expects($this->once())
			->method('notify')
			->with('share_request', 'alice');

		$this->service->submitShareRequest(
			sourceSecretId: 'src-1',
			targetUserId: 'carol',
			requesterId: 'bob'
		);
	}//end testSubmitShareRequestFiresOwnerNotification()

	/**
	 * The notification a share request sends the owner, in full, and the
	 * refusals checked before the secret is read.
	 *
	 * @return void
	 */
	public function testSubmitShareRequestPayloadAndEarlyRefusals(): void {
		$secret = $this->makeOwnerSecret('src-1', 'alice');
		$this->secretMapper->method('findById')->willReturn($secret);
		$this->shareTargetMapper->method('findBySourceSecretAndTargetUser')->willReturn(new ShareTarget());
		$this->notificationService->expects($this->once())->method('notify')->with(
			'share_request',
			'alice',
			['sourceSecretId' => 'src-1', 'secretName' => 'demo', 'requesterId' => 'bob', 'targetUserId' => 'carol'],
			'secret',
			'src-1'
		);
		$this->service->submitShareRequest(sourceSecretId: 'src-1', targetUserId: 'carol', requesterId: 'bob');

		foreach (['' => 'targetUserId is required', 'bob' => 'Cannot request a share to yourself'] as $target => $message) {
			try {
				$this->service->submitShareRequest(sourceSecretId: 'src-1', targetUserId: (string)$target, requesterId: 'bob');
				$this->fail('The request must be refused');
			} catch (\InvalidArgumentException $exception) {
				$this->assertSame($message, $exception->getMessage());
			}
		}
	}//end testSubmitShareRequestPayloadAndEarlyRefusals()

	/**
	 * An approval naming no secret, target or requester is malformed.
	 *
	 * @return void
	 */
	public function testApproveShareRequestRefusesAMalformedPayload(): void {
		$this->secretMapper->expects($this->never())->method('findById');
		foreach (['sourceSecretId', 'targetUserId', 'requesterId'] as $missing) {
			$params = ['sourceSecretId' => 'src-1', 'targetUserId' => 'carol', 'requesterId' => 'bob'];
			unset($params[$missing]);
			try {
				$this->service->approveShareRequest(params: $params, ownerId: 'alice');
				$this->fail('A payload without ' . $missing . ' must be refused');
			} catch (\InvalidArgumentException $exception) {
				$this->assertSame('Malformed share-request payload', $exception->getMessage());
			}
		}
	}//end testApproveShareRequestRefusesAMalformedPayload()

	/**
	 * Test submitShareRequest rejects requester who does not hold a share.
	 *
	 * @return void
	 */
	public function testSubmitShareRequestRejectsNonRecipient(): void {
		$secret = $this->makeOwnerSecret('src-1', 'alice');
		$this->secretMapper->method('findById')->willReturn($secret);
		$this->shareTargetMapper->method('findBySourceSecretAndTargetUser')
			->willThrowException(new DoesNotExistException('no'));

		$this->notificationService->expects($this->never())->method('notify');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('existing share recipients');

		$this->service->submitShareRequest(
			sourceSecretId: 'src-1',
			targetUserId: 'carol',
			requesterId: 'mallory'
		);
	}//end testSubmitShareRequestRejectsNonRecipient()

	/**
	 * Test submitShareRequest rejects when the requester IS the owner.
	 *
	 * @return void
	 */
	public function testSubmitShareRequestRejectsOwnerSubmitter(): void {
		$secret = $this->makeOwnerSecret('src-1', 'alice');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Owners share directly');

		$this->service->submitShareRequest(
			sourceSecretId: 'src-1',
			targetUserId: 'carol',
			requesterId: 'alice'
		);
	}//end testSubmitShareRequestRejectsOwnerSubmitter()

	/**
	 * Test submitShareRequest rejects requesting to share with owner.
	 *
	 * @return void
	 */
	public function testSubmitShareRequestRejectsTargetOwner(): void {
		$secret = $this->makeOwnerSecret('src-1', 'alice');
		$this->secretMapper->method('findById')->willReturn($secret);
		$this->shareTargetMapper->method('findBySourceSecretAndTargetUser')
			->willReturn(new ShareTarget());

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('with the secret owner');

		$this->service->submitShareRequest(
			sourceSecretId: 'src-1',
			targetUserId: 'alice',
			requesterId: 'bob'
		);
	}//end testSubmitShareRequestRejectsTargetOwner()

	/**
	 * Test approveShareRequest returns the parameters for the share flow.
	 *
	 * @return void
	 */
	public function testApproveShareRequestReturnsParameters(): void {
		$secret = $this->makeOwnerSecret('src-1', 'alice');
		$this->secretMapper->method('findById')->willReturn($secret);

		$result = $this->service->approveShareRequest(
			params: [
				'sourceSecretId' => 'src-1',
				'requesterId' => 'bob',
				'targetUserId' => 'carol',
			],
			ownerId: 'alice'
		);

		$this->assertSame('src-1', $result['sourceSecretId']);
		$this->assertSame('bob', $result['requesterId']);
		$this->assertSame('carol', $result['targetUserId']);
	}//end testApproveShareRequestReturnsParameters()

	/**
	 * Once the copy is registered, approving tells the requester (#747,
	 * user-sharing "B MUST receive a notification when A approves").
	 *
	 * @return void
	 */
	public function testApproveShareRequestNotifiesRequesterOnceShared(): void {
		$this->secretMapper->method('findById')->willReturn($this->makeOwnerSecret('src-1', 'alice'));
		$this->shareTargetMapper->method('findBySourceSecretAndTargetUser')->willReturn(new ShareTarget());
		$this->notificationService->expects($this->once())
			->method('notify')
			->with(
				'share_request_result',
				'bob',
				$this->callback(static fn (array $params): bool => $params['result'] === 'approved'),
			);

		$result = $this->service->approveShareRequest(
			params: ['sourceSecretId' => 'src-1', 'requesterId' => 'bob', 'targetUserId' => 'carol'],
			ownerId: 'alice'
		);

		$this->assertTrue($result['shared']);
	}//end testApproveShareRequestNotifiesRequesterOnceShared()

	/**
	 * Before the copy exists, approving says nothing to the requester.
	 *
	 * @return void
	 */
	public function testApproveShareRequestStaysQuietUntilShared(): void {
		$this->secretMapper->method('findById')->willReturn($this->makeOwnerSecret('src-1', 'alice'));
		$this->shareTargetMapper->method('findBySourceSecretAndTargetUser')
			->willThrowException(new DoesNotExistException(''));
		$this->notificationService->expects($this->never())->method('notify');

		$result = $this->service->approveShareRequest(
			params: ['sourceSecretId' => 'src-1', 'requesterId' => 'bob', 'targetUserId' => 'carol'],
			ownerId: 'alice'
		);

		$this->assertFalse($result['shared']);
	}//end testApproveShareRequestStaysQuietUntilShared()

	/**
	 * Test approveShareRequest rejects non-owner.
	 *
	 * @return void
	 */
	public function testApproveShareRequestRejectsNonOwner(): void {
		$secret = $this->makeOwnerSecret('src-1', 'alice');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Not authorized');

		$this->service->approveShareRequest(
			params: [
				'sourceSecretId' => 'src-1',
				'requesterId' => 'bob',
				'targetUserId' => 'carol',
			],
			ownerId: 'mallory'
		);
	}//end testApproveShareRequestRejectsNonOwner()

	/**
	 * Test denyShareRequest fires a result notification at the requester.
	 *
	 * @return void
	 */
	public function testDenyShareRequestNotifiesRequester(): void {
		$secret = $this->makeOwnerSecret('src-1', 'alice');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->notificationService->expects($this->once())
			->method('notify')
			->with('share_request_result', 'bob');

		$this->service->denyShareRequest(
			params: [
				'sourceSecretId' => 'src-1',
				'requesterId' => 'bob',
				'targetUserId' => 'carol',
			],
			ownerId: 'alice'
		);
	}//end testDenyShareRequestNotifiesRequester()

	/**
	 * Test denyShareRequest rejects non-owner.
	 *
	 * @return void
	 */
	public function testDenyShareRequestRejectsNonOwner(): void {
		$secret = $this->makeOwnerSecret('src-1', 'alice');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->notificationService->expects($this->never())->method('notify');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Not authorized');

		$this->service->denyShareRequest(
			params: [
				'sourceSecretId' => 'src-1',
				'requesterId' => 'bob',
				'targetUserId' => 'carol',
			],
			ownerId: 'mallory'
		);
	}//end testDenyShareRequestRejectsNonOwner()
}//end class
