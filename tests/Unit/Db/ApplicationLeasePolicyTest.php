<?php

/**
 * Unit tests for the application lease-policy entity.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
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

namespace OCA\Keepiq\Tests\Unit\Db;

use OCA\Keepiq\Db\ApplicationLeasePolicy;
use PHPUnit\Framework\TestCase;

/**
 * Covers the column typing and the JSON shape of one application's override.
 */
class ApplicationLeasePolicyTest extends TestCase {

	/**
	 * A new override leaves every field null, so the instance defaults apply.
	 *
	 * @return void
	 */
	public function testNewOverrideFallsThroughToInstanceDefaults(): void {
		$policy = new ApplicationLeasePolicy();

		$this->assertSame(
			[
				'applicationId'     => '',
				'defaultTtlSeconds' => null,
				'maxTtlSeconds'     => null,
				'renewable'         => null,
			],
			$policy->jsonSerialize()
		);
	}//end testNewOverrideFallsThroughToInstanceDefaults()

	/**
	 * Stored values come back in the JSON shape under their own keys.
	 *
	 * @return void
	 */
	public function testJsonSerializeReturnsTheStoredOverride(): void {
		$policy = new ApplicationLeasePolicy();
		$policy->setApplicationId('app-1');
		$policy->setDefaultTtlSeconds(300);
		$policy->setMaxTtlSeconds(3600);
		$policy->setRenewable(false);

		$this->assertSame(
			[
				'applicationId'     => 'app-1',
				'defaultTtlSeconds' => 300,
				'maxTtlSeconds'     => 3600,
				'renewable'         => false,
			],
			$policy->jsonSerialize()
		);
	}//end testJsonSerializeReturnsTheStoredOverride()

	/**
	 * Values read from the database as strings are cast to the declared types.
	 *
	 * @return void
	 */
	public function testColumnTypesCastDatabaseStrings(): void {
		$policy = new ApplicationLeasePolicy();
		$policy->setDefaultTtlSeconds('120');
		$policy->setMaxTtlSeconds('900');
		$policy->setRenewable('1');

		$this->assertSame(120, $policy->getDefaultTtlSeconds());
		$this->assertSame(900, $policy->getMaxTtlSeconds());
		$this->assertTrue($policy->getRenewable());
	}//end testColumnTypesCastDatabaseStrings()

	/**
	 * A field set back to null falls through to the instance default again.
	 *
	 * @return void
	 */
	public function testClearingAFieldRestoresTheFallThrough(): void {
		$policy = new ApplicationLeasePolicy();
		$policy->setMaxTtlSeconds(600);
		$policy->setMaxTtlSeconds(null);

		$this->assertNull($policy->jsonSerialize()['maxTtlSeconds']);
	}//end testClearingAFieldRestoresTheFallThrough()
}//end class
