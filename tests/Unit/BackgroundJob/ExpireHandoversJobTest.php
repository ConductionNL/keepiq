<?php

/**
 * Unit tests for ExpireHandoversJob: expire then remind, one failing step never stops the next.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\BackgroundJob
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

namespace OCA\Keepiq\Tests\Unit\BackgroundJob;

use DateTime;
use OCA\Keepiq\BackgroundJob\ExpireHandoversJob;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverReminders;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-an-item-expires-unseen-and-leaves-nothing-behind-req-pho-008
 */
class ExpireHandoversJobTest extends TestCase {
	private HandoverExpiry&MockObject $expiry;
	private HandoverReminders&MockObject $reminders;
	private LoggerInterface&MockObject $logger;
	private ExpireHandoversJob $job;

	protected function setUp(): void {
		$this->expiry = $this->createMock(HandoverExpiry::class);
		$this->reminders = $this->createMock(HandoverReminders::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->job = new ExpireHandoversJob(
			$this->createStub(ITimeFactory::class),
			$this->expiry,
			$this->reminders,
			$this->logger,
		);
	}//end setUp()

	private function runJob(): void {
		(new ReflectionMethod($this->job, 'run'))->invoke($this->job, null);
	}//end runJob()

	public function testRunsEveryStepOnceAndLogsOnlyWhatChanged(): void {
		$this->expiry->expects($this->once())->method('expireDue')->with($this->isInstanceOf(DateTime::class))->willReturn(2);
		$this->reminders->expects($this->once())->method('remindClients')->willReturn(0);
		$this->reminders->expects($this->once())->method('remindStaff')->willReturn(5);
		$logged = [];
		$this->logger->method('info')->willReturnCallback(function (string $message) use (&$logged): void {
			$logged[] = $message;
		});
		$this->logger->expects($this->never())->method('error');

		$this->runJob();

		$this->assertSame(['Keepiq: handover expiry: 2', 'Keepiq: handover staff reminders: 5'], $logged);
	}//end testRunsEveryStepOnceAndLogsOnlyWhatChanged()

	public function testAFailingStepIsLoggedAndTheNextStepsStillRun(): void {
		$this->expiry->expects($this->once())->method('expireDue')->willThrowException(new RuntimeException('db down'));
		$this->reminders->expects($this->once())->method('remindClients')->willReturn(1);
		$this->reminders->expects($this->once())->method('remindStaff')->willReturn(0);
		$errors = [];
		$this->logger->method('error')->willReturnCallback(function (string $message, array $context) use (&$errors): void {
			$errors[] = [$message, $context['exception']->getMessage()];
		});
		$this->logger->expects($this->once())->method('info')->with('Keepiq: handover client reminders: 1');

		$this->runJob();

		$this->assertSame([['Keepiq: handover expiry failed', 'db down']], $errors);
	}//end testAFailingStepIsLoggedAndTheNextStepsStillRun()

	#[AllowMockObjectsWithoutExpectations]
	public function testTheJobRunsHourly(): void {
		$this->assertSame(3600, $this->job->getInterval());
	}//end testTheJobRunsHourly()
}//end class
