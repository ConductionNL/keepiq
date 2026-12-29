<?php

/**
 * Unit tests for RotationRaise.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\RotationRaise;
use PHPUnit\Framework\TestCase;

/**
 * A rotation raised by a person is attributed to them, one raised by the system to "system".
 *
 * @covers \OCA\Keepiq\Service\RotationRaise
 */
final class RotationRaiseTest extends TestCase {

	/**
	 * The person who flagged the secret is the actor.
	 *
	 * @return void
	 */
	public function testActorIsTheFlaggingUser(): void {
		$raise = new RotationRaise(reason: 'leaked', flaggedBy: 'alice');

		$this->assertSame('alice', $raise->actorId());
		$this->assertSame('leaked', $raise->reason);
	}//end testActorIsTheFlaggingUser()

	/**
	 * Without a flagging user the actor is "system".
	 *
	 * @return void
	 */
	public function testActorFallsBackToSystem(): void {
		$raise = new RotationRaise(reason: 'expired', flaggedBy: null);

		$this->assertSame('system', $raise->actorId());
	}//end testActorFallsBackToSystem()
}//end class
