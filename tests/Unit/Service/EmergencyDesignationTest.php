<?php

/**
 * Unit tests for EmergencyDesignation: validation order and the grant it makes.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Service\EmergencyDesignation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/changes/add-emergency-access/specs/emergency-access/spec.md#requirement-designate-emergency-contact
 */
class EmergencyDesignationTest extends TestCase {
	private function designation(
		string $grantee = 'bob',
		int $days = 7,
		string $level = 'view',
		string $envelope = 'sealed',
	): EmergencyDesignation {
		return new EmergencyDesignation('alice', $grantee, $days, $level, $envelope);
	}//end designation()

	/**
	 * @return array<string, array{int}>
	 */
	public static function allowedPeriods(): array {
		return ['1 day' => [1], '3 days' => [3], '7 days' => [7], '30 days' => [30]];
	}//end allowedPeriods()

	#[DataProvider('allowedPeriods')]
	public function testAcceptsEveryAllowedWaitPeriod(int $days): void {
		$this->designation(days: $days)->assertValid();
		$this->addToAssertionCount(1);
	}//end testAcceptsEveryAllowedWaitPeriod()

	public function testRefusesAnAccessLevelOtherThanView(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('"view" access level only');
		$this->designation(level: 'edit')->assertValid();
	}//end testRefusesAnAccessLevelOtherThanView()

	public function testRefusesAnUnsupportedWaitPeriod(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Unsupported wait period');
		$this->designation(days: 5)->assertValid();
	}//end testRefusesAnUnsupportedWaitPeriod()

	public function testRefusesSelfDesignation(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Cannot designate yourself');
		$this->designation(grantee: 'alice')->assertValid();
	}//end testRefusesSelfDesignation()

	public function testRefusesAnEmptyGrantee(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Cannot designate yourself');
		$this->designation(grantee: '')->assertValid();
	}//end testRefusesAnEmptyGrantee()

	public function testRefusesABlankEnvelope(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('recovery envelope is required');
		$this->designation(envelope: "  \n")->assertValid();
	}//end testRefusesABlankEnvelope()

	public function testChecksTheAccessLevelBeforeTheWaitPeriod(): void {
		$this->expectExceptionMessage('"view" access level only');
		$this->designation(days: 5, level: 'edit')->assertValid();
	}//end testChecksTheAccessLevelBeforeTheWaitPeriod()

	public function testChecksTheWaitPeriodBeforeSelfDesignation(): void {
		$this->expectExceptionMessage('Unsupported wait period');
		$this->designation(grantee: 'alice', days: 5)->assertValid();
	}//end testChecksTheWaitPeriodBeforeSelfDesignation()

	public function testGrantWithBindsTheSuitesAndTheDesignation(): void {
		$designation = $this->designation();
		$before = new \DateTime();
		$grant = $designation->grantWith('suite-grantee', 'suite-grantor');
		$after = new \DateTime();

		$this->assertSame($designation, $grant->designation);
		$this->assertSame('suite-grantee', $grant->granteeSuiteId);
		$this->assertSame('suite-grantor', $grant->grantorSuiteId);
		$this->assertGreaterThanOrEqual($before->getTimestamp(), $grant->now->getTimestamp());
		$this->assertLessThanOrEqual($after->getTimestamp(), $grant->now->getTimestamp());
	}//end testGrantWithBindsTheSuitesAndTheDesignation()
}//end class
