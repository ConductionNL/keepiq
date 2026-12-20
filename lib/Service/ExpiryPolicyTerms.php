<?php

/**
 * Keepiq Expiry Policy Terms
 *
 * What a type or folder expiry policy says: its scope, the scoped type or
 * folder, the maximum credential age and the reminder thresholds. Whose
 * policy it is travels beside it.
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
 * The input of RotationPolicyService::upsertPolicy().
 */
final class ExpiryPolicyTerms {

	/**
	 * Constructor.
	 *
	 * @param string       $scope        The scope (`type`|`folder`)
	 * @param string       $scopeId      The scoped type/folder id
	 * @param integer|null $maxAgeDays   Max credential age in days (null = reminder-only)
	 * @param array<mixed> $reminderDays Reminder thresholds in days
	 */
	public function __construct(
		public readonly string $scope,
		public readonly string $scopeId,
		public readonly int|null $maxAgeDays=null,
		public readonly array $reminderDays=[],
	) {
	}//end __construct()
}//end class
