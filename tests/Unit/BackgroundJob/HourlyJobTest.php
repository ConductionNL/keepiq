<?php

/**
 * Unit tests for HourlyJob.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\BackgroundJob
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\BackgroundJob;

use OCA\Keepiq\BackgroundJob\HourlyJob;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * An hourly job runs its work once an hour and keeps a failure inside itself, logged as an error.
 *
 * @covers \OCA\Keepiq\BackgroundJob\HourlyJob
 */
class HourlyJobTest extends TestCase {
	/**
	 * A job whose hourly work counts its runs and optionally throws.
	 *
	 * @param LoggerInterface $logger  The logger the job reports a failure to
	 * @param RuntimeException|null $failure The error the work throws, if any
	 *
	 * @return HourlyJob
	 */
	private function job(LoggerInterface $logger, ?RuntimeException $failure): HourlyJob {
		return new class (
			$this->createStub(ITimeFactory::class),
			$logger,
			'Hourly sweep failed: ',
			$failure
		) extends HourlyJob {
			/**
			 * How many times the hourly work ran.
			 *
			 * @var int
			 */
			public int $runs = 0;

			/**
			 * Build the job.
			 *
			 * @param ITimeFactory          $time    The time factory
			 * @param LoggerInterface       $logger  The logger
			 * @param string                $failure The log line prefix
			 * @param RuntimeException|null $error   The error to throw
			 */
			public function __construct(ITimeFactory $time, LoggerInterface $logger, string $failure, private ?RuntimeException $error) {
				parent::__construct(time: $time, logger: $logger, failure: $failure);
			}

			/**
			 * Count the run, then fail when told to.
			 *
			 * @return void
			 */
			protected function runHourly(): void {
				$this->runs++;
				if ($this->error !== null) {
					throw $this->error;
				}
			}
		};
	}//end job()

	/**
	 * Run the job's protected run() once.
	 *
	 * @param HourlyJob $job The job
	 *
	 * @return void
	 */
	private function runJob(HourlyJob $job): void {
		(new ReflectionMethod($job, 'run'))->invoke($job, null);
	}//end runJob()

	/**
	 * The job runs every hour.
	 *
	 * @return void
	 */
	public function testItRunsEveryHour(): void {
		$job = $this->job($this->createStub(LoggerInterface::class), null);

		$this->assertSame(expected: 3600, actual: $job->getInterval());
	}//end testItRunsEveryHour()

	/**
	 * A good run does the work and logs nothing.
	 *
	 * @return void
	 */
	public function testASuccessfulRunLogsNothing(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('error');
		$job = $this->job($logger, null);

		$this->runJob($job);

		$this->assertSame(expected: 1, actual: $job->runs);
	}//end testASuccessfulRunLogsNothing()

	/**
	 * A failing run is not thrown; it is logged as an error after the failure prefix.
	 *
	 * @return void
	 */
	public function testAFailureIsLoggedAndNotThrown(): void {
		$error = new RuntimeException('disk full');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'Hourly sweep failed: disk full',
			['exception' => $error, 'app' => 'keepiq']
		);
		$job = $this->job($logger, $error);

		$this->runJob($job);

		$this->assertSame(expected: 1, actual: $job->runs);
	}//end testAFailureIsLoggedAndNotThrown()
}//end class
