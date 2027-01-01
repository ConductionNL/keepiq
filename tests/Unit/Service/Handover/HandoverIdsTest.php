<?php

/**
 * Unit tests for HandoverIds.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use OCA\Keepiq\Service\Handover\HandoverIds;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Handover ids are random version-4 UUIDs.
 */
#[CoversClass(HandoverIds::class)]
class HandoverIdsTest extends TestCase {
	/**
	 * Every id is a lowercase RFC 4122 version-4 UUID, and two calls never give the same id.
	 *
	 * @return void
	 */
	public function testIdsAreDistinctVersionFourUuids(): void {
		$ids = new HandoverIds();
		$seen = [];
		for ($i = 0; $i < 50; $i++) {
			$id = $ids->uuid();
			$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id);
			$seen[$id] = true;
		}

		$this->assertCount(50, $seen);
	}//end testIdsAreDistinctVersionFourUuids()
}//end class
