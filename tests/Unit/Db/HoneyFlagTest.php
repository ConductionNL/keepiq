<?php

/**
 * Unit tests for the honey flag entity.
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

use DateTime;
use OCA\Keepiq\Db\HoneyFlag;
use PHPUnit\Framework\TestCase;

/**
 * Covers the JSON shape of a honey flag, including the optional note and timestamp.
 */
class HoneyFlagTest extends TestCase {

	/**
	 * A new flag has empty identifiers and no note or timestamp.
	 *
	 * @return void
	 */
	public function testNewFlagHasEmptyDefaults(): void {
		$flag = new HoneyFlag();

		$this->assertSame(
			[
				'id' => '',
				'secretId' => '',
				'ownerId' => '',
				'note' => null,
				'createdBy' => '',
				'createdAt' => null,
			],
			$flag->jsonSerialize()
		);
	}//end testNewFlagHasEmptyDefaults()

	/**
	 * Stored values come back in the JSON shape, the timestamp in ISO 8601.
	 *
	 * @return void
	 */
	public function testJsonSerializeReturnsTheStoredFlag(): void {
		$flag = new HoneyFlag();
		$flag->setId('flag-1');
		$flag->setSecretId('secret-1');
		$flag->setOwnerId('owner-1');
		$flag->setNote('decoy for the finance vault');
		$flag->setCreatedBy('admin');
		$flag->setCreatedAt(new DateTime('2026-12-29T10:30:00+00:00'));

		$this->assertSame(
			[
				'id' => 'flag-1',
				'secretId' => 'secret-1',
				'ownerId' => 'owner-1',
				'note' => 'decoy for the finance vault',
				'createdBy' => 'admin',
				'createdAt' => '2026-12-29T10:30:00+00:00',
			],
			$flag->jsonSerialize()
		);
	}//end testJsonSerializeReturnsTheStoredFlag()

	/**
	 * The identifier stays a string, so a numeric-looking id is not cast to an integer.
	 *
	 * @return void
	 */
	public function testIdentifierStaysAString(): void {
		$flag = new HoneyFlag();
		$flag->setId('123');

		$this->assertSame('123', $flag->getId());
	}//end testIdentifierStaysAString()
}//end class
