<?php

/**
 * Unit tests for the event that asks the support module for terms for a client.
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Event\Handover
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

namespace OCA\Keepiq\Tests\Unit\Event\Handover;

use OCA\Keepiq\Event\Handover\ClientSupportTermsRequestedEvent;
use PHPUnit\Framework\TestCase;

/**
 * The event carries the request, starts unanswered, and keeps only a usable answer.
 *
 * @covers \OCA\Keepiq\Event\Handover\ClientSupportTermsRequestedEvent
 */
class ClientSupportTermsRequestedEventTest extends TestCase {

	/**
	 * A fresh event for a client.
	 *
	 * @return ClientSupportTermsRequestedEvent
	 */
	private function event(): ClientSupportTermsRequestedEvent {
		return new ClientSupportTermsRequestedEvent('org-1', 'Key compromise', 'high', '2026-12-27T10:00:00+00:00');
	}//end event()

	/**
	 * The request is readable and the event starts without an answer.
	 *
	 * @return void
	 */
	public function testTheRequestIsCarriedAndUnanswered(): void {
		$event = $this->event();

		$this->assertSame('org-1', $event->getClientOrganisationId());
		$this->assertSame('Key compromise', $event->getReason());
		$this->assertSame('high', $event->getUrgency());
		$this->assertSame('2026-12-27T10:00:00+00:00', $event->getRequestedAt());
		$this->assertNull($event->getDeadlineAt());
		$this->assertNull($event->getAgreementLabel());
	}//end testTheRequestIsCarriedAndUnanswered()

	/**
	 * A usable answer is kept, with its label trimmed and cut to 255 characters.
	 *
	 * @return void
	 */
	public function testAUsableAnswerIsKept(): void {
		$event = $this->event();

		$event->answer('2026-12-29T09:00:00+00:00', '  ' . str_repeat('é', 300) . '  ');

		$this->assertSame('2026-12-29T09:00:00+00:00', $event->getDeadlineAt());
		$this->assertSame(str_repeat('é', 255), $event->getAgreementLabel());
	}//end testAUsableAnswerIsKept()

	/**
	 * An answer with an unreadable deadline or a blank label is ignored.
	 *
	 * @return void
	 */
	public function testAnUnusableAnswerIsIgnored(): void {
		$event = $this->event();

		$event->answer('not a date', 'Gold support');
		$event->answer('2026-12-29', '   ');

		$this->assertNull($event->getDeadlineAt());
		$this->assertNull($event->getAgreementLabel());
	}//end testAnUnusableAnswerIsIgnored()
}//end class
