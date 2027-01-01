<?php

/**
 * Keepiq ClientDirectoryRequestedEvent
 *
 * @category Event
 * @package  OCA\Keepiq\Event\Handover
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

namespace OCA\Keepiq\Event\Handover;

use OCP\EventDispatcher\Event;

/**
 * A question keepiq asks the app that owns client data, answered in process
 * by a listener in that app. The answer is a list of rows; a row that does
 * not have the required shape is refused and counted, never stored. An event
 * nobody answered reads as an empty list (fail closed).
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-without-an-answer-there-is-no-client-scope-req-cos-005
 */
abstract class ClientDirectoryRequestedEvent extends Event {
	/**
	 * The accepted rows.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $rows = [];

	/**
	 * The number of refused rows.
	 *
	 * @var integer
	 */
	private int $refused = 0;

	/**
	 * Whether any listener answered.
	 *
	 * @var boolean
	 */
	private bool $answered = false;

	/**
	 * Answer the question with a list of rows. Rows that do not have the
	 * required shape are dropped and counted.
	 *
	 * @param array<int, mixed> $rows The rows
	 *
	 * @return void
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
	 */
	public function answer(array $rows): void {
		$this->answered = true;
		foreach ($rows as $row) {
			$clean = null;
			if (is_array($row) === true) {
				$clean = $this->acceptRow(row: $row);
			}

			if ($clean === null) {
				$this->refused++;
				continue;
			}

			$this->rows[] = $clean;
		}
	}//end answer()

	/**
	 * The accepted rows.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-without-an-answer-there-is-no-client-scope-req-cos-005
	 */
	public function getRows(): array {
		return $this->rows;
	}//end getRows()

	/**
	 * How many rows were refused for their shape.
	 *
	 * @return integer
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
	 */
	public function getRefusedCount(): int {
		return $this->refused;
	}//end getRefusedCount()

	/**
	 * Whether any listener answered.
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-without-an-answer-there-is-no-client-scope-req-cos-005
	 */
	public function isAnswered(): bool {
		return $this->answered;
	}//end isAnswered()

	/**
	 * Validate one row and return its clean shape, or null to refuse it.
	 *
	 * @param array<mixed> $row The row as answered
	 *
	 * @return array<string, mixed>|null
	 */
	abstract protected function acceptRow(array $row): ?array;

	/**
	 * A non-empty trimmed string from a row, or null.
	 *
	 * @param array<mixed> $row The row
	 * @param string       $key The key
	 *
	 * @return string|null
	 */
	protected function text(array $row, string $key): ?string {
		$value = ($row[$key] ?? null);
		if (is_string($value) === false || trim($value) === '') {
			return null;
		}

		return mb_substr(trim($value), 0, 255);
	}//end text()
}//end class
