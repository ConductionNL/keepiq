<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Service\LinkShareMail;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The share mail (REQ-KSR-001, REQ-KSR-005): names the share, never the
 * secret or passphrase, footer lines only from app config.
 *
 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-recipient-gets-a-mail-from-conduction-without-the-secret-req-ksr-001
 */
#[AllowMockObjectsWithoutExpectations]
class LinkShareMailTest extends TestCase {

	/** @var string[] Every text put into the template. */
	private array $written = [];

	private IMailer&MockObject $mailer;

	private IAppConfig&MockObject $appConfig;

	/**
	 * @return void
	 */
	protected function setUp(): void {
		$this->written  = [];
		$template       = $this->createStub(IEMailTemplate::class);
		$capture        = function (...$args): void {
			foreach ($args as $arg) {
				if (is_string($arg) === true) {
					$this->written[] = $arg;
				}
			}
		};
		foreach (['setSubject', 'addHeading', 'addBodyText', 'addBodyListItem', 'addBodyButton', 'addFooter'] as $method) {
			$template->method($method)->willReturnCallback($capture);
		}

		$this->mailer = $this->createMock(IMailer::class);
		$this->mailer->method('createEMailTemplate')->willReturn($template);
		$this->mailer->method('validateMailAddress')->willReturnCallback(fn (string $a): bool => str_contains($a, '@'));
		$this->appConfig = $this->createMock(IAppConfig::class);
	}//end setUp()

