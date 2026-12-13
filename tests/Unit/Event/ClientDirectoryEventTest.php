<?php

/**
 * Unit tests for the client-directory events: typed answers that refuse malformed rows.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Event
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

namespace OCA\Keepiq\Tests\Unit\Event;

use InvalidArgumentException;
use OCA\Keepiq\Event\ClientContactsRequestedEvent;
use OCA\Keepiq\Event\ClientDirectoryRequestedEvent;
use OCA\Keepiq\Event\ClientEnvironmentsRequestedEvent;
use OCA\Keepiq\Event\ClientOrganisationsRequestedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for ClientOrganisations/Environments/ContactsRequestedEvent.
 */
#[CoversClass(ClientDirectoryRequestedEvent::class)]
#[CoversClass(ClientOrganisationsRequestedEvent::class)]
#[CoversClass(ClientEnvironmentsRequestedEvent::class)]
#[CoversClass(ClientContactsRequestedEvent::class)]
class ClientDirectoryEventTest extends TestCase {
	/**
	 * Organisations: well-formed rows are kept, a row without an id is left out and counted.
	 *
	 * @return void
	 */
	public function testOrganisationsKeepWellFormedRowsAndCountMalformedOnes(): void {
		$event = new ClientOrganisationsRequestedEvent('noor');
		$event->answer(
			[
				['id' => 'c-zuiddrecht', 'name' => 'Gemeente Zuiddrecht', 'extra' => 'dropped'],
				['name' => 'No id'],
				['id' => '  ', 'name' => 'Blank id'],
				'not a row',
			]
		);
		$event->addOrganisation('c-noorderwaard', 'Gemeente Noorderwaard');

		$this->assertSame('noor', $event->getStaffUid());
		$this->assertSame(
			[
				['id' => 'c-zuiddrecht', 'name' => 'Gemeente Zuiddrecht'],
				['id' => 'c-noorderwaard', 'name' => 'Gemeente Noorderwaard'],
			],
			$event->getRows()
		);
		$this->assertSame(3, $event->getRefusedCount());
	}//end testOrganisationsKeepWellFormedRowsAndCountMalformedOnes()

	/**
	 * The typed setter refuses a blank field.
	 *
	 * @return void
	 */
	public function testTypedSetterRefusesABlankName(): void {
		$event = new ClientOrganisationsRequestedEvent('noor');

		$this->expectException(InvalidArgumentException::class);
		$event->addOrganisation('c-zuiddrecht', '');
	}//end testTypedSetterRefusesABlankName()

	/**
	 * Environments carry ref and label.
	 *
	 * @return void
	 */
	public function testEnvironmentsRequireRefAndLabel(): void {
		$event = new ClientEnvironmentsRequestedEvent('c-zuiddrecht');
		$event->addEnvironment('zuiddrecht.conduction.cloud', 'zuiddrecht.conduction.cloud');
		$event->answer([['ref' => 'x'], ['label' => 'y']]);

		$this->assertSame('c-zuiddrecht', $event->getClientId());
		$this->assertSame([['ref' => 'zuiddrecht.conduction.cloud', 'label' => 'zuiddrecht.conduction.cloud']], $event->getRows());
		$this->assertSame(2, $event->getRefusedCount());
	}//end testEnvironmentsRequireRefAndLabel()

	/**
	 * Contacts need a boolean administrator flag; a re-check by ref refuses other subjects.
	 *
	 * @return void
	 */
	public function testContactsNeedABooleanRoleAndStayWithinTheAskedSubjects(): void {
		$event = new ClientContactsRequestedEvent('c-zuiddrecht', ['fatima']);
		$event->answer(
			[
				['subjectRef' => 'fatima', 'name' => 'Fatima el Idrissi', 'role' => 'beheer', 'isAdministrator' => true],
				['subjectRef' => 'bram', 'name' => 'Bram Kok', 'role' => 'lezen', 'isAdministrator' => false],
				['subjectRef' => 'fatima', 'name' => 'Fatima el Idrissi', 'role' => 'beheer', 'isAdministrator' => 'yes'],
				['subjectRef' => 'fatima', 'name' => 'Fatima el Idrissi', 'role' => 'beheer', 'isAdministrator' => true, 'lastActive' => 5],
			]
		);

		$this->assertSame(['fatima'], $event->getSubjectRefs());
		$this->assertSame(
			[['subjectRef' => 'fatima', 'name' => 'Fatima el Idrissi', 'role' => 'beheer', 'isAdministrator' => true, 'lastActive' => null]],
			$event->getRows()
		);
		$this->assertSame(3, $event->getRefusedCount());

		$all = new ClientContactsRequestedEvent('c-zuiddrecht');
		$all->addContact('bram', 'Bram Kok', 'lezen', false, '2026-12-01T09:00:00Z');
		$this->assertNull($all->getSubjectRefs());
		$this->assertSame('2026-12-01T09:00:00Z', $all->getRows()[0]['lastActive']);
		$this->assertFalse($all->getRows()[0]['isAdministrator']);
	}//end testContactsNeedABooleanRoleAndStayWithinTheAskedSubjects()
}//end class
