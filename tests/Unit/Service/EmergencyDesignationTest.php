<?php

/**
 * Unit tests for the emergency-access designation value object.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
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
use OCA\Keepiq\Db\EmergencyContact;
use OCA\Keepiq\Service\EmergencyDesignation;
use OCA\Keepiq\Service\EmergencyGrant;
use PHPUnit\Framework\TestCase;

/**
 * Covers the validation of a designation and the hand-over to a grant.
 */
class EmergencyDesignationTest extends TestCase {

	/**
	 * Build a designation, overriding only the fields a case cares about.
	 *
	 * @param array<string,mixed> $override Fields to replace.
	 *
	 * @return EmergencyDesignation
	 */
	private function designation(array $override = []): EmergencyDesignation {
		$fields = array_merge(
			[
				'grantorUserId' => 'alice',
				'granteeUserId' => 'bob',
				'waitPeriodDays' => 7,
				'accessLevel' => EmergencyContact::ACCESS_VIEW,
				'recoveryEnvelope' => 'envelope-bytes',
			],
			$override
		);

		return new EmergencyDesignation(...$fields);
	}//end designation()

	/**
	 * A complete designation passes validation, for every allowed wait period.
	 *
	 * @return void
	 */
	public function testValidDesignationPasses(): void {
		foreach ([1, 3, 7, 30] as $days) {
			$this->designation(['waitPeriodDays' => $days])->assertValid();
		}

		$this->addToAssertionCount(1);
	}//end testValidDesignationPasses()

	/**
	 * Only the view access level is supported.
	 *
	 * @return void
	 */
	public function testAccessLevelOtherThanViewIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('v1 emergency access supports the "view" access level only');

		$this->designation(['accessLevel' => 'takeover'])->assertValid();
	}//end testAccessLevelOtherThanViewIsRefused()

	/**
	 * A wait period outside the allowed set is refused.
	 *
	 * @return void
	 */
	public function testUnsupportedWaitPeriodIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Unsupported wait period');

		$this->designation(['waitPeriodDays' => 5])->assertValid();
	}//end testUnsupportedWaitPeriodIsRefused()

	/**
	 * A user cannot designate themselves.
	 *
	 * @return void
	 */
	public function testSelfDesignationIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Cannot designate yourself as an emergency contact');

		$this->designation(['granteeUserId' => 'alice'])->assertValid();
	}//end testSelfDesignationIsRefused()

	/**
	 * An empty grantee is refused with the same message.
	 *
	 * @return void
	 */
	public function testEmptyGranteeIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Cannot designate yourself as an emergency contact');

		$this->designation(['granteeUserId' => ''])->assertValid();
	}//end testEmptyGranteeIsRefused()

	/**
	 * A blank recovery envelope is refused.
	 *
	 * @return void
	 */
	public function testBlankRecoveryEnvelopeIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('A recovery envelope is required');

		$this->designation(['recoveryEnvelope' => "  \n"])->assertValid();
	}//end testBlankRecoveryEnvelopeIsRefused()

	/**
	 * Granting carries the designation and both suite ids into the grant.
	 *
	 * @return void
	 */
	public function testGrantWithCarriesTheDesignationAndSuites(): void {
		$designation = $this->designation();

		$grant = $designation->grantWith(granteeSuiteId: 'suite-b', grantorSuiteId: 'suite-a');

		$this->assertInstanceOf(EmergencyGrant::class, $grant);
		$this->assertSame($designation, $grant->designation);
		$this->assertSame('suite-b', $grant->granteeSuiteId);
		$this->assertSame('suite-a', $grant->grantorSuiteId);
	}//end testGrantWithCarriesTheDesignationAndSuites()
}//end class
