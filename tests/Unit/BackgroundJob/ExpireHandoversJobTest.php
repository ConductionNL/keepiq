<?php

/**
 * Tests for ExpireHandoversJob.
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
use OCA\Keepiq\BackgroundJob\ExpireHandoversJob;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * The hourly portal handover expiry (REQ-PHO-008).
 *
 * @covers \OCA\Keepiq\BackgroundJob\ExpireHandoversJob
 */
class ExpireHandoversJobTest extends TestCase {
	/**
	 * The items mapper.
	 *
	 * @var HandoverItemMapper&MockObject
	 */
	private HandoverItemMapper&MockObject $items;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The job under test.
	 *
	 * @var ExpireHandoversJob
	 */
	private ExpireHandoversJob $job;

	/**
	 * Wire the job with mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->items  = $this->createMock(HandoverItemMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->job    = new ExpireHandoversJob(
			time: $this->createMock(ITimeFactory::class),
			items: $this->items,
			logger: $this->logger
		);
	}//end setUp()

	/**
	 * Run the protected job body.
	 *
	 * @return void
	 */
	private function runJob(): void {
		(new ReflectionMethod($this->job, 'run'))->invoke($this->job, null);
	}//end runJob()

	/**
	 * The job runs hourly, as the requirement says.
	 *
	 * @return void
	 */
	public function testRunsHourly(): void {
		$this->assertSame(3600, $this->job->getInterval());
	}//end testRunsHourly()

	/**
	 * The test login for Waterschap Rijnmonden, never shown, expires on the
	 * job's run: the mapper is asked to expire against the current time and
	 * the count is logged.
	 *
	 * @return void
	 */
	public function testExpiresDueItemsAndLogsTheCount(): void {
		$before = new DateTime();
		$this->items->expects($this->once())->method('expireDue')->with(
			$this->callback(static fn (DateTime $now): bool => $now >= $before && $now <= new DateTime())
		)->willReturn(2);
		$this->logger->expects($this->once())->method('info')->with('Keepiq: expired 2 handover items', ['app' => 'keepiq']);
		$this->logger->expects($this->never())->method('error');

		$this->runJob();
	}//end testExpiresDueItemsAndLogsTheCount()

	/**
	 * Nothing due logs nothing.
	 *
	 * @return void
	 */
	public function testNothingDueLogsNothing(): void {
		$this->items->method('expireDue')->willReturn(0);
		$this->logger->expects($this->never())->method('info');

		$this->runJob();
	}//end testNothingDueLogsNothing()

	/**
	 * A failing run is logged, not thrown.
	 *
	 * @return void
	 */
	public function testAFailureIsLoggedNotThrown(): void {
		$this->items->method('expireDue')->willThrowException(new RuntimeException('database gone'));
		$this->logger->expects($this->once())->method('error')->with(
			'Keepiq: handover expiry failed: database gone',
			$this->arrayHasKey('exception')
		);

		$this->runJob();
	}//end testAFailureIsLoggedNotThrown()
}//end class
