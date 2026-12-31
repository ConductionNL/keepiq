<?php

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\LinkShareContactsController;
use OCA\Keepiq\Event\LinkShare\LinkShareContactsRequestedEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * keepiq-share-sender REQ-KSS-006: the share dialog's recipient comes from the contact-person app.
 */
#[AllowMockObjectsWithoutExpectations]
class LinkShareContactsControllerTest extends TestCase {
	private function controller(IEventDispatcher $dispatcher, bool $signedIn=true): LinkShareContactsController {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('jules');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($signedIn ? $user : null);
		return new LinkShareContactsController(
			$this->createStub(IRequest::class),
			$dispatcher,
			$session,
			$this->createStub(LoggerInterface::class),
		);
	}

	public function testTheAnswerIsAskedAsTheSenderAndMalformedRowsAreRefused(): void {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->once())->method('dispatchTyped')->willReturnCallback(
			function (LinkShareContactsRequestedEvent $event): void {
				$this->assertSame('jules', $event->getRequestingUid());
				$this->assertSame('fatima', $event->getSearch());
				$event->answer([
					['name' => 'Fatima el Idrissi', 'email' => 'fatima@zuiddrecht.example', 'phone' => '06 1234 5678', 'organisation' => 'Gemeente Zuiddrecht'],
					['name' => 'No mail'],
					['name' => 'Bad mail', 'email' => 'not-an-address'],
					'not a row',
				]);
			}
		);

		$response = $this->controller($dispatcher)->index('  fatima ');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(
			[
				'contacts' => [
					['name' => 'Fatima el Idrissi', 'email' => 'fatima@zuiddrecht.example', 'phone' => '06 1234 5678', 'organisation' => 'Gemeente Zuiddrecht'],
				],
				'answered' => true,
			],
			$response->getData()
		);
	}

	public function testAtMostTwentyContacts(): void {
		$dispatcher = $this->createStub(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			static function (LinkShareContactsRequestedEvent $event): void {
				$rows = [];
				for ($i = 0; $i < 30; $i++) {
					$rows[] = ['name' => 'Contact '.$i, 'email' => 'c'.$i.'@example.org'];
				}
				$event->answer($rows);
			}
		);

		$this->assertCount(20, $this->controller($dispatcher)->index('contact')->getData()['contacts']);
	}

	public function testAShortSearchAsksNobody(): void {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->never())->method('dispatchTyped');

		$this->assertSame(['contacts' => [], 'answered' => false], $this->controller($dispatcher)->index(' f ')->getData());
	}

	public function testNobodyAnsweringOrAFailingListenerGivesNoRows(): void {
		$silent = $this->createStub(IEventDispatcher::class);
		$this->assertSame(['contacts' => [], 'answered' => false], $this->controller($silent)->index('fatima')->getData());

		$failing = $this->createStub(IEventDispatcher::class);
		$failing->method('dispatchTyped')->willThrowException(new RuntimeException('pipelinq down'));
		$this->assertSame(['contacts' => [], 'answered' => false], $this->controller($failing)->index('fatima')->getData());
	}

	public function testNoSessionIsUnauthorizedAndAsksNobody(): void {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->never())->method('dispatchTyped');

		$this->assertSame(401, $this->controller($dispatcher, false)->index('fatima')->getStatus());
	}
}
