<?php

/**
 * Unit tests for GroupShareRequest.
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

use DateTime;
use OCA\Keepiq\Service\GroupShareRequest;
use OCA\Keepiq\Service\ShareRestriction;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Keepiq\Service\GroupShareRequest
 */
class GroupShareRequestTest extends TestCase {

	/**
	 * A request keeps the secret, group and initiator it was built with and has no restriction by default.
	 *
	 * @return void
	 */
	public function testKeepsIdentifiersAndDefaultsToNoRestriction(): void {
		$request = new GroupShareRequest('secret-1', 'finance', 'alice');

		$this->assertSame('secret-1', $request->secretId);
		$this->assertSame('finance', $request->groupId);
		$this->assertSame('alice', $request->userId);
		$this->assertNull($request->restriction);
	}//end testKeepsIdentifiersAndDefaultsToNoRestriction()

	/**
	 * A restriction passed in is exposed unchanged, so every member's copy gets it.
	 *
	 * @return void
	 */
	public function testExposesTheGivenRestriction(): void {
		$restriction = new ShareRestriction(true, new DateTime('2027-01-31'));
		$request     = new GroupShareRequest('secret-2', 'ops', 'bob', $restriction);

		$this->assertSame($restriction, $request->restriction);
		$this->assertTrue($request->restriction->isRestricted());
	}//end testExposesTheGivenRestriction()

	/**
	 * The request is read-only: its properties cannot be reassigned.
	 *
	 * @return void
	 */
	public function testPropertiesAreReadonly(): void {
		$request = new GroupShareRequest('secret-3', 'ops', 'bob');

		$this->expectException(\Error::class);
		$request->groupId = 'other';
	}//end testPropertiesAreReadonly()
}//end class
