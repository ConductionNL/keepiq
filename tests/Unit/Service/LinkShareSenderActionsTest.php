<?php

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Service\LinkShareAuditTrail;
use OCA\Keepiq\Service\LinkShareMail;
use OCA\Keepiq\Service\LinkShareSenderActions;
use OCA\Keepiq\Service\ShareAuthorizationService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * keepiq-share-sender REQ-KSS-004: resend, remind and the passphrase read out.
 */
#[AllowMockObjectsWithoutExpectations]
class LinkShareSenderActionsTest extends TestCase {
	private $mapper;
	private $auth;
	private $mail;
	private $audit;

	protected function setUp(): void {
		$this->mapper = $this->createMock(LinkShareMapper::class);
		$this->auth = $this->createMock(ShareAuthorizationService::class);
		$this->mail = $this->createMock(LinkShareMail::class);
		$this->audit = $this->createMock(LinkShareAuditTrail::class);

		$share = new LinkShare();
		$share->setId('l1');
		$share->setSecretId('s1');
		$share->setToken('tok');
		$this->mapper->method('findById')->willReturn($share);
	}

	private function actions(): LinkShareSenderActions {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRoute')->willReturn('/apps/keepiq/p');
		$urls->method('getAbsoluteURL')->willReturnCallback(static fn (string $p) => 'https://cloud.example' . $p);
		return new LinkShareSenderActions($this->mapper, $this->auth, $this->mail, $this->audit, $urls);
	}

	public function testResendMailsTheSameLinkAndRecordsIt(): void {
		$this->auth->expects($this->once())->method('assertMayReshare')->with('s1', 'mila');
		$this->mail->expects($this->once())->method('send')
			->with($this->anything(), 'https://cloud.example/apps/keepiq/p/share/link/tok')
			->willReturn(true);
		$this->audit->expects($this->once())->method('recordSenderAction')
			->with('mila', 'link_share.resent', 'l1', ['mailSent' => true]);

		$this->assertTrue($this->actions()->resend('l1', 'mila'));
	}

	public function testARemindIsRecordedAsAManualReminder(): void {
		$this->mail->method('send')->willReturn(false);
		$this->audit->expects($this->once())->method('recordSenderAction')
			->with('mila', 'link_share.reminded', 'l1', ['mailSent' => false, 'automatic' => false]);

		$this->assertFalse($this->actions()->remind('l1', 'mila'));
	}

	public function testThePassphraseReadOutIsAnEntryWithoutThePassphrase(): void {
		$this->mail->expects($this->never())->method('send');
		$this->audit->expects($this->once())->method('recordSenderAction')
			->with('mila', 'link_share.passphrase_read_out', 'l1');

		$this->actions()->recordPassphraseReadOut('l1', 'mila');
	}

	public function testAUserWhoMayNotShareTheItemGetsNotFoundAndNothingHappens(): void {
		$this->auth->method('assertMayReshare')->willThrowException(new DoesNotExistException('Secret not found'));
		$this->mail->expects($this->never())->method('send');
		$this->audit->expects($this->never())->method('recordSenderAction');

		$this->expectException(DoesNotExistException::class);
		$this->actions()->resend('l1', 'eve');
	}

	public function testAGoneShareIsNotFound(): void {
		$mapper = $this->createStub(LinkShareMapper::class);
		$mapper->method('findById')->willThrowException(new DoesNotExistException('gone'));
		$this->mapper = $mapper;
		$this->audit->expects($this->never())->method('recordSenderAction');

		$this->expectException(DoesNotExistException::class);
		$this->actions()->recordPassphraseReadOut('l1', 'mila');
	}
}
