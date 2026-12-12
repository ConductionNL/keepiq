<?php

/**
 * Keepiq - HandoverStatus tests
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
 * Every allowed transition of design D1 passes and one refused transition
 * per state fails.
 */
class HandoverStatusTest extends TestCase {
	/**
	 * The allowed transitions.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function allowed(): array {
		return [
			'reveal' => ['sent', 'shown'],
			'revoke' => ['sent', 'revoked'],
			'expire' => ['sent', 'expired'],
			'confirm' => ['shown', 'confirmed'],
			'rotate shown' => ['shown', 'rotation_requested'],
			'rotate confirmed' => ['confirmed', 'rotation_requested'],
			'ask again' => ['expired', 'rotation_requested'],
			'follow-up confirmed' => ['rotation_requested', 'confirmed'],
			'declined back to shown' => ['rotation_requested', 'shown'],
			'declined back to expired' => ['rotation_requested', 'expired'],
		];
	}

	/**
	 * One refused transition per state.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function refused(): array {
		return [
			'sent to confirmed' => ['sent', 'confirmed'],
			'shown to revoked' => ['shown', 'revoked'],
			'confirmed to shown' => ['confirmed', 'shown'],
			'expired to confirmed' => ['expired', 'confirmed'],
			'rotation to revoked' => ['rotation_requested', 'revoked'],
			'revoked to sent' => ['revoked', 'sent'],
		];
	}

	/**
	 * @param string $from From
	 * @param string $to   To
	 *
	 * @return void
	 */
	#[DataProvider('allowed')]
	public function testAllowed(string $from, string $to): void {
		(new HandoverStatus())->assert(from: $from, to: $to);
		$this->assertTrue((new HandoverStatus())->allows(from: $from, to: $to));
	}

	/**
	 * @param string $from From
	 * @param string $to   To
	 *
	 * @return void
	 */
	#[DataProvider('refused')]
	public function testRefused(string $from, string $to): void {
		$this->expectException(HandoverException::class);
		(new HandoverStatus())->assert(from: $from, to: $to);
	}

	/**
	 * The sources of rotation_requested.
	 *
	 * @return void
	 */
	public function testSourcesOf(): void {
		$this->assertSame(['shown', 'confirmed', 'expired'], (new HandoverStatus())->sourcesOf(to: 'rotation_requested'));
	}
}
