<?php

/**
 * Keepiq Expiry Policy Input
 *
 * Validation and normalisation of the user-supplied parts of an expiry
 * policy, split out of RotationPolicyService.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use InvalidArgumentException;

/**
 * Stateless checks on the input of an expiry policy.
 */
final class ExpiryPolicyInput {
	/**
	 * Reject a policy the service cannot store.
	 *
	 * @param string $scope The policy scope (`type`|`folder`)
	 * @param string $scopeId The scoped type or folder UUID
	 * @param int|null $maxAgeDays The maximum key age in days, or null for none
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException On an invalid scope, scopeId or age.
	 *
	 * @spec openspec/specs/rotation-expiry-policies/spec.md#requirement-expiry-policies-with-admin-default-and-user-override
	 */
	public function assertValid(string $scope, string $scopeId, ?int $maxAgeDays): void {
		if (in_array($scope, ['type', 'folder'], true) === false) {
			throw new InvalidArgumentException('scope must be type or folder');
		}

		if ($scopeId === '') {
			throw new InvalidArgumentException('scopeId is required');
		}

		$this->assertMaxAge(maxAgeDays: $maxAgeDays);
	}//end assertValid()

	/**
	 * Reject a maximum key age that is below one day.
	 *
	 * @param int|null $maxAgeDays The maximum key age in days, or null for none
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the age is not positive.
	 */
	private function assertMaxAge(?int $maxAgeDays): void {
		if ($maxAgeDays !== null && $maxAgeDays < 1) {
			throw new InvalidArgumentException('maxAgeDays must be positive or null');
		}
	}//end assertMaxAge()

	/**
	 * Normalise the reminder thresholds to a stored JSON list of positive
	 * ints, or null when none survive.
	 *
	 * @param array<int,mixed> $reminderDays The requested thresholds
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/rotation-expiry-policies/spec.md#requirement-expiry-policies-with-admin-default-and-user-override
	 */
	public function encodeReminderDays(array $reminderDays): ?string {
		$thresholds = array_values(
			array_filter(array_map('intval', $reminderDays), static fn ($days) => $days > 0)
		);
		if ($thresholds === []) {
			return null;
		}

		return (string)json_encode($thresholds);
	}//end encodeReminderDays()
}//end class
