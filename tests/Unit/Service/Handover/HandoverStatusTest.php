<?php

/**
 * The handover item transition table.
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

use OCA\Keepiq\Exception\ConflictException;
use OCA\Keepiq\Service\Handover\HandoverStatus as S;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * REQ-HST-001: every allowed transition of design D1, and one refused
 * transition per state.
 *
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-a-handover-item-moves-only-along-the-allowed-transitions-req-hst-001
 */
class HandoverStatusTest extends TestCase {

	/**
	 * Every transition of design D1, with who makes it.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function allowed(): array {
		return [
			'reveal' => [S::SENT, S::SHOWN, S::BY_RECIPIENT],
			'revoke' => [S::SENT, S::REVOKED, S::BY_STAFF],
			'expiry' => [S::SENT, S::EXPIRED, S::BY_SYSTEM],
			'confirm' => [S::SHOWN, S::CONFIRMED, S::BY_RECIPIENT],
			'rotation after reveal' => [S::SHOWN, S::ROTATION_REQUESTED, S::BY_RECIPIENT],
			'rotation after confirm' => [S::CONFIRMED, S::ROTATION_REQUESTED, S::BY_RECIPIENT],
			'ask again after expiry' => [S::EXPIRED, S::ROTATION_REQUESTED, S::BY_RECIPIENT],
			'follow-up confirmed' => [S::ROTATION_REQUESTED, S::CONFIRMED, S::BY_SYSTEM],
			'declined, was shown' => [S::ROTATION_REQUESTED, S::SHOWN, S::BY_SYSTEM],
			'declined, was expired' => [S::ROTATION_REQUESTED, S::EXPIRED, S::BY_SYSTEM],
		];
	}//end allowed()

	/**
	 * One refused transition per state, plus a right move by the wrong actor.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function refused(): array {
		return [
			'sent cannot be confirmed unseen' => [S::SENT, S::CONFIRMED, S::BY_RECIPIENT],
			'shown cannot be revoked' => [S::SHOWN, S::REVOKED, S::BY_STAFF],
			'confirmed cannot go back to shown' => [S::CONFIRMED, S::SHOWN, S::BY_RECIPIENT],
			'an expired item cannot be confirmed' => [S::EXPIRED, S::CONFIRMED, S::BY_RECIPIENT],
			'a recipient cannot close a rotation request' => [S::ROTATION_REQUESTED, S::CONFIRMED, S::BY_RECIPIENT],
			'revoked is final' => [S::REVOKED, S::SENT, S::BY_STAFF],
			'staff cannot reveal' => [S::SENT, S::SHOWN, S::BY_STAFF],
			'a recipient cannot expire' => [S::SENT, S::EXPIRED, S::BY_RECIPIENT],
			'unknown status' => ['lost', S::SHOWN, S::BY_RECIPIENT],
		];
	}//end refused()

	/**
	 * Every allowed transition passes.
	 *
	 * @param string $from From
	 * @param string $to   To
	 * @param string $by   Who
	 *
	 * @return void
	 */
	#[DataProvider('allowed')]
	public function testAllowedTransitionPasses(string $from, string $to, string $by): void {
		$this->assertTrue(S::allows(from: $from, to: $to, by: $by));
		S::assertAllowed(from: $from, to: $to, by: $by);
	}//end testAllowedTransitionPasses()

	/**
	 * Every other transition is refused.
	 *
	 * @param string $from From
	 * @param string $to   To
	 * @param string $by   Who
	 *
	 * @return void
	 */
	#[DataProvider('refused')]
	public function testRefusedTransitionThrows(string $from, string $to, string $by): void {
		$this->assertFalse(S::allows(from: $from, to: $to, by: $by));
		$this->expectException(ConflictException::class);
		S::assertAllowed(from: $from, to: $to, by: $by);
	}//end testRefusedTransitionThrows()

	/**
	 * The table holds exactly the ten transitions of design D1 and only known statuses.
	 *
	 * @return void
	 */
	public function testTheTableIsExactlyDesignD1(): void {
		$count = 0;
		foreach (S::TRANSITIONS as $from => $targets) {
			$this->assertTrue(S::isKnown($from), $from);
			foreach ($targets as $to => $by) {
				$this->assertTrue(S::isKnown($to), $to);
				$this->assertContains($by, [S::BY_RECIPIENT, S::BY_STAFF, S::BY_SYSTEM]);
				$count++;
			}
		}

		$this->assertSame(count(self::allowed()), $count);
		$this->assertSame(S::ALL, array_keys(S::TRANSITIONS));
		$this->assertSame(['sent', 'shown', 'confirmed', 'expired', 'rotation_requested', 'revoked'], S::ALL);
	}//end testTheTableIsExactlyDesignD1()

	/**
	 * Without a required confirmation, shown is the end state for confirming.
	 *
	 * @return void
	 */
	public function testNoConfirmWhenTheHandoverDoesNotAskForOne(): void {
		$this->assertFalse(S::allows(from: S::SHOWN, to: S::CONFIRMED, by: S::BY_RECIPIENT, confirmationRequired: false));
		$this->assertTrue(S::allows(from: S::SHOWN, to: S::ROTATION_REQUESTED, by: S::BY_RECIPIENT, confirmationRequired: false));
	}//end testNoConfirmWhenTheHandoverDoesNotAskForOne()
}//end class
