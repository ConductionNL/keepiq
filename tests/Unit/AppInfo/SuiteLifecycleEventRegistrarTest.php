<?php

/**
 * Tests for the suite-lifecycle listener graph.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\AppInfo
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\AppInfo;

use OCA\Keepiq\Listener\SuiteLifecycleEventRegistrar;
use OCA\Keepiq\Event\EncryptionSuiteRevokedEvent;
use OCA\Keepiq\Event\SuiteMigrationAbortedEvent;
use OCA\Keepiq\Event\SuiteMigrationCompletedEvent;
use OCA\Keepiq\Event\SuiteMigrationStartedEvent;
use OCA\Keepiq\Listener\EmergencyAccessSuiteRevocationListener;
use OCA\Keepiq\Listener\EncryptionSuiteRevokedListener;
use OCA\Keepiq\Listener\EmergencyAccessSuiteRotationListener;
use OCA\Keepiq\Listener\RecoverySuiteListener;
use OCA\Keepiq\Listener\SuiteCompromiseListener;
use OCA\Keepiq\Listener\SuiteMigrationAbortedListener;
use OCA\Keepiq\Listener\SuiteMigrationCompletedListener;
use OCA\Keepiq\Listener\SuiteMigrationStartedListener;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\TestCase;

/**
 * The revoke event carries no compromise cascade.
 *
 * The administrator's compromise cascade reads the ShareTargets and emergency
 * contacts that the revoke listeners delete. As a listener on the same event it
 * depended on running first, and it still missed the second suite of a
 * migration, whose rows the FIRST revoke had already swept (keepiq#864). It now
 * runs from CompromiseContainmentService, which collects before any revoke.
 * This test keeps it from being wired back onto the event.
 */
class SuiteLifecycleEventRegistrarTest extends TestCase {

	/**
	 * Only the sweep, the emergency-access cleanup and the recovery cleanup
	 * listen to a revoke.
	 *
	 * @return void
	 */
	public function testTheRevokeEventHasOnlyTheCleanupListeners(): void {
		$registrations = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerEventListener')->willReturnCallback(
			static function (string $event, string $listener, int $priority = 0) use (&$registrations): void {
				$registrations[] = ['event' => $event, 'listener' => $listener];
			}
		);

		(new SuiteLifecycleEventRegistrar())->register(context: $context);

		$onRevoke = array_values(
			array_map(
				static fn (array $registration): string => $registration['listener'],
				array_filter(
					$registrations,
					static fn (array $registration): bool => $registration['event'] === EncryptionSuiteRevokedEvent::class
				)
			)
		);
		sort($onRevoke);

		$this->assertSame(
			expected: [
				EmergencyAccessSuiteRevocationListener::class,
				EncryptionSuiteRevokedListener::class,
				// Deletes the revoked suite's recovery enrolments and ends its
				// open recovery requests (crypto-organisation-account-recovery D7).
				RecoverySuiteListener::class,
			],
			actual: $onRevoke
		);

	}//end testTheRevokeEventHasOnlyTheCleanupListeners()

	/**
	 * Every event reaches exactly the listeners the graph names, in registration order; an abort reaches only its
	 * own listener, because nothing migrated and the old suite stays active.
	 *
	 * @return void
	 */
	public function testEveryEventReachesItsListenersInOrder(): void {
		$registrations = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerEventListener')->willReturnCallback(
			static function (string $event, string $listener, int $priority = 0) use (&$registrations): void {
				$registrations[] = [$event, $listener];
			}
		);

		(new SuiteLifecycleEventRegistrar())->register(context: $context);

		$this->assertSame(
			expected: [
				[SuiteMigrationStartedEvent::class, SuiteMigrationStartedListener::class],
				[SuiteMigrationCompletedEvent::class, SuiteMigrationCompletedListener::class],
				[SuiteMigrationAbortedEvent::class, SuiteMigrationAbortedListener::class],
				[EncryptionSuiteRevokedEvent::class, EncryptionSuiteRevokedListener::class],
				[SuiteMigrationCompletedEvent::class, SuiteCompromiseListener::class],
				[SuiteMigrationCompletedEvent::class, EmergencyAccessSuiteRotationListener::class],
				[EncryptionSuiteRevokedEvent::class, EmergencyAccessSuiteRevocationListener::class],
				[SuiteMigrationCompletedEvent::class, RecoverySuiteListener::class],
				[EncryptionSuiteRevokedEvent::class, RecoverySuiteListener::class],
			],
			actual: $registrations
		);
	}//end testEveryEventReachesItsListenersInOrder()

}//end class
