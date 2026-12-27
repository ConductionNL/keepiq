<?php

/**
 * Refusals of a share-request denial.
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

use InvalidArgumentException;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Service\NotificationService;
use OCA\Keepiq\Service\ShareRequestService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A denial needs a well-formed payload naming a secret that exists.
 */
#[CoversClass(ShareRequestService::class)]
final class ShareRequestServiceRefusalsTest extends TestCase {
	/**
	 * The secret mapper double.
	 *
	 * @var SecretMapper&MockObject
	 */
	private SecretMapper $secrets;

	/**
	 * The notification double.
	 *
	 * @var NotificationService&MockObject
	 */
	private NotificationService $notifications;

	/**
	 * Fresh doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->secrets = $this->createMock(originalClassName: SecretMapper::class);
		$this->notifications = $this->createMock(originalClassName: NotificationService::class);
	}//end setUp()

	/**
	 * A payload without its secret or requester is refused unread.
	 *
	 * @return void
	 */
	public function testAMalformedPayloadIsRefused(): void {
		$this->secrets->expects($this->never())->method('findById');
		$this->notifications->expects($this->never())->method('notify');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Malformed share-request payload');
		$this->service()->denyShareRequest(params: ['sourceSecretId' => 'sec-1', 'targetUserId' => 'carol'], ownerId: 'alice');
	}//end testAMalformedPayloadIsRefused()

	/**
	 * A denial for a secret that no longer exists is refused as not found.
	 *
	 * @return void
	 */
	public function testADenialForAMissingSecretIsRefused(): void {
		$this->secrets->expects($this->once())->method('findById')->with('sec-gone')
			->willThrowException(new DoesNotExistException('gone'));
		$this->notifications->expects($this->never())->method('notify');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Secret not found');
		$this->service()->denyShareRequest(
			params: ['sourceSecretId' => 'sec-gone', 'targetUserId' => 'carol', 'requesterId' => 'bob'],
			ownerId: 'alice'
		);
	}//end testADenialForAMissingSecretIsRefused()

	/**
	 * The service under test.
	 *
	 * @return ShareRequestService
	 */
	private function service(): ShareRequestService {
		return new ShareRequestService(
			shareTargetMapper: $this->createMock(originalClassName: ShareTargetMapper::class),
			secretMapper: $this->secrets,
			notificationService: $this->notifications,
			logger: $this->createMock(originalClassName: LoggerInterface::class),
		);
	}//end service()
}//end class
