<?php

/**
 * Unit tests for ExtensionChallengeStore::take on a corrupt stored challenge.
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

use OCA\Keepiq\Db\WebAuthnChallengeMapper;
use OCA\Keepiq\Service\ExtensionChallengeStore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A pending row whose challenge does not decode is spent and yields nothing.
 */
#[CoversClass(ExtensionChallengeStore::class)]
final class ExtensionChallengeStoreCorruptRowTest extends TestCase {
	/**
	 * Stored challenges that are not usable bytes.
	 *
	 * @return array<string,array{string}>
	 */
	public static function corrupt(): array {
		return [
			'not base64' => ['%%%not-base64%%%'],
			'empty' => [''],
		];
	}//end corrupt()

	/**
	 * A row whose challenge is not valid base64, or empty, is spent and yields null.
	 *
	 * @param string $stored The stored challenge column
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('corrupt')]
	public function testACorruptChallengeYieldsNothing(string $stored): void {
		$mapper = $this->createMock(WebAuthnChallengeMapper::class);
		$mapper->expects($this->once())->method('findPending')->with(uid: 'alice', tokenId: 7, purpose: 'unlock')
			->willReturn(['id' => '11', 'challenge' => $stored, 'expires_at' => 2000]);
		$mapper->expects($this->once())->method('deleteById')->with(id: 11)->willReturn(1);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);

		$store = new ExtensionChallengeStore(mapper: $mapper, random: $this->createStub(ISecureRandom::class), timeFactory: $time);

		$this->assertNull($store->take(uid: 'alice', tokenId: 7, purpose: 'unlock'));
	}//end testACorruptChallengeYieldsNothing()
}//end class