	/**
	 * @param array<string,string> $config     The footer app config
	 * @param string|null          $staffEmail The staff member's address, null for none
	 *
	 * @return LinkShareMail
	 */
	private function mail(array $config, ?string $staffEmail = 'noor@conduction.nl'): LinkShareMail {
		$this->appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key): string => ($config[$key] ?? ''));
		$secret = new Secret();
		$secret->setName('Beheeraccount Nextcloud');
		$secret->setTypeId('login');
		$secrets = $this->createStub(SecretMapper::class);
		$secrets->method('findById')->willReturn($secret);
		$staff = $this->createStub(IUser::class);
		$staff->method('getEMailAddress')->willReturn($staffEmail);
		$staff->method('getDisplayName')->willReturn('Noor de Vries');
		$users = $this->createStub(IUserManager::class);
		$users->method('getDisplayName')->willReturn('Noor de Vries');
		$users->method('get')->willReturn($staff);
		$l10n = $this->createStub(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $text, array $params = []): string => vsprintf($text, $params));

		$mail = $this->getMockBuilder(LinkShareMail::class)
			->setConstructorArgs([$this->mailer, $this->appConfig, $users, $secrets, $l10n, $this->createStub(LoggerInterface::class)])
			->onlyMethods(['senderAddress'])
			->getMock();
		$mail->method('senderAddress')->willReturn('noreply@conduction.cloud');

		return $mail;
	}//end mail()

	/**
	 * @return LinkShare
	 */
	private function share(): LinkShare {
		$share = new LinkShare();
		$share->setId('ls-1');
		$share->setSecretId('s-1');
		$share->setCreatedBy('noor');
		$share->setEncryptedSecretSnapshot('CIPHERTEXT-NEVER-IN-MAIL');
		$share->setArgon2idSalt('SALT-NEVER-IN-MAIL');
		$share->setRecipientName('Fatima el Idrissi');
		$share->setRecipientEmail('fatima@zuiddrecht.example');
		$share->setEnvironment('Zuiddrecht productie');
		$share->setExpiresAt(new DateTime('2026-12-21 17:00'));

		return $share;
	}//end share()

	/**
	 * @return void
	 */
	public function testTheMailNamesTheShareAndNotTheSecret(): void {
		$this->mail(config: ['mail_footer_kvk' => '76741850'])->render(linkShare: $this->share(), linkUrl: 'https://x.example/share/link/TOKEN');
		$all = implode("\n", $this->written);

		foreach (['Fatima el Idrissi', 'Beheeraccount Nextcloud', 'login', 'Zuiddrecht productie', '2026-12-21 17:00', 'works once', 'https://x.example/share/link/TOKEN', 'Noor de Vries'] as $expected) {
			$this->assertStringContainsString(needle: $expected, haystack: $all);
		}

		$this->assertStringNotContainsString(needle: 'CIPHERTEXT', haystack: $all);
		$this->assertStringNotContainsString(needle: 'SALT', haystack: $all);
	}//end testTheMailNamesTheShareAndNotTheSecret()

	/**
	 * @return void
	 */
	public function testAShareWithoutRecipientNameOrEnvironmentLeavesThemOut(): void {
		$share = $this->share();
		$share->setRecipientName('  ');
		$share->setEnvironment('');
		$this->mail(config: [])->render(linkShare: $share, linkUrl: 'https://x.example/share/link/TOKEN');

		$this->assertContains(needle: 'Hello,', haystack: $this->written);
		$this->assertNotContains(needle: 'Environment', haystack: $this->written);
		$this->assertContains(needle: 'Beheeraccount Nextcloud', haystack: $this->written);
		$this->assertContains(needle: 'Label', haystack: $this->written);
	}//end testAShareWithoutRecipientNameOrEnvironmentLeavesThemOut()

	/**
	 * @return void
	 */
	public function testTheClosingParagraphsFollowTheButtonInOrder(): void {
		$this->mail(config: [])->render(linkShare: $this->share(), linkUrl: 'https://x.example/share/link/TOKEN');

		$written = array_values(array: array_filter(array: $this->written, callback: fn (string $text): bool => $text !== ''));
		$button  = array_search(needle: 'Open the link', haystack: $written, strict: true);
		$this->assertIsInt(actual: $button);
		$this->assertSame(
			expected: [
				'Open the link',
				'https://x.example/share/link/TOKEN',
				'Or copy this link into your browser: https://x.example/share/link/TOKEN',
				'You get the passphrase from Noor de Vries in another way, never in this mail.',
				'Not sure this mail is from Conduction? Reply to it, or call us before you open the link.',
				'Kind regards, Noor de Vries',
			],
			actual: array_slice(array: $written, offset: $button, length: 6)
		);
	}//end testTheClosingParagraphsFollowTheButtonInOrder()

	/**
	 * @return void
	 */
	public function testTheFooterTakesOnlyConfiguredLines(): void {
		$this->mail(config: ['mail_footer_kvk' => '76741850', 'mail_footer_support_phone' => ''])->render(linkShare: $this->share(), linkUrl: 'https://x');

		$footer = end($this->written);
		$this->assertSame(expected: 'Conduction · KvK 76741850', actual: $footer);
	}//end testTheFooterTakesOnlyConfiguredLines()

	/**
	 * @return void
	 */
	public function testItSendsFromConductionWithReplyToTheStaffMember(): void {
		$message = $this->createMock(IMessage::class);
		$message->expects($this->once())->method('setFrom')->with($this->callback(fn (array $from): bool => $from === ['noreply@conduction.cloud' => 'Conduction']));
		$message->expects($this->once())->method('setTo')->with(['fatima@zuiddrecht.example' => 'Fatima el Idrissi']);
		$message->expects($this->once())->method('setReplyTo')->with(['noor@conduction.nl' => 'Noor de Vries']);
		$this->mailer->method('createMessage')->willReturn($message);
		$this->mailer->expects($this->once())->method('send');

		$this->assertTrue(condition: $this->mail(config: [])->send(linkShare: $this->share(), linkUrl: 'https://x'));
	}//end testItSendsFromConductionWithReplyToTheStaffMember()

	/**
	 * @return void
	 */
	public function testNoAddressSendsNothing(): void {
		$share = $this->share();
		$share->setRecipientEmail(null);
		$this->mailer->expects($this->never())->method('send');

		$this->assertFalse(condition: $this->mail(config: [])->send(linkShare: $share, linkUrl: 'https://x'));
	}//end testNoAddressSendsNothing()

	/**
	 * @return void
	 */
	public function testTheFooterNamesTheAddressAndTheSupportPhone(): void {
		$config = ['mail_footer_kvk' => '76741850', 'mail_footer_address' => 'Stationsplein 1, Utrecht', 'mail_footer_support_phone' => '020 1234567'];
		$this->mail(config: $config)->render(linkShare: $this->share(), linkUrl: 'https://x');

		$this->assertSame(expected: 'Conduction · KvK 76741850 · Stationsplein 1, Utrecht · Support 020 1234567', actual: end($this->written));
	}//end testTheFooterNamesTheAddressAndTheSupportPhone()

	/**
	 * @return void
	 */
	public function testAStaffMemberWithoutAnAddressGetsNoReplyTo(): void {
		$message = $this->createMock(type: IMessage::class);
		$message->expects($this->never())->method('setReplyTo');
		$this->mailer->method('createMessage')->willReturn($message);
		$this->mailer->expects($this->once())->method('send');

		$this->assertTrue(condition: $this->mail(config: [], staffEmail: null)->send(linkShare: $this->share(), linkUrl: 'https://x'));
	}//end testAStaffMemberWithoutAnAddressGetsNoReplyTo()

	/**
	 * @return void
	 */
	public function testAFailedSendIsReportedAsNotSent(): void {
		$this->mailer->method('createMessage')->willReturn($this->createMock(type: IMessage::class));
		$this->mailer->method('send')->willThrowException(new \RuntimeException(message: 'fatima@zuiddrecht.example is refused'));

		$this->assertFalse(condition: $this->mail(config: [])->send(linkShare: $this->share(), linkUrl: 'https://x'));
	}//end testAFailedSendIsReportedAsNotSent()

	/**
	 * @return void
	 */
	public function testAnInvalidAddressSendsNothing(): void {
		$share = $this->share();
		$share->setRecipientEmail('not-an-address');
		$this->mailer->expects($this->never())->method('send');

		$this->assertFalse(condition: $this->mail(config: [])->send(linkShare: $share, linkUrl: 'https://x'));
	}//end testAnInvalidAddressSendsNothing()
}//end class
