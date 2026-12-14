<?php

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\LinkShareStatusController;
use OCA\Keepiq\Service\LinkShareStatusReader;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * keepiq-share-sender REQ-KSS-003: the "Delen" tab's read.
 */
class LinkShareStatusControllerTest extends TestCase {
	private function controller(LinkShareStatusReader $reader, ?string $uid): LinkShareStatusController {
		$session = $this->createMock(IUserSession::class);
		$user = null;
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}

		$session->method('getUser')->willReturn($user);
		return new LinkShareStatusController($this->createMock(IRequest::class), $reader, $session);
	}

	public function testItReadsTheStatusesForTheSessionUser(): void {
		$reader = $this->createMock(LinkShareStatusReader::class);
		$reader->expects($this->once())->method('forSecret')->with('s1', 'mila')
			->willReturn([['id' => 'l1', 'state' => 'open']]);

		$response = $this->controller($reader, 'mila')->index('s1');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('l1', $response->getData()[0]['id']);
	}

	public function testAnotherUsersItemIsTheSameNotFoundAsAnUnknownOne(): void {
		$reader = $this->createMock(LinkShareStatusReader::class);
		$reader->method('forSecret')->willThrowException(new DoesNotExistException('Secret not found'));

		$response = $this->controller($reader, 'eve')->index('s1');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['message' => 'Secret not found'], $response->getData());
	}

	public function testNoSessionIsUnauthorized(): void {
		$reader = $this->createMock(LinkShareStatusReader::class);
		$reader->expects($this->never())->method('forSecret');

		$this->assertSame(401, $this->controller($reader, null)->index('s1')->getStatus());
	}
}
