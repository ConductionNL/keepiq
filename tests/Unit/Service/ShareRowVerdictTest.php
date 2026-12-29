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
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Service\ShareRowVerdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
 */
class ShareRowVerdictTest extends TestCase {

	/**
	 * Only a trusted row is handed out by trustedRow().
	 *
	 * @return void
	 */
	public function testTrustedRowIsReturnedOnlyWhenTrusted(): void {
		$row = new ShareTarget();

		$this->assertSame($row, (new ShareRowVerdict(ShareRowVerdict::TRUSTED, $row))->trustedRow());
		$this->assertNull((new ShareRowVerdict(ShareRowVerdict::FOREIGN, $row))->trustedRow());
		$this->assertNull((new ShareRowVerdict(ShareRowVerdict::QUARANTINED, $row))->trustedRow());
		$this->assertNull((new ShareRowVerdict(ShareRowVerdict::NONE))->trustedRow());
	}//end testTrustedRowIsReturnedOnlyWhenTrusted()

	/**
	 * Which states count as a copy for a check that refuses copies.
	 *
	 * @param string $state    The verdict state
	 * @param bool   $expected Whether it counts as a copy
	 *
	 * @return void
	 */
	#[DataProvider('copyStates')]
	public function testCountsAsCopyFailsClosedUntilTheScanJudged(string $state, bool $expected): void {
		$this->assertSame($expected, (new ShareRowVerdict($state))->countsAsCopy());
	}//end testCountsAsCopyFailsClosedUntilTheScanJudged()

	/**
	 * States and whether they count as a copy.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function copyStates(): array {
		return [
			'trusted'     => [ShareRowVerdict::TRUSTED, true],
			'ambiguous'   => [ShareRowVerdict::AMBIGUOUS, true],
			'foreign'     => [ShareRowVerdict::FOREIGN, true],
			'unjudged'    => [ShareRowVerdict::UNJUDGED, true],
			'none'        => [ShareRowVerdict::NONE, false],
			'quarantined' => [ShareRowVerdict::QUARANTINED, false],
		];
	}//end copyStates()

	/**
	 * The scan is awaited for an unjudged row, and for a foreign row only when the scan cannot judge it.
	 *
	 * @return void
	 */
	public function testAwaitsTheScanForUnjudgedAndUnjudgeableForeignRows(): void {
		$this->assertTrue((new ShareRowVerdict(ShareRowVerdict::UNJUDGED))->awaitsTheScan());
		$this->assertTrue((new ShareRowVerdict(ShareRowVerdict::FOREIGN, null, true))->awaitsTheScan());
		$this->assertFalse((new ShareRowVerdict(ShareRowVerdict::FOREIGN))->awaitsTheScan());
		$this->assertFalse((new ShareRowVerdict(ShareRowVerdict::TRUSTED, null, true))->awaitsTheScan());
		$this->assertFalse((new ShareRowVerdict(ShareRowVerdict::NONE))->awaitsTheScan());
	}//end testAwaitsTheScanForUnjudgedAndUnjudgeableForeignRows()

	/**
	 * The holder is told to wait, anyone else gets the refusal of a copy.
	 *
	 * @return void
	 */
	public function testAwaitsTheScanForTheUserHoldingTheSecretOnly(): void {
		$secret = new Secret();
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');
		$verdict = new ShareRowVerdict(ShareRowVerdict::UNJUDGED);

		$this->assertTrue($verdict->awaitsTheScanFor($secret, 'alice'));
		$this->assertFalse($verdict->awaitsTheScanFor($secret, 'bob'));

		$groupSecret = new Secret();
		$groupSecret->setOwnerType('group');
		$groupSecret->setOwnerId('alice');
		$this->assertFalse($verdict->awaitsTheScanFor($groupSecret, 'alice'));

		$settled = new ShareRowVerdict(ShareRowVerdict::TRUSTED);
		$this->assertFalse($settled->awaitsTheScanFor($secret, 'alice'));
	}//end testAwaitsTheScanForTheUserHoldingTheSecretOnly()
}//end class
