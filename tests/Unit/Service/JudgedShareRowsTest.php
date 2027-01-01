<?php

/**
 * Unit tests for JudgedShareRows.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Service\JudgedShareRows;
use PHPUnit\Framework\TestCase;

/**
 * Share rows judged once each: a verdict is a reason to hold a row back, or
 * null to let it through, and a reread keeps the verdicts of rows it already
 * judged.
 *
 * @covers \OCA\Keepiq\Service\JudgedShareRows
 */
class JudgedShareRowsTest extends TestCase {

	/** @var array<string, int> */
	private array $judged = [];

	private static function row(int $id, string $secretId): ShareTarget {
		$row = new ShareTarget();
		$row->setId($id);
		$row->setSecretId($secretId);

		return $row;
	}

	/**
	 * @param list<ShareTarget>    $rows
	 * @param array<string,string> $holdBack Reason per secret id.
	 */
	private function judged(array $rows, array $holdBack = []): JudgedShareRows {
		return new JudgedShareRows(
			rows: $rows,
			judge: function (ShareTarget $row) use ($holdBack): ?string {
				$id = (string)$row->getId();
				$this->judged[$id] = ($this->judged[$id] ?? 0) + 1;

				return $holdBack[$row->getSecretId()] ?? null;
			}
		);
	}

	public function testEachRowIsJudgedOnceAndSplitByItsVerdict(): void {
		$a = self::row(1, 's-a');
		$b = self::row(2, 's-b');
		$c = self::row(3, 's-c');
		$rows = $this->judged([$a, $b, $c], ['s-b' => 'recipient is blocked']);

		$this->assertSame([$a, $c], $rows->notHeldBack());
		$this->assertSame([$b], $rows->heldBack());
		$this->assertSame('recipient is blocked', $rows->verdict($b));
		$this->assertNull($rows->verdict($a));
		$this->assertSame(['1' => 1, '2' => 1, '3' => 1], $this->judged);
		$this->assertSame([$a, $b, $c], $rows->all());
	}

	public function testJudgeAllJudgesEveryRowAndReturnsItself(): void {
		$rows = $this->judged([self::row(1, 's-a'), self::row(2, 's-b')]);

		$this->assertSame($rows, $rows->judgeAll());
		$this->assertSame(['1' => 1, '2' => 1], $this->judged);
		$this->assertFalse($rows->appearedSince());
	}

	public function testARereadKeepsKnownVerdictsAndSeesNewRows(): void {
		$a = self::row(1, 's-a');
		$rows = $this->judged([$a], ['s-a' => 'held'])->judgeAll();

		$again = $rows->reread(['x' => self::row(1, 's-a'), 'y' => self::row(9, 's-new')]);

		$this->assertNotSame($rows, $again);
		$this->assertTrue($again->appearedSince());
		$this->assertCount(2, $again->all());
		$this->assertSame([0, 1], array_keys($again->all()));
		$this->assertSame('held', $again->verdict(self::row(1, 's-a')));
		$this->assertSame(1, $this->judged['1']);
		$this->assertNull($again->verdict(self::row(9, 's-new')));
		$this->assertSame(1, $this->judged['9']);
	}

	public function testANewRowCountsAsAppearedUntilJudged(): void {
		$rows = $this->judged([self::row(1, 's-a')]);

		$this->assertTrue($rows->appearedSince());
		$rows->judgeAll();
		$this->assertFalse($rows->appearedSince());
	}

	public function testTheLastRowNamingASecretIsReturned(): void {
		$first = self::row(1, 's-a');
		$last = self::row(2, 's-a');
		$rows = $this->judged([$first, self::row(3, 's-b'), $last]);

		$this->assertSame($last, $rows->rowNaming('s-a'));
		$this->assertNull($rows->rowNaming('s-none'));
	}
}
