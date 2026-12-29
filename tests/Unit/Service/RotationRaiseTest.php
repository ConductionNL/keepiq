<?php

/**
 * Unit tests for RotationRaise: the actor a rotation flag is audited under.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/rotation-expiry-policies/specs/rotation-expiry-policies/spec.md
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\RotationRaise;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Keepiq\Service\RotationRaise
 */
class RotationRaiseTest extends TestCase {

	/**
	 * A flag raised by a user is audited under that user.
	 *
	 * @return void
	 */
	public function testAFlagRaisedByAUserIsAuditedUnderThatUser(): void {
		$raise = new RotationRaise(reason: 'user_flagged', flaggedBy: 'alice');

		$this->assertSame('alice', $raise->actorId());
		$this->assertSame('user_flagged', $raise->reason);
	}//end testAFlagRaisedByAUserIsAuditedUnderThatUser()

	/**
	 * A flag raised by a policy or a compromise has no user, so the audit names the system.
	 *
	 * @return void
	 */
	public function testAFlagWithoutAUserIsAuditedUnderTheSystem(): void {
		$expiry     = new RotationRaise(reason: 'policy_expiry', flaggedBy: null);
		$compromise = new RotationRaise(reason: 'suite_compromise', flaggedBy: null);

		$this->assertSame('system', $expiry->actorId());
		$this->assertSame('system', $compromise->actorId());
		$this->assertNull($expiry->flaggedBy);
	}//end testAFlagWithoutAUserIsAuditedUnderTheSystem()

	/**
	 * An empty user id is still a user: only null means the system.
	 *
	 * @return void
	 */
	public function testAnEmptyUserIdIsNotTheSystem(): void {
		$raise = new RotationRaise(reason: 'user_flagged', flaggedBy: '');

		$this->assertSame('', $raise->actorId());
	}//end testAnEmptyUserIdIsNotTheSystem()
}//end class
