<?php

/**
 * Unit tests for ExpiryPolicyInput.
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

use InvalidArgumentException;
use OCA\Keepiq\Service\ExpiryPolicyInput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Expiry policy input: scope, scope id and maximum age are checked, reminder days are cleaned and encoded.
 */
#[CoversClass(ExpiryPolicyInput::class)]
class ExpiryPolicyInputTest extends TestCase {
	/**
	 * Valid type and folder policies pass, with or without a maximum age.
	 *
	 * @return void
	 */
	public function testValidPoliciesPass(): void {
		$input = new ExpiryPolicyInput();

		$input->assertValid('type', 'login', 1);
		$input->assertValid('folder', 'f-1', null);

		$this->addToAssertionCount(2);
	}//end testValidPoliciesPass()

	/**
	 * Each invalid input is refused with its own message.
	 *
	 * @return array<string, array{string, string, ?int, string}>
	 */
	public static function invalidInputs(): array {
		return [
			'unknown scope' => ['user', 'u', 5, 'scope must be type or folder'],
			'empty scope id' => ['type', '', 5, 'scopeId is required'],
			'zero days' => ['folder', 'f-1', 0, 'maxAgeDays must be positive or null'],
			'negative days' => ['folder', 'f-1', -3, 'maxAgeDays must be positive or null'],
		];
	}//end invalidInputs()

	/**
	 * An invalid policy is refused.
	 *
	 * @param string $scope The scope.
	 * @param string $scopeId The scope id.
	 * @param int|null $maxAge The maximum age in days.
	 * @param string $message The expected message.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('invalidInputs')]
	public function testInvalidPoliciesAreRefused(string $scope, string $scopeId, ?int $maxAge, string $message): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);

		(new ExpiryPolicyInput())->assertValid($scope, $scopeId, $maxAge);
	}//end testInvalidPoliciesAreRefused()

	/**
	 * Reminder days are cast to integers, non-positive ones dropped, and the rest kept in order as JSON.
	 *
	 * @return void
	 */
	public function testReminderDaysAreCleanedAndEncoded(): void {
		$input = new ExpiryPolicyInput();

		$this->assertSame('[30,7,1]', $input->encodeReminderDays([30, '7', 0, -2, '1']));
		$this->assertNull($input->encodeReminderDays([0, -1, 'x']));
		$this->assertNull($input->encodeReminderDays([]));
	}//end testReminderDaysAreCleanedAndEncoded()
}//end class
