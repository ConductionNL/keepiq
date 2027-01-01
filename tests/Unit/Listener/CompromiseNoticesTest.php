<?php

/**
 * Unit tests for CompromiseNotices.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Listener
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

namespace OCA\Keepiq\Tests\Unit\Listener;

use OCA\Keepiq\Event\SuiteMigrationCompletedEvent;
use OCA\Keepiq\Listener\CompromiseNotices;
use PHPUnit\Framework\TestCase;

/**
 * One migration tells each owner once, however many of their secrets it touched.
 *
 * @covers \OCA\Keepiq\Listener\CompromiseNotices
 */
class CompromiseNoticesTest extends TestCase {
	/**
	 * A fresh notice tracker over a completed migration.
	 *
	 * @return CompromiseNotices
	 */
	private function notices(): CompromiseNotices {
		return new CompromiseNotices(
			event: new SuiteMigrationCompletedEvent(oldSuiteId: 'old', newSuiteId: 'new', migrationId: 'm1')
		);
	}//end notices()

	/**
	 * The tracker keeps the migration it was built for.
	 *
	 * @return void
	 */
	public function testItKeepsTheMigrationEvent(): void {
		$notices = $this->notices();

		$this->assertSame(expected: 'm1', actual: $notices->event->getMigrationId());
	}//end testItKeepsTheMigrationEvent()

	/**
	 * An owner nobody has told yet is not skipped.
	 *
	 * @return void
	 */
	public function testAnOwnerNotToldYetIsNotSkipped(): void {
		$this->assertFalse($this->notices()->skips(ownerId: 'alice'));
	}//end testAnOwnerNotToldYetIsNotSkipped()

	/**
	 * Once told, an owner is skipped; other owners are not.
	 *
	 * @return void
	 */
	public function testAnOwnerIsToldOnce(): void {
		$notices = $this->notices();

		$notices->told(ownerId: 'alice');

		$this->assertTrue($notices->skips(ownerId: 'alice'));
		$this->assertFalse($notices->skips(ownerId: 'bob'));
	}//end testAnOwnerIsToldOnce()

	/**
	 * An empty owner id has nobody to tell and is always skipped.
	 *
	 * @return void
	 */
	public function testAnEmptyOwnerIdIsAlwaysSkipped(): void {
		$this->assertTrue($this->notices()->skips(ownerId: ''));
	}//end testAnEmptyOwnerIdIsAlwaysSkipped()

	/**
	 * Each migration has its own tracker: telling an owner in one does not skip them in another.
	 *
	 * @return void
	 */
	public function testTrackersDoNotShareState(): void {
		$first = $this->notices();
		$second = $this->notices();

		$first->told(ownerId: 'alice');

		$this->assertFalse($second->skips(ownerId: 'alice'));
	}//end testTrackersDoNotShareState()
}//end class
