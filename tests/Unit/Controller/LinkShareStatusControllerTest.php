<?php

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\LinkShareStatusController;
use OCA\Keepiq\Service\LinkShareSenderActions;
use OCA\Keepiq\Service\LinkShareStatusReader;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * keepiq-share-sender REQ-KSS-003: the "Delen" tab's read.
 */
#[AllowMockObjectsWithoutExpectations]
class LinkShareStatusControllerTest extends TestCase {
	private function controller(LinkShareStatusReader $reader, ?string $uid, ?LinkShareSenderActions $actions = null): LinkShareStatusController {
		$session = $this->createMock(IUserSession::class);
		$user = null;
		if ($uid !== null) {
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}

		$session->method('getUser')->willReturn($user);
		return new LinkShareStatusController(
			$this->createStub(IRequest::class),
			$reader,
			$session,
			($actions ?? $this->createStub(LinkShareSenderActions::class))
		);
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
		$reader = $this->createStub(LinkShareStatusReader::class);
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

	public function testResendAndRemindReportWhetherTheMailWentOut(): void {
		$actions = $this->createMock(LinkShareSenderActions::class);
		$actions->expects($this->once())->method('resend')->with('l1', 'mila')->willReturn(true);
		$actions->expects($this->once())->method('remind')->with('l1', 'mila')->willReturn(false);
		$controller = $this->controller($this->createStub(LinkShareStatusReader::class), 'mila', $actions);

		$this->assertSame(['mailSent' => true], $controller->resend('l1')->getData());
		$this->assertSame(['mailSent' => false], $controller->remind('l1')->getData());
	}

	public function testThePassphraseReadOutIsRecorded(): void {
		$actions = $this->createMock(LinkShareSenderActions::class);
		$actions->expects($this->once())->method('recordPassphraseReadOut')->with('l1', 'mila');

		$response = $this->controller($this->createStub(LinkShareStatusReader::class), 'mila', $actions)->passphraseReadOut('l1');

		$this->assertSame(['recorded' => true], $response->getData());
	}

	public function testAnActionOnAShareTheUserMayNotTouchIsNotFound(): void {
		$actions = $this->createStub(LinkShareSenderActions::class);
		$actions->method('resend')->willThrowException(new DoesNotExistException('Link share not found'));

		$response = $this->controller($this->createStub(LinkShareStatusReader::class), 'eve', $actions)->resend('l1');

		$this->assertSame(404, $response->getStatus());
	}
}
