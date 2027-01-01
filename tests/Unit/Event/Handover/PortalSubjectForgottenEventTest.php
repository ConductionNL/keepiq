<?php

/**
 * Unit tests for PortalSubjectForgottenEvent.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Event\Handover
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

namespace OCA\Keepiq\Tests\Unit\Event\Handover;

use OCA\Keepiq\Event\Handover\PortalSubjectForgottenEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The forgotten-subject event carries the subject reference.
 */
#[CoversClass(PortalSubjectForgottenEvent::class)]
class PortalSubjectForgottenEventTest extends TestCase {
	/**
	 * The subject reference given is the one read back.
	 *
	 * @return void
	 */
	public function testCarriesTheSubjectRef(): void {
		$event = new PortalSubjectForgottenEvent('subject-42');

		$this->assertInstanceOf(Event::class, $event);
		$this->assertSame('subject-42', $event->getSubjectRef());
	}//end testCarriesTheSubjectRef()
}//end class
