<?php

/**
 * Unit tests for the handover background jobs.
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

use OCA\Keepiq\BackgroundJob\ExpireHandoversJob;
use OCA\Keepiq\BackgroundJob\HandoverAuditReconcileJob;
use OCA\Keepiq\BackgroundJob\HandoverRetentionJob;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverNotices;
use OCA\Keepiq\Service\Handover\HandoverReconciler;
use OCA\Keepiq\Service\Handover\HandoverReminders;
use OCA\Keepiq\Service\Handover\HandoverRetention;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * The hourly expiry and reminder job, the daily retention purge and the daily audit reconciliation.
 */
class HandoverJobsRunTest extends TestCase {
	/**
	 * Run a job's protected run() once.
	 *
	 * @param TimedJob $job The job
	 *
	 * @return void
	 */
	private function runJob(TimedJob $job): void {
		(new ReflectionMethod($job, 'run'))->invoke($job, null);
	}//end runJob()

	/**
	 * Every step runs, a step that counts is logged, and a failing step does not stop the next.
	 *
	 * @return void
	 */
	public function testExpiryJobRunsEveryStepEvenWhenOneFails(): void {
		$expiry = $this->createMock(HandoverExpiry::class);
		$expiry->method('expireDue')->willReturn(2);
		$reminders = $this->createMock(HandoverReminders::class);
		$reminders->method('remindClients')->willThrowException(new RuntimeException('down'));
		$reminders->expects($this->once())->method('remindStaff')->willReturn(0);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info');
		$logger->expects($this->once())->method('error');

		$job = new ExpireHandoversJob($this->createMock(ITimeFactory::class), $expiry, $reminders, $logger);
		$this->assertSame(3600, $job->getInterval());
		$this->runJob($job);
	}//end testExpiryJobRunsEveryStepEvenWhenOneFails()

	/**
	 * The retention job logs what it purged and survives a failure.
	 *
	 * @return void
	 */
	public function testRetentionJobLogsAndSurvivesFailure(): void {
		$retention = $this->createMock(HandoverRetention::class);
		$retention->method('purge')->willReturnOnConsecutiveCalls(5, 0);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info');
		$job = new HandoverRetentionJob($this->createMock(ITimeFactory::class), $retention, $logger);
		$this->assertSame(86400, $job->getInterval());
		$this->runJob($job);
		$this->runJob($job);

		$failing = $this->createMock(HandoverRetention::class);
		$failing->method('purge')->willThrowException(new RuntimeException('db'));
		$errors = $this->createMock(LoggerInterface::class);
		$errors->expects($this->once())->method('error');
		$this->runJob(new HandoverRetentionJob($this->createMock(ITimeFactory::class), $failing, $errors));
	}//end testRetentionJobLogsAndSurvivesFailure()

	/**
	 * Build the reconcile job over a reconciler answer.
	 *
	 * @param array<string, mixed>|RuntimeException $answer   The reconciler answer or failure
	 * @param HandoverNotices                        $notices  The notices mock
	 * @param LoggerInterface                        $logger   The logger mock
	 * @param array<int, IUser>                      $admins   The admin users
	 *
	 * @return HandoverAuditReconcileJob
	 */
	private function reconcile(array|RuntimeException $answer, HandoverNotices $notices, LoggerInterface $logger, array $admins = []): HandoverAuditReconcileJob {
		$reconciler = $this->createMock(HandoverReconciler::class);
		if ($answer instanceof RuntimeException) {
			$reconciler->method('missing')->willThrowException($answer);
		} else {
			$reconciler->method('missing')->willReturn($answer);
		}

		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn($admins);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->with('admin')->willReturn($group);
		return new HandoverAuditReconcileJob($this->createMock(ITimeFactory::class), $reconciler, $notices, $groups, $logger);
	}//end reconcile()

	/**
	 * A gap is logged and every admin is told, naming at most twenty ids.
	 *
	 * @return void
	 */
	public function testReconcileTellsEveryAdminOfAGap(): void {
		$ids = [];
		for ($i = 0; $i < 25; $i++) {
			$ids['item-' . $i] = true;
		}

		$admin = $this->createMock(IUser::class);
		$admin->method('getUID')->willReturn('root');
		$notices = $this->createMock(HandoverNotices::class);
		$notices->expects($this->once())->method('staff')->with(
			'root',
			'handover_audit_gap',
			$this->callback(fn (array $p): bool => $p['count'] === 25 && substr_count($p['itemIds'], 'item-') === HandoverAuditReconcileJob::MAX_IDS),
			date('Y-m-d'),
			'handover_audit'
		);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		$this->runJob($this->reconcile($ids, $notices, $logger, [$admin]));
	}//end testReconcileTellsEveryAdminOfAGap()

	/**
	 * No gap says nothing, and a failing reconciliation is logged without notices.
	 *
	 * @return void
	 */
	public function testReconcileStaysQuietWithoutAGapAndLogsFailures(): void {
		$notices = $this->createMock(HandoverNotices::class);
		$notices->expects($this->never())->method('staff');
		$quiet = $this->createMock(LoggerInterface::class);
		$quiet->expects($this->never())->method('warning');
		$this->runJob($this->reconcile([], $notices, $quiet));

		$errors = $this->createMock(LoggerInterface::class);
		$errors->expects($this->once())->method('error');
		$this->runJob($this->reconcile(new RuntimeException('db'), $notices, $errors));
	}//end testReconcileStaysQuietWithoutAGapAndLogsFailures()
}//end class
