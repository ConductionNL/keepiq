<?php

/**
 * Keepiq Stored Date Time
 *
 * Reads a datetime as the database stored it, so an unreadable value is told apart from a real moment.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-planted-share-rows-are-quarantined
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use DateTime;

/**
 * Parses a stored datetime.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-planted-share-rows-are-quarantined
 */
final class StoredDateTime {
	/**
	 * Parse a stored datetime, or null when it cannot be read (so an unreadable
	 * value never triggers a quarantine).
	 *
	 * @param string $value The stored datetime
	 *
	 * @return DateTime|null
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-planted-share-rows-are-quarantined
	 */
	public function parse(string $value): ?DateTime {
		if ($value === '' || strtotime($value) === false) {
			return null;
		}

		return new DateTime($value);
	}//end parse()
}//end class
