<?php

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\LinkShareSenderDefaultsController;
use OCA\Keepiq\Service\LinkShareSenderSettings;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * keepiq-share-sender task 2.1: the dialog reads its defaults.
 */
#[AllowMockObjectsWithoutExpectations]
class LinkShareSenderDefaultsControllerTest extends TestCase {
	private function controller(LinkShareSenderSettings $settings, bool $signedIn): LinkShareSenderDefaultsController {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($signedIn ? $this->createStub(IUser::class) : null);
		return new LinkShareSenderDefaultsController($this->createStub(IRequest::class), $settings, $session);
	}

	public function testASignedInUserGetsTheDialogDefaults(): void {
		$defaults = [
			'defaultExpiry' => '7d',
			'expiryChoices' => ['24h', '7d', '30d'],
			'reminderHours' => 48,
			'passphraseWords' => ['appel', 'boom'],
		];
		$settings = $this->createMock(LinkShareSenderSettings::class);
		$settings->expects($this->once())->method('forDialog')->willReturn($defaults);

		$response = $this->controller($settings, true)->index();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame($defaults, $response->getData());
	}

	public function testNoSessionIsUnauthorizedAndReadsNothing(): void {
		$settings = $this->createMock(LinkShareSenderSettings::class);
		$settings->expects($this->never())->method('forDialog');

		$response = $this->controller($settings, false)->index();

		$this->assertSame(401, $response->getStatus());
	}
}
