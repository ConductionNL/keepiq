<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Service
 * @author   Conduction Development Team <dev@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Service\NewLinkShare;
use PHPUnit\Framework\TestCase;

/**
 * How the passphrase is passed on: a known way is kept on the row, anything
 * else is refused (keepiq-share-sender task 1.1).
 *
 * @spec openspec/changes/archive/2026-12-15-keepiq-share-sender/tasks.md#task-1.1
 */
final class NewLinkShareTest extends TestCase {
	/**
	 * A link share with the given way of passing the passphrase on.
	 *
	 * @param string|null $delivery The way, or null
	 *
	 * @return NewLinkShare
	 */
	private function link(?string $delivery): NewLinkShare {
		return new NewLinkShare(
			secretId: 'secret-1',
			encryptedSnapshot: 'blob',
			salt: 'salt',
			encryptionSuiteId: 'suite-1',
			usageLimit: 1,
			expiresAt: null,
			userId: 'alice',
			passphraseDelivery: $delivery
		);
	}//end link()

	/**
	 * Phone, known and not said are kept on the row as given.
	 *
	 * @return void
	 */
	public function testAKnownWayIsKeptOnTheRow(): void {
		foreach (['phone', 'known', null] as $delivery) {
			$link = $this->link(delivery: $delivery);
			$link->assertValid();
			$this->assertSame(expected: $delivery, actual: $link->toRow(token: 'token-1')->getPassphraseDelivery());
		}
	}//end testAKnownWayIsKeptOnTheRow()

	/**
	 * Any other way is refused before a row exists.
	 *
	 * @return void
	 */
	public function testAnUnknownWayIsRefused(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		$this->link(delivery: 'email')->assertValid();
	}//end testAnUnknownWayIsRefused()
}//end class
