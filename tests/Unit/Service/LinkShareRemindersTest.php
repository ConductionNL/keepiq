<?php

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use OCA\Keepiq\Db\AuditEntry;
use OCA\Keepiq\Db\AuditEntryMapper;
use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Service\LinkShareAuditTrail;
use OCA\Keepiq\Service\LinkShareMail;
use OCA\Keepiq\Service\LinkShareReminders;
use OCA\Keepiq\Service\LinkShareSenderSettings;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * keepiq-share-sender REQ-KSS-005: one reminder for an unopened share, with a fixed clock.
 */
#[AllowMockObjectsWithoutExpectations]
class LinkShareRemindersTest extends TestCase {
	private $shares;
	private $audit;
	private $settings;
	private $mail;
	private $trail;
	/** @var array<string, AuditEntry[]> */
	private array $entries = [];

	protected function setUp(): void {
		$this->shares = $this->createMock(LinkShareMapper::class);
		$this->audit = $this->createMock(AuditEntryMapper::class);
		$this->audit->method('findByObject')
			->willReturnCallback(fn (string $type, string $id) => ($this->entries[$id] ?? []));
		$this->settings = $this->createMock(LinkShareSenderSettings::class);
		$this->settings->method('reminderHours')->willReturn(48);
		$this->mail = $this->createMock(LinkShareMail::class);
		$this->trail = $this->createMock(LinkShareAuditTrail::class);
		// The real trail would write this entry; the double does it by hand.
		$this->trail->method('recordAutomaticReminder')
			->willReturnCallback(function (string $id): void {
				$entry = new AuditEntry();
				$entry->setEventType('link_share.reminded');
				$this->entries[$id][] = $entry;
			});
	}

	private function reminders(): LinkShareReminders {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRoute')->willReturn('/p');
		$urls->method('getAbsoluteURL')->willReturnArgument(0);
		return new LinkShareReminders($this->shares, $this->audit, $this->settings, $this->mail, $this->trail, $urls);
	}

	private function share(string $id): LinkShare {
		$share = new LinkShare();
		$share->setId($id);
		$share->setToken('t-' . $id);
		$share->setRecipientEmail('fatima@example.org');
		return $share;
	}

	public function testAShareNotOpenedIn48HoursGetsOneReminderAndASecondRunSendsNone(): void {
		$now = new DateTime('2026-12-16T12:00:00Z');
		$this->shares->expects($this->exactly(2))->method('findUnservedCreatedBefore')
			->with($this->callback(static fn (DateTime $before) => $before->format('c') === '2026-12-14T12:00:00+00:00'), $now)
			->willReturn([$this->share('l1')]);
		$this->mail->expects($this->once())->method('send')
			->with($this->anything(), '/p/share/link/t-l1')
			->willReturn(true);

		$this->assertSame(1, $this->reminders()->remindUnopened($now));
		$this->assertSame(0, $this->reminders()->remindUnopened($now));
	}

	public function testAnOpenedShareIsNotReminded(): void {
		$opened = new AuditEntry();
		$opened->setEventType('link_share.opened');
		$this->entries['l2'] = [$opened];
		$this->shares->method('findUnservedCreatedBefore')->willReturn([$this->share('l2')]);
		$this->mail->expects($this->never())->method('send');

		$this->assertSame(0, $this->reminders()->remindUnopened(new DateTime()));
	}

	public function testAShareTheSenderRemindedByHandIsNotRemindedAgain(): void {
		$manual = new AuditEntry();
		$manual->setEventType('link_share.reminded');
		$this->entries['l3'] = [$manual];
		$this->shares->method('findUnservedCreatedBefore')->willReturn([$this->share('l3')]);
		$this->mail->expects($this->never())->method('send');

		$this->assertSame(0, $this->reminders()->remindUnopened(new DateTime()));
	}

	public function testAFailedMailIsRecordedSoItIsNotRetriedEveryHour(): void {
		$this->shares->method('findUnservedCreatedBefore')->willReturn([$this->share('l4')]);
		$this->mail->expects($this->once())->method('send')->willReturn(false);

		$this->assertSame(0, $this->reminders()->remindUnopened(new DateTime()));
		$this->assertSame(0, $this->reminders()->remindUnopened(new DateTime()));
	}
}
