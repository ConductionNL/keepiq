<?php

/**
 * FederatedNotificationAttempt holds one delivery attempt as it was given.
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
use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Service\FederatedNotificationAttempt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Keepiq\Service\FederatedNotificationAttempt::class)]
#[UsesClass(\OCA\Keepiq\Db\FederatedShare::class)]
#[UsesTrait(\OCA\Keepiq\Db\StringPrimaryKey::class)]
class FederatedNotificationAttemptTest extends TestCase {
	/**
	 * The share, notification, starting row and moment come back unchanged.
	 *
	 * @return void
	 */
	public function testItHoldsTheAttemptAsGiven(): void {
		$row     = new FederatedShare();
		$now     = new DateTime('2026-12-29T10:00:00Z');
		$from    = ['status' => 'active', 'updatedAt' => null];
		$attempt = new FederatedNotificationAttempt(row: $row, type: 'SHARE_UNSHARED', from: $from, now: $now);

		$this->assertSame(expected: $row, actual: $attempt->row);
		$this->assertSame(expected: 'SHARE_UNSHARED', actual: $attempt->type);
		$this->assertSame(expected: $from, actual: $attempt->from);
		$this->assertSame(expected: $now, actual: $attempt->now);
	}//end testItHoldsTheAttemptAsGiven()
}//end class
