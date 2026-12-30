<?php

/**
 * Unit tests for RotationRaise: who a rotation flag is audited against.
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

use OCA\Keepiq\Service\RotationRaise;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The audit actor is the raising user, or the system when nobody raised it.
 *
 * @spec openspec/changes/rotation-expiry-policies/specs/rotation-expiry-policies/spec.md
 */
class RotationRaiseTest extends TestCase {
	/**
	 * A flag raised by a user is audited against that user.
	 *
	 * @return void
	 */
	public function testActorIdIsTheRaisingUser(): void {
		$raise = new RotationRaise(reason: 'user_flagged', flaggedBy: 'alice');

		$this->assertSame(expected: 'alice', actual: $raise->actorId());
		$this->assertSame(expected: 'user_flagged', actual: $raise->reason);
		$this->assertSame(expected: 'alice', actual: $raise->flaggedBy);
	}//end testActorIdIsTheRaisingUser()

	/**
	 * A flag nobody raised, such as a policy expiry, is audited against the system.
	 *
	 * @param string $reason The reason a system-raised flag carries
	 *
	 * @return void
	 */
	#[DataProvider('systemReasons')]
	public function testActorIdIsTheSystemWithoutARaisingUser(string $reason): void {
		$raise = new RotationRaise(reason: $reason, flaggedBy: null);

		$this->assertSame(expected: 'system', actual: $raise->actorId());
		$this->assertNull(actual: $raise->flaggedBy);
		$this->assertSame(expected: $reason, actual: $raise->reason);
	}//end testActorIdIsTheSystemWithoutARaisingUser()

	/**
	 * An empty user id is still a user: only null means the system.
	 *
	 * @return void
	 */
	public function testAnEmptyUserIdIsNotTheSystem(): void {
		$raise = new RotationRaise(reason: 'user_flagged', flaggedBy: '');

		$this->assertSame(expected: '', actual: $raise->actorId());
	}//end testAnEmptyUserIdIsNotTheSystem()

	/**
	 * The reasons the system raises a flag for.
	 *
	 * @return array<string, array{string}>
	 */
	public static function systemReasons(): array {
		return [
			'policy expiry'    => ['policy_expiry'],
			'suite compromise' => ['suite_compromise'],
		];
	}//end systemReasons()
}//end class
