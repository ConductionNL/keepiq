<?php

/**
 * SuiteRevocation: the terms of revoking an encryption suite.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\SuiteRevocation;
use PHPUnit\Framework\TestCase;

/**
 * The reason, the revoking user, the cleared contacts and the compromise flag.
 *
 * @spec openspec/specs/encryption-suites/spec.md
 */
class SuiteRevocationTest extends TestCase {
	/**
	 * A plain revocation carries its terms and is not a compromise.
	 *
	 * @return void
	 */
	public function testAPlainRevocationKeepsItsTermsAndIsNotACompromise(): void {
		$revocation = new SuiteRevocation(reason: 'rotated', revokedBy: 'alice');

		$this->assertSame(expected: 'rotated', actual: $revocation->reason);
		$this->assertSame(expected: 'alice', actual: $revocation->revokedBy);
		$this->assertSame(expected: 0, actual: $revocation->contactsDestroyed);
		$this->assertFalse(condition: $revocation->isCompromise());
	}//end testAPlainRevocationKeepsItsTermsAndIsNotACompromise()

	/**
	 * The audit count of cleared emergency contacts is kept.
	 *
	 * @return void
	 */
	public function testTheClearedContactCountIsKept(): void {
		$revocation = new SuiteRevocation(reason: 'lost', revokedBy: 'bob', contactsDestroyed: 3);

		$this->assertSame(expected: 3, actual: $revocation->contactsDestroyed);
	}//end testTheClearedContactCountIsKept()

	/**
	 * Marking a revocation as a compromise returns a copy and leaves the original alone.
	 *
	 * @return void
	 */
	public function testAsCompromiseReturnsAMarkedCopyAndLeavesTheOriginalUnmarked(): void {
		$original = new SuiteRevocation(reason: 'breach', revokedBy: 'admin', contactsDestroyed: 2);

		$marked = $original->asCompromise();

		$this->assertNotSame(expected: $original, actual: $marked);
		$this->assertTrue(condition: $marked->isCompromise());
		$this->assertFalse(condition: $original->isCompromise());
		$this->assertSame(expected: 'breach', actual: $marked->reason);
		$this->assertSame(expected: 'admin', actual: $marked->revokedBy);
		$this->assertSame(expected: 2, actual: $marked->contactsDestroyed);
	}//end testAsCompromiseReturnsAMarkedCopyAndLeavesTheOriginalUnmarked()
}//end class
