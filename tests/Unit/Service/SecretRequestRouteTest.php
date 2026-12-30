<?php

/**
 * Unit tests for SecretRequestRoute.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use Error;
use OCA\Keepiq\Service\SecretRequestRoute;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A secret request route keeps the creation path, the user, the owning
 * application and the placeholder it was built with.
 */
#[CoversClass(SecretRequestRoute::class)]
class SecretRequestRouteTest extends TestCase {

	/**
	 * A fresh route keeps the placeholder the created secret is made from.
	 *
	 * @return void
	 */
	public function testAFreshRouteKeepsItsPlaceholder(): void {
		$placeholder = ['name' => 'Wifi', 'folderId' => 'f-1', 'typeId' => null];
		$route = new SecretRequestRoute(mode: 'fresh', userId: 'alice', applicationId: '', placeholder: $placeholder);

		$this->assertSame(expected: 'fresh', actual: $route->mode);
		$this->assertSame(expected: 'alice', actual: $route->userId);
		$this->assertSame(expected: '', actual: $route->applicationId);
		$this->assertSame(expected: $placeholder, actual: $route->placeholder);
		$this->assertNull(actual: $route->placeholder['typeId']);
	}//end testAFreshRouteKeepsItsPlaceholder()

	/**
	 * An application route keeps the owning application id.
	 *
	 * @return void
	 */
	public function testAnApplicationRouteKeepsTheOwningApplication(): void {
		$route = new SecretRequestRoute(
			mode: 'application',
			userId: 'bob',
			applicationId: 'app-9',
			placeholder: ['name' => null, 'folderId' => null, 'typeId' => null],
		);

		$this->assertSame(expected: 'application', actual: $route->mode);
		$this->assertSame(expected: 'app-9', actual: $route->applicationId);
	}//end testAnApplicationRouteKeepsTheOwningApplication()

	/**
	 * A built route cannot be changed afterwards.
	 *
	 * @return void
	 */
	public function testABuiltRouteCannotBeChanged(): void {
		$route = new SecretRequestRoute(
			mode: 'plain',
			userId: 'alice',
			applicationId: '',
			placeholder: ['name' => null, 'folderId' => null, 'typeId' => null],
		);

		$this->expectException(exception: Error::class);
		$route->mode = 'fresh';
	}//end testABuiltRouteCannotBeChanged()
}//end class
