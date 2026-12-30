<?php

/**
 * Keepiq Describes Copy Restrictions
 *
 * The report wording for the restrictions a share copy carries, kept apart
 * from ShareQuarantineScanner so that class stays under the method limit.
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
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

/**
 * Words the restrictions of a share copy for the quarantine report.
 */
trait DescribesCopyRestrictions {

	/**
	 * The restrictions the copy carries, for a report: a planted row's
	 * restriction may have been written onto the target's own secret.
	 *
	 * @param array<string,string> $row The row, as ShareQuarantineScanner::candidates() reads it
	 *
	 * @return string '' when the copy carries none
	 */
	private function restrictionNote(array $row): string {
		$notes = [];
		if ($row['copyUseOnly'] === '1') {
			$notes[] = 'is use-only';
		}

		if ($row['copyAccessEndsAt'] !== '') {
			$notes[] = 'has its access end at '.$row['copyAccessEndsAt'];
		}

		if ($notes === []) {
			return '';
		}

		return '; the copy '.implode(' and ', $notes);
	}//end restrictionNote()
}//end trait
