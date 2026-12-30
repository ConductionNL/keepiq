<?php

/**
 * Unit tests for HandoverStatus: every allowed transition, and a refused one per state (REQ-HST-001).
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

use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The status transition table.
 */
class HandoverStatusTest extends TestCase {
	/**
	 * Allowed transitions of design D1.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function allowed(): array {
		return [
			'sent to shown' => ['sent', 'shown'],
			'sent to revoked' => ['sent', 'revoked'],
			'sent to expired' => ['sent', 'expired'],
			'shown to confirmed' => ['shown', 'confirmed'],
			'shown to rotation' => ['shown', 'rotation_requested'],
			'confirmed to rotation' => ['confirmed', 'rotation_requested'],
			'expired to rotation' => ['expired', 'rotation_requested'],
			'rotation to confirmed' => ['rotation_requested', 'confirmed'],
			'rotation back to shown' => ['rotation_requested', 'shown'],
			'rotation back to expired' => ['rotation_requested', 'expired'],
		];
	}//end allowed()

	/**
	 * One refused transition per state.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function refused(): array {
		return [
			'sent cannot be confirmed' => ['sent', 'confirmed'],
			'shown cannot be revoked' => ['shown', 'revoked'],
			'confirmed cannot be shown again' => ['confirmed', 'shown'],
			'expired cannot be confirmed' => ['expired', 'confirmed'],
			'rotation cannot be revoked' => ['rotation_requested', 'revoked'],
			'revoked is final' => ['revoked', 'sent'],
		];
	}//end refused()

	/**
	 * An allowed transition passes.
	 *
	 * @param string $from From
	 * @param string $to   To
	 *
	 * @return void
	 */
	#[DataProvider('allowed')]
	public function testAllowedTransition(string $from, string $to): void {
		$status = new HandoverStatus();
		$this->assertTrue($status->allows(from: $from, to: $to));
		$status->assert(from: $from, to: $to);
	}//end testAllowedTransition()

	/**
	 * A refused transition throws and is not allowed.
	 *
	 * @param string $from From
	 * @param string $to   To
	 *
	 * @return void
	 */
	#[DataProvider('refused')]
	public function testRefusedTransition(string $from, string $to): void {
		$status = new HandoverStatus();
		$this->assertFalse($status->allows(from: $from, to: $to));
		$this->expectException(HandoverException::class);
		$status->assert(from: $from, to: $to);
	}//end testRefusedTransition()

	/**
	 * The six statuses and nothing else.
	 *
	 * @return void
	 */
	public function testThereAreSixStatuses(): void {
		$this->assertSame(['sent', 'shown', 'confirmed', 'expired', 'rotation_requested', 'revoked'], HandoverStatus::ALL);
		$this->assertEqualsCanonicalizing(HandoverStatus::ALL, array_keys(HandoverStatus::TRANSITIONS));
	}//end testThereAreSixStatuses()

	/**
	 * The sources of a status are the statuses whose transitions list it, in the order of the table.
	 *
	 * @return void
	 */
	public function testTheSourcesOfAStatus(): void {
		$status = new HandoverStatus();

		$this->assertSame(['sent', 'rotation_requested'], $status->sourcesOf('shown'));
		$this->assertSame(['shown', 'confirmed', 'expired'], $status->sourcesOf('rotation_requested'));
		$this->assertSame([], $status->sourcesOf('sent'));
		$this->assertSame(['sent'], $status->sourcesOf('revoked'));
		$this->assertSame([], $status->sourcesOf('unknown'));
	}//end testTheSourcesOfAStatus()
}//end class
