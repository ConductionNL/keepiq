<?php

/**
 * Keepiq ClientDirectoryRequestedEvent
 *
 * @category Event
 * @package  OCA\Keepiq\Event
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

namespace OCA\Keepiq\Event;

use InvalidArgumentException;
use OCP\EventDispatcher\Event;

/**
 * The shared shape of keepiq's three client-directory questions (design D1, D3):
 * keepiq asks the app that owns the answer and keeps no copy. A listener answers
 * row by row; a malformed row is refused and counted, never kept, so keepiq can
 * log it and offer only well-formed rows (design D5).
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
 */
abstract class ClientDirectoryRequestedEvent extends Event {
	/**
	 * The accepted rows.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $rows = [];

	/**
	 * How many rows a listener offered that were refused.
	 *
	 * @var int
	 */
	private int $refused = 0;

	/**
	 * Check one offered row and return it in its stored shape.
	 *
	 * @param array<array-key, mixed> $row The row as a listener offers it
	 *
	 * @return array<string, mixed> The accepted row
	 *
	 * @throws InvalidArgumentException When the row is malformed
	 */
	abstract protected function normalise(array $row): array;

	/**
	 * Answer with a list of rows. Malformed rows are left out and counted.
	 *
	 * @param array<array-key, mixed> $rows The rows
	 *
	 * @return void
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
	 */
	public function answer(array $rows): void {
		foreach ($rows as $row) {
			try {
				$offered = [];
				if (is_array($row) === true) {
					$offered = $row;
				}

				$this->accept(row: $offered);
			} catch (InvalidArgumentException) {
				// Counted by accept(); the row is left out.
				continue;
			}
		}
	}//end answer()

	/**
	 * Add one row; throws on a malformed row, which is then counted as refused.
	 *
	 * @param array<array-key, mixed> $row The row
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the row is malformed
	 */
	protected function accept(array $row): void {
		try {
			$this->rows[] = $this->normalise(row: $row);
		} catch (InvalidArgumentException $e) {
			$this->refused++;
			throw $e;
		}
	}//end accept()

	/**
	 * The accepted rows, in the order they were given.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
	 */
	public function getRows(): array {
		return $this->rows;
	}//end getRows()

	/**
	 * How many offered rows were refused as malformed.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
	 */
	public function getRefusedCount(): int {
		return $this->refused;
	}//end getRefusedCount()

	/**
	 * A required non-empty string field of a row.
	 *
	 * @param array<array-key, mixed> $row   The row
	 * @param string                  $field The field name
	 *
	 * @return string
	 *
	 * @throws InvalidArgumentException When it is missing, not a string or blank
	 */
	protected static function requiredString(array $row, string $field): string {
		$value = $row[$field] ?? null;
		if (is_string($value) === false || trim($value) === '') {
			throw new InvalidArgumentException('Row without a '.$field);
		}

		return $value;
	}//end requiredString()
}//end class
