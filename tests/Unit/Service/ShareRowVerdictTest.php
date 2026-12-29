<?php

/**
 * Unit tests for ShareRowVerdict, the judged state of a share row lookup.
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
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Service\ShareRowVerdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for ShareRowVerdict.
 */
class ShareRowVerdictTest extends TestCase {

	/**
	 * Only a trusted verdict hands out its row.
	 *
	 * @return void
	 */
	public function testTrustedRowIsReturnedOnlyForTrusted(): void {
		$row = new ShareTarget();

		$this->assertSame(expected: $row, actual: (new ShareRowVerdict(state: ShareRowVerdict::TRUSTED, row: $row))->trustedRow());

		$others = [
			ShareRowVerdict::NONE,
			ShareRowVerdict::FOREIGN,
			ShareRowVerdict::QUARANTINED,
			ShareRowVerdict::AMBIGUOUS,
			ShareRowVerdict::UNJUDGED,
		];
		foreach ($others as $state) {
			$this->assertNull(actual: (new ShareRowVerdict(state: $state, row: $row))->trustedRow(), message: $state);
		}
	}//end testTrustedRowIsReturnedOnlyForTrusted()

	/**
	 * A trusted verdict without a row answers no row.
	 *
	 * @return void
	 */
	public function testTrustedWithoutRowReturnsNull(): void {
		$this->assertNull(actual: (new ShareRowVerdict(state: ShareRowVerdict::TRUSTED))->trustedRow());
	}//end testTrustedWithoutRowReturnsNull()

	/**
	 * The states and whether each counts as a copy.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function copyStates(): array {
		return [
			'none'        => [ShareRowVerdict::NONE, false],
			'quarantined' => [ShareRowVerdict::QUARANTINED, false],
			'trusted'     => [ShareRowVerdict::TRUSTED, true],
			'ambiguous'   => [ShareRowVerdict::AMBIGUOUS, true],
			'foreign'     => [ShareRowVerdict::FOREIGN, true],
			'unjudged'    => [ShareRowVerdict::UNJUDGED, true],
			'unknown'     => ['something-else', false],
		];
	}//end copyStates()

	/**
	 * A check that refuses copies fails closed on every state but no row and quarantined.
	 *
	 * @param string $state    The verdict state
	 * @param bool   $expected Whether it counts as a copy
	 *
	 * @return void
	 */
	#[DataProvider('copyStates')]
	public function testCountsAsCopy(string $state, bool $expected): void {
		$this->assertSame(expected: $expected, actual: (new ShareRowVerdict(state: $state))->countsAsCopy());
	}//end testCountsAsCopy()

	/**
	 * The check waits for the scan on an unjudged row, and on a foreign row only when the scan cannot judge it.
	 *
	 * @return void
	 */
	public function testAwaitsTheScan(): void {
		$this->assertTrue(condition: (new ShareRowVerdict(state: ShareRowVerdict::UNJUDGED))->awaitsTheScan());
		$this->assertTrue(condition: (new ShareRowVerdict(state: ShareRowVerdict::FOREIGN, scanCannotJudge: true))->awaitsTheScan());
		$this->assertFalse(condition: (new ShareRowVerdict(state: ShareRowVerdict::FOREIGN))->awaitsTheScan());
		$this->assertFalse(condition: (new ShareRowVerdict(state: ShareRowVerdict::TRUSTED, scanCannotJudge: true))->awaitsTheScan());
		$this->assertFalse(condition: (new ShareRowVerdict(state: ShareRowVerdict::QUARANTINED, scanCannotJudge: true))->awaitsTheScan());
		$this->assertFalse(condition: (new ShareRowVerdict(state: ShareRowVerdict::NONE))->awaitsTheScan());
	}//end testAwaitsTheScan()

	/**
	 * Only the user who holds the secret is told the request waits for the scan.
	 *
	 * @return void
	 */
	public function testAwaitsTheScanForHolderOnly(): void {
		$verdict = new ShareRowVerdict(state: ShareRowVerdict::UNJUDGED);

		$this->assertTrue(condition: $verdict->awaitsTheScanFor(secret: $this->secret(ownerType: 'user', ownerId: 'alice'), userId: 'alice'));
		$this->assertFalse(condition: $verdict->awaitsTheScanFor(secret: $this->secret(ownerType: 'user', ownerId: 'alice'), userId: 'bob'));
		$this->assertFalse(condition: $verdict->awaitsTheScanFor(secret: $this->secret(ownerType: 'application', ownerId: 'alice'), userId: 'alice'));
	}//end testAwaitsTheScanForHolderOnly()

	/**
	 * A verdict that does not wait for the scan never tells the holder it does.
	 *
	 * @return void
	 */
	public function testAwaitsTheScanForIsFalseWhenNotWaiting(): void {
		$secret = $this->secret(ownerType: 'user', ownerId: 'alice');

		$this->assertFalse(condition: (new ShareRowVerdict(state: ShareRowVerdict::FOREIGN))->awaitsTheScanFor(secret: $secret, userId: 'alice'));
		$this->assertFalse(condition: (new ShareRowVerdict(state: ShareRowVerdict::TRUSTED))->awaitsTheScanFor(secret: $secret, userId: 'alice'));
		$unjudgedForeign = new ShareRowVerdict(state: ShareRowVerdict::FOREIGN, scanCannotJudge: true);
		$this->assertTrue(condition: $unjudgedForeign->awaitsTheScanFor(secret: $secret, userId: 'alice'));
	}//end testAwaitsTheScanForIsFalseWhenNotWaiting()

	/**
	 * A secret with the given owner.
	 *
	 * @param string $ownerType The owner type
	 * @param string $ownerId   The owner id
	 *
	 * @return Secret
	 */
	private function secret(string $ownerType, string $ownerId): Secret {
		$secret = new Secret();
		$secret->setOwnerType($ownerType);
		$secret->setOwnerId($ownerId);

		return $secret;
	}//end secret()
}//end class
