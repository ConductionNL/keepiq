<?php

/**
 * ChildRowWrites against a recording connection.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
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

namespace OCA\Keepiq\Tests\Unit\Db;

use OCA\Keepiq\Db\ChildRowWrites;
use OCA\Keepiq\Tests\Support\RecordingDatabase;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The delete by column, and the replace of one secret's rows: delete, insert
 * and commit in one transaction, rolled back when the insert fails.
 */
#[CoversTrait(ChildRowWrites::class)]
#[AllowMockObjectsWithoutExpectations]
class ChildRowWritesTest extends TestCase {
	use RecordingDatabase;

	/**
	 * A mapper-shaped object that uses the trait over the recording connection.
	 *
	 * @return object
	 */
	private function writer(): object {
		return new class($this->recordingConnection()) {
			use ChildRowWrites;

			/**
			 * Constructor.
			 *
			 * @param IDBConnection $db The connection
			 */
			public function __construct(
				protected IDBConnection $db,
			) {
			}//end __construct()

			/**
			 * The table the trait writes to.
			 *
			 * @return string
			 */
			public function getTableName(): string {
				return 'keepiq_secret_tags';
			}//end getTableName()

			/**
			 * The trait's delete, made callable.
			 *
			 * @param string $column The column
			 * @param string $value The value
			 *
			 * @return int
			 */
			public function delete(string $column, string $value): int {
				return $this->deleteWhere(column: $column, value: $value);
			}//end delete()

			/**
			 * The trait's replace, made callable.
			 *
			 * @param string $secretId The secret
			 * @param callable $insertNew The insert
			 *
			 * @return void
			 */
			public function replace(string $secretId, callable $insertNew): void {
				$this->replaceSecretRows(secretId: $secretId, insertNew: $insertNew);
			}//end replace()
		};
	}//end writer()

	/**
	 * The delete targets the mapper's table and column, binds the value and returns the rows removed.
	 *
	 * @return void
	 */
	public function testDeleteWhereRemovesTheMatchingRows(): void {
		$this->affected = [3];

		$this->assertSame(expected: 3, actual: $this->writer()->delete(column: 'tag', value: 'prod'));

		$this->assertSame(expected: ['delete(keepiq_secret_tags)', 'where(eq(tag, :p0))'], actual: $this->opsOf(index: 0));
		$this->assertSame(expected: [':p0' => 'prod'], actual: $this->paramsOf(index: 0));
		$this->assertSame(expected: 'statement', actual: $this->ranOf(index: 0));
	}//end testDeleteWhereRemovesTheMatchingRows()

	/**
	 * The replace deletes the secret's rows, then inserts the new ones, then commits.
	 *
	 * @return void
	 */
	public function testReplaceDeletesThenInsertsInOneTransaction(): void {
		$this->writer()->replace(secretId: 's1', insertNew: function (): void {
			$this->connectionCalls[] = 'insert';
		});

		$this->assertSame(expected: ['delete(keepiq_secret_tags)', 'where(eq(secret_id, :p0))'], actual: $this->opsOf(index: 0));
		$this->assertSame(expected: [':p0' => 's1'], actual: $this->paramsOf(index: 0));
		$this->assertSame(expected: 'statement', actual: $this->ranOf(index: 0));
		$this->assertSame(expected: ['beginTransaction', 'insert', 'commit'], actual: $this->connectionCalls);
	}//end testReplaceDeletesThenInsertsInOneTransaction()

	/**
	 * A failing insert rolls the delete back and the failure reaches the caller; nothing is committed.
	 *
	 * @return void
	 */
	public function testAFailingInsertRollsBackAndRethrows(): void {
		$failure = new RuntimeException('insert failed');
		try {
			$this->writer()->replace(secretId: 's1', insertNew: static function () use ($failure): void {
				throw $failure;
			});
			$this->fail(message: 'the insert failure must reach the caller');
		} catch (RuntimeException $caught) {
			$this->assertSame(expected: $failure, actual: $caught);
		}

		$this->assertSame(expected: ['beginTransaction', 'rollBack'], actual: $this->connectionCalls);
	}//end testAFailingInsertRollsBackAndRethrows()
}//end class
