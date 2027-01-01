<?php

/**
 * Tests for the daily handover retention job.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\BackgroundJob;

use DateTime;
use OCA\Keepiq\BackgroundJob\HandoverRetentionJob;
use OCA\Keepiq\Service\Handover\HandoverRetention;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * The job runs the retention purge once a day, logs what it purged, and never lets a failure escape.
 */
class HandoverRetentionJobTest extends TestCase {

	/**
	 * The retention service the job delegates to.
	 *
	 * @var HandoverRetention&MockObject
	 */
	private HandoverRetention&MockObject $retention;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The job under test.
	 *
	 * @var HandoverRetentionJob
	 */
	private HandoverRetentionJob $job;

	/**
	 * Wire the job with mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->retention = $this->createMock(type: HandoverRetention::class);
		$this->logger = $this->createMock(type: LoggerInterface::class);
		$this->job = new HandoverRetentionJob(
			time: $this->createStub(type: ITimeFactory::class),
			retention: $this->retention,
			logger: $this->logger,
		);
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
	 * The job runs once a day and may wait for a quiet moment.
	 *
	 * @return void
	 */
	#[AllowMockObjectsWithoutExpectations]
	public function testItRunsDailyAndIsTimeInsensitive(): void {
		$this->assertSame(expected: 86400, actual: $this->job->getInterval());
		$this->assertFalse(condition: $this->job->isTimeSensitive());
	}//end testItRunsDailyAndIsTimeInsensitive()

	/**
	 * A purge that removed handovers is logged with its count.
	 *
	 * @return void
	 */
	public function testAPurgeThatRemovedHandoversIsLoggedWithItsCount(): void {
		$this->retention->expects($this->once())->method('purge')->with($this->isInstanceOf(className: DateTime::class))->willReturn(3);
		$this->logger->expects($this->once())
			->method('info')
			->with($this->stringContains(string: 'purged 3 handover(s)'), ['app' => 'keepiq']);
		$this->logger->expects($this->never())->method('error');

		$this->runJob();
	}//end testAPurgeThatRemovedHandoversIsLoggedWithItsCount()

	/**
	 * A purge that removed nothing logs nothing.
	 *
	 * @return void
	 */
	public function testAPurgeThatRemovedNothingLogsNothing(): void {
		$this->retention->expects($this->once())->method('purge')->willReturn(0);
		$this->logger->expects($this->never())->method('info');
		$this->logger->expects($this->never())->method('error');

		$this->runJob();
	}//end testAPurgeThatRemovedNothingLogsNothing()

	/**
	 * A failing purge is logged as an error and does not escape the job.
	 *
	 * @return void
	 */
	public function testAFailingPurgeIsLoggedAndDoesNotEscape(): void {
		$failure = new RuntimeException('database gone');
		$this->retention->expects($this->once())->method('purge')->willThrowException($failure);
		$this->logger->expects($this->once())
			->method('error')
			->with($this->stringContains(string: 'retention purge failed'), ['app' => 'keepiq', 'exception' => $failure]);

		$this->runJob();
	}//end testAFailingPurgeIsLoggedAndDoesNotEscape()
}//end class
