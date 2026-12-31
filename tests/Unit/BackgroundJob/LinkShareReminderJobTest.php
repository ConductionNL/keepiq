<?php

/**
 * Unit tests for LinkShareReminderJob.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\BackgroundJob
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

namespace OCA\Keepiq\Tests\Unit\BackgroundJob;

use DateTime;
use OCA\Keepiq\BackgroundJob\HourlyJob;
use OCA\Keepiq\BackgroundJob\LinkShareReminderJob;
use OCA\Keepiq\Service\LinkShareReminders;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * The hourly job hands its clock's time to the link share reminders and keeps a failure inside the job.
 */
#[CoversClass(LinkShareReminderJob::class)]
#[CoversClass(HourlyJob::class)]
class LinkShareReminderJobTest extends TestCase {
	/**
	 * The job runs hourly and reminds with the time of its clock.
	 *
	 * @return void
	 */
	public function testRunsHourlyWithTheClocksTime(): void {
		$now = new DateTime('2026-12-20T09:00:00Z');
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getDateTime')->willReturn($now);
		$reminders = $this->createMock(LinkShareReminders::class);
		$reminders->expects($this->once())->method('remindUnopened')->with($now)->willReturn(2);
		$job = new LinkShareReminderJob($time, $reminders, $this->createStub(LoggerInterface::class));

		(new ReflectionMethod($job, 'run'))->invoke($job, null);

		$this->assertSame(3600, $job->getInterval());
	}//end testRunsHourlyWithTheClocksTime()

	/**
	 * A failing pass is logged with the job's own prefix and does not escape the job.
	 *
	 * @return void
	 */
	public function testAFailingPassIsLoggedNotThrown(): void {
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime());
		$reminders = $this->createStub(LinkShareReminders::class);
		$reminders->method('remindUnopened')->willThrowException(new RuntimeException('database gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('Keepiq: link share reminders failed: database gone');
		$job = new LinkShareReminderJob($time, $reminders, $logger);

		(new ReflectionMethod($job, 'run'))->invoke($job, null);
	}//end testAFailingPassIsLoggedNotThrown()
}//end class
