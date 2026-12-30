<?php

/**
 * Unit tests for PurgeBurntLinkSharesJob.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\BackgroundJob;

use DateTime;
use OCA\Keepiq\BackgroundJob\HourlyJob;
use OCA\Keepiq\BackgroundJob\PurgeBurntLinkSharesJob;
use OCA\Keepiq\Db\LinkShareMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * The hourly job removes the burnt link shares past their window with its
 * clock's time, logs a productive sweep and keeps a failure inside the job.
 */
#[CoversClass(PurgeBurntLinkSharesJob::class)]
#[CoversClass(HourlyJob::class)]
#[AllowMockObjectsWithoutExpectations]
class PurgeBurntLinkSharesJobTest extends TestCase {
	/**
	 * The mapper the job deletes through.
	 *
	 * @var LinkShareMapper&MockObject
	 */
	private LinkShareMapper&MockObject $mapper;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The clock's time.
	 *
	 * @var DateTime
	 */
	private DateTime $now;

	/**
	 * The job under test.
	 *
	 * @var PurgeBurntLinkSharesJob
	 */
	private PurgeBurntLinkSharesJob $job;

	/**
	 * Wire the job with mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->now = new DateTime('2026-12-24T09:00:00Z');
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getDateTime')->willReturn($this->now);
		$this->mapper = $this->createMock(LinkShareMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->job = new PurgeBurntLinkSharesJob(time: $time, mapper: $this->mapper, log: $this->logger);
	}//end setUp()

	/**
	 * Run the job's protected run() once.
	 *
	 * @return void
	 */
	private function runJob(): void {
		(new ReflectionMethod($this->job, 'run'))->invoke($this->job, null);
	}//end runJob()

	/**
	 * The job runs hourly, deletes with its clock's time and logs the count.
	 *
	 * @return void
	 */
	public function testDeletesWithTheClocksTimeAndLogsTheCount(): void {
		$this->mapper->expects($this->once())->method('deleteBurntExpiredBefore')->with($this->now)->willReturn(3);
		$this->logger->expects($this->once())->method('info')->with('Keepiq: removed 3 burnt link share(s)', ['app' => 'keepiq']);
		$this->logger->expects($this->never())->method('error');

		$this->runJob();

		$this->assertSame(3600, $this->job->getInterval());
	}//end testDeletesWithTheClocksTimeAndLogsTheCount()

	/**
	 * An empty sweep logs nothing.
	 *
	 * @return void
	 */
	public function testAnEmptySweepLogsNothing(): void {
		$this->mapper->expects($this->once())->method('deleteBurntExpiredBefore')->willReturn(0);
		$this->logger->expects($this->never())->method('info');
		$this->logger->expects($this->never())->method('error');

		$this->runJob();
	}//end testAnEmptySweepLogsNothing()

	/**
	 * A failing sweep is logged with the job's prefix and does not escape the job.
	 *
	 * @return void
	 */
	public function testAFailingSweepIsLoggedNotThrown(): void {
		$this->mapper->method('deleteBurntExpiredBefore')->willThrowException(new RuntimeException('database gone'));
		$this->logger->expects($this->once())->method('error')->with(
			'Keepiq: burnt link share purge failed: database gone',
			$this->arrayHasKey('exception')
		);

		$this->runJob();
	}//end testAFailingSweepIsLoggedNotThrown()
}//end class
