<?php

/**
 * Unit tests for ClientDirectoryRequestedEvent.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Event\Handover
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

namespace OCA\Keepiq\Tests\Unit\Event\Handover;

use OCA\Keepiq\Event\Handover\ClientDirectoryRequestedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The shared answer handling of the client directory events: rows are cleaned one by one, refusals counted.
 */
#[CoversClass(ClientDirectoryRequestedEvent::class)]
class ClientDirectoryRequestedEventTest extends TestCase {
	/**
	 * A directory event that keeps rows with a name.
	 *
	 * @return ClientDirectoryRequestedEvent
	 */
	private function event(): ClientDirectoryRequestedEvent {
		return new class extends ClientDirectoryRequestedEvent {
			/**
			 * Keep a row only when its name is usable text.
			 *
			 * @param array<string, mixed> $row The row.
			 *
			 * @return array<string, string>|null
			 */
			protected function acceptRow(array $row): ?array {
				$name = $this->text(row: $row, key: 'name');
				if ($name === null) {
					return null;
				}

				return ['name' => $name];
			}//end acceptRow()
		};
	}//end event()

	/**
	 * Before any answer the event is unanswered and empty.
	 *
	 * @return void
	 */
	public function testStartsUnanswered(): void {
		$event = $this->event();

		$this->assertFalse($event->isAnswered());
		$this->assertSame([], $event->getRows());
		$this->assertSame(0, $event->getRefusedCount());
	}//end testStartsUnanswered()

	/**
	 * Accepted rows are kept trimmed; non-arrays and rows the event refuses are counted, not kept.
	 *
	 * @return void
	 */
	public function testAnswerKeepsCleanRowsAndCountsRefusals(): void {
		$event = $this->event();

		$event->answer(rows: [['name' => '  Acme  '], 'not a row', ['name' => '   '], ['name' => 42], ['other' => 'x'], ['name' => 'Beta']]);

		$this->assertTrue($event->isAnswered());
		$this->assertSame([['name' => 'Acme'], ['name' => 'Beta']], $event->getRows());
		$this->assertSame(4, $event->getRefusedCount());
	}//end testAnswerKeepsCleanRowsAndCountsRefusals()

	/**
	 * Two listeners can both answer; rows and refusals add up. An empty answer still marks the event answered.
	 *
	 * @return void
	 */
	public function testAnswersAccumulate(): void {
		$event = $this->event();
		$event->answer(rows: []);
		$this->assertTrue($event->isAnswered());

		$event->answer(rows: [['name' => 'A']]);
		$event->answer(rows: [['name' => 'B'], []]);

		$this->assertSame([['name' => 'A'], ['name' => 'B']], $event->getRows());
		$this->assertSame(1, $event->getRefusedCount());
	}//end testAnswersAccumulate()

	/**
	 * Text is capped at 255 characters (multibyte-safe).
	 *
	 * @return void
	 */
	public function testTextIsCappedAt255Characters(): void {
		$event = $this->event();

		$event->answer(rows: [['name' => str_repeat('é', 300)]]);

		$this->assertSame(str_repeat('é', 255), $event->getRows()[0]['name']);
	}//end testTextIsCappedAt255Characters()
}//end class
