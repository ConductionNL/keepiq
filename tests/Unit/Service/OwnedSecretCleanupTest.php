<?php

/**
 * Unit tests for OwnedSecretCleanup.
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

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit mock and assertion helpers use positional args.

use OCA\Keepiq\Service\OwnedSecretCleanup;
use OCA\Keepiq\Service\PartnerShareRevoker;
use OCA\Keepiq\Service\SecretChildDataCleaner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Deleting an owner queues their partner shares first, then purges their secrets' child data.
 */
#[CoversClass(OwnedSecretCleanup::class)]
final class OwnedSecretCleanupTest extends TestCase {

	/**
	 * Both collaborators are called for the same user, shares first.
	 *
	 * @return void
	 */
	public function testPurgeQueuesSharesThenPurgesChildData(): void {
		$calls = [];

		$revoker = $this->createMock(PartnerShareRevoker::class);
		$revoker->expects($this->once())->method('queueForDeletedAccount')
			->willReturnCallback(static function (string $userId) use (&$calls): void {
				$calls[] = 'shares:'.$userId;
			});

		$cleaner = $this->createMock(SecretChildDataCleaner::class);
		$cleaner->expects($this->once())->method('purgeForOwnerUser')
			->willReturnCallback(static function (string $userId) use (&$calls): void {
				$calls[] = 'child:'.$userId;
			});

		(new OwnedSecretCleanup(childData: $cleaner, partnerShares: $revoker))->purgeForOwnerUser(userId: 'alice');

		$this->assertSame(['shares:alice', 'child:alice'], $calls);
	}//end testPurgeQueuesSharesThenPurgesChildData()
}//end class
