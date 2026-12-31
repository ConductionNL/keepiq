<?php

/**
 * Unit tests for PlaceholderOwnerClaim.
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

use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Service\PlaceholderOwnerClaim;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Keepiq\Service\PlaceholderOwnerClaim
 */
class PlaceholderOwnerClaimTest extends TestCase {
	private function secretOwnedBy(string $type): Secret {
		$secret = new Secret();
		$secret->setOwnerType($type);
		return $secret;
	}

	public function testSystemClaimCoversAnyVault(): void {
		$claim = new PlaceholderOwnerClaim(null, null);
		$this->assertTrue($claim->covers($this->secretOwnedBy('user'), 'alice'));
		$this->assertTrue($claim->covers($this->secretOwnedBy('application'), 'app-1'));
	}

	public function testClaimCoversItsOwnVault(): void {
		$claim = new PlaceholderOwnerClaim('user', 'alice');
		$this->assertTrue($claim->covers($this->secretOwnedBy('user'), 'alice'));
	}

	public function testClaimDoesNotCoverAnotherOwnerOfTheSameType(): void {
		$claim = new PlaceholderOwnerClaim('user', 'alice');
		$this->assertFalse($claim->covers($this->secretOwnedBy('user'), 'bob'));
	}

	public function testClaimDoesNotCoverAnotherOwnerType(): void {
		$claim = new PlaceholderOwnerClaim('user', 'alice');
		$this->assertFalse($claim->covers($this->secretOwnedBy('application'), 'alice'));
	}
}
