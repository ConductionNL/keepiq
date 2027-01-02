<?php

/**
 * Unit tests for UserLifecycleEventRegistrar: each core event that changes an account or a group
 * membership reaches the listener that mirrors it into the vault.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/user-sharing/spec.md
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Listener;

use OCA\Keepiq\Event\Handover\PortalSubjectForgottenEvent;
use OCA\Keepiq\Listener\PortalSubjectForgottenListener;
use OCA\Keepiq\Listener\TokenInvalidatedListener;
use OCA\Keepiq\Listener\UserAddedToGroupListener;
use OCA\Keepiq\Listener\UserDeletedListener;
use OCA\Keepiq\Listener\UserLifecycleEventRegistrar;
use OCA\Keepiq\Listener\UserRemovedFromGroupListener;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Authentication\Events\TokenInvalidatedEvent;
use OCP\Group\Events\UserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Keepiq\Listener\UserLifecycleEventRegistrar
 */
class UserLifecycleEventRegistrarTest extends TestCase {

	/**
	 * Run the registrar against a recording context.
	 *
	 * @return array<int, array{0: string, 1: string}> The `[event, listener]` pairs it registered, in order.
	 */
	private function registered(): array {
		$pairs = [];
		$context = $this->createStub(IRegistrationContext::class);
		$context->method('registerEventListener')->willReturnCallback(
			static function (string $event, string $listener) use (&$pairs, $context): IRegistrationContext {
				$pairs[] = [$event, $listener];
				return $context;
			}
		);

		(new UserLifecycleEventRegistrar())->register(context: $context);

		return $pairs;
	}//end registered()

	/**
	 * Every account and group event reaches its own listener, once.
	 *
	 * @return void
	 */
	public function testEachLifecycleEventIsBoundToItsListener(): void {
		$this->assertSame(
			[
				[UserAddedEvent::class, UserAddedToGroupListener::class],
				[UserRemovedEvent::class, UserRemovedFromGroupListener::class],
				[UserDeletedEvent::class, UserDeletedListener::class],
				[TokenInvalidatedEvent::class, TokenInvalidatedListener::class],
				[PortalSubjectForgottenEvent::class, PortalSubjectForgottenListener::class],
			],
			$this->registered()
		);
	}//end testEachLifecycleEventIsBoundToItsListener()

	/**
	 * A deleted account has its vault data removed, so the delete event must have a listener.
	 *
	 * @return void
	 */
	public function testADeletedAccountHasAListener(): void {
		$events = array_column($this->registered(), 0);

		$this->assertContains(UserDeletedEvent::class, $events);
		$this->assertSame(count($events), count(array_unique($events)), 'no event is bound twice');
	}//end testADeletedAccountHasAListener()
}//end class
