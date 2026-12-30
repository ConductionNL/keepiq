<?php

/**
 * Unit tests for the listener that anonymises handovers of a forgotten portal subject.
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Listener
 *
 * @author    Conduction <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://github.com/ConductionNL/keepiq
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Listener;

use OCA\Keepiq\Event\Handover\PortalSubjectForgottenEvent;
use OCA\Keepiq\Listener\PortalSubjectForgottenListener;
use OCA\Keepiq\Service\Handover\HandoverRetention;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A forgotten subject's handovers are anonymised; any other event is ignored and a failure is logged, not thrown.
 *
 * @covers \OCA\Keepiq\Listener\PortalSubjectForgottenListener
 */
#[CoversClass(PortalSubjectForgottenListener::class)]
#[UsesClass(PortalSubjectForgottenEvent::class)]
class PortalSubjectForgottenListenerTest extends TestCase {

	/**
	 * The forgotten subject is handed to the retention service.
	 *
	 * @return void
	 */
	public function testAForgottenSubjectIsAnonymised(): void {
		$retention = $this->createMock(HandoverRetention::class);
		$retention->expects($this->once())->method('anonymise')->with('subject-9')->willReturn(2);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('error');

		(new PortalSubjectForgottenListener($retention, $logger))->handle(new PortalSubjectForgottenEvent('subject-9'));
	}//end testAForgottenSubjectIsAnonymised()

	/**
	 * Another event does nothing.
	 *
	 * @return void
	 */
	public function testAnotherEventIsIgnored(): void {
		$retention = $this->createMock(HandoverRetention::class);
		$retention->expects($this->never())->method('anonymise');

		(new PortalSubjectForgottenListener($retention, $this->createMock(LoggerInterface::class)))->handle(new Event());
	}//end testAnotherEventIsIgnored()

	/**
	 * A failing anonymisation is logged with its exception and does not reach the event dispatcher.
	 *
	 * @return void
	 */
	public function testAFailureIsLoggedNotThrown(): void {
		$failure   = new RuntimeException('database gone');
		$retention = $this->createMock(HandoverRetention::class);
		$retention->method('anonymise')->willThrowException($failure);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			$this->stringContains('anonymising a forgotten portal subject failed'),
			['app' => 'keepiq', 'exception' => $failure]
		);

		(new PortalSubjectForgottenListener($retention, $logger))->handle(new PortalSubjectForgottenEvent('subject-9'));
	}//end testAFailureIsLoggedNotThrown()
}//end class
