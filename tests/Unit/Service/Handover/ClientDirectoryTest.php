<?php

/**
 * Unit tests for ClientDirectory: keepiq asks pipelinq, stackiq and portaliq
 * through events and fails closed when nobody answers, a listener throws or
 * a row is malformed (REQ-COS-001 to REQ-COS-005).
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

use OCA\Keepiq\Event\Handover\ClientContactsRequestedEvent;
use OCA\Keepiq\Event\Handover\ClientEnvironmentsRequestedEvent;
use OCA\Keepiq\Event\Handover\ClientOrganisationsRequestedEvent;
use OCA\Keepiq\Service\Handover\ClientDirectory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The client directory, asked and never copied.
 */
#[AllowMockObjectsWithoutExpectations]
class ClientDirectoryTest extends TestCase {
	/**
	 * A directory whose dispatcher runs one listener.
	 *
	 * @param callable(Event): void|null $listener The listener, or null for nobody
	 * @param LoggerInterface|null       $logger   The logger
	 *
	 * @return ClientDirectory
	 */
	private function directory(?callable $listener, ?LoggerInterface $logger = null): ClientDirectory {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (Event $event) use ($listener): void {
				if ($listener !== null) {
					$listener($event);
				}
			}
		);

		return new ClientDirectory(dispatcher: $dispatcher, logger: ($logger ?? $this->createStub(LoggerInterface::class)));
	}//end directory()

	/**
	 * Nobody answers: no clients, no environments, no contacts.
	 *
	 * @return void
	 */
	public function testNobodyAnswersMeansNothingIsOffered(): void {
		$directory = $this->directory(listener: null);
		$this->assertSame([], $directory->organisations(staffUid: 'noor'));
		$this->assertSame([], $directory->environments(clientOrganisationId: 'client-zuiddrecht'));
		$this->assertNull($directory->environment(clientOrganisationId: 'client-zuiddrecht', environmentRef: 'zuiddrecht.conduction.cloud'));
		$this->assertNull($directory->administrator(clientOrganisationId: 'client-zuiddrecht', subjectRef: 'portal:fatima'));
	}//end testNobodyAnswersMeansNothingIsOffered()

	/**
	 * A throwing listener is caught and logged; the answer is empty.
	 *
	 * @return void
	 */
	public function testAThrowingListenerFailsClosed(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('ClientOrganisationsRequestedEvent'));
		$directory = $this->directory(listener: static fn () => throw new RuntimeException('pipelinq down'), logger: $logger);
		$this->assertSame([], $directory->organisations(staffUid: 'noor'));
	}//end testAThrowingListenerFailsClosed()

	/**
	 * A row without an id is left out and the event is named in a warning.
	 *
	 * @return void
	 */
	public function testAMalformedRowIsLeftOut(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('ClientOrganisationsRequestedEvent'));
		$directory = $this->directory(
			listener: static function (Event $event): void {
				if ($event instanceof ClientOrganisationsRequestedEvent) {
					$event->answer(rows: [['id' => 'client-zuiddrecht', 'name' => 'Gemeente Zuiddrecht'], ['name' => 'No id']]);
				}
			},
			logger: $logger
		);
		$this->assertSame([['id' => 'client-zuiddrecht', 'name' => 'Gemeente Zuiddrecht']], $directory->organisations(staffUid: 'noor'));
	}//end testAMalformedRowIsLeftOut()

	/**
	 * Environments come from the answer for that client only.
	 *
	 * @return void
	 */
	public function testEnvironmentsComeFromTheAnswer(): void {
		$directory = $this->directory(
			listener: static function (Event $event): void {
				if ($event instanceof ClientEnvironmentsRequestedEvent && $event->getClientOrganisationId() === 'client-zuiddrecht') {
					$event->answer(rows: [['ref' => 'zuiddrecht.conduction.cloud', 'label' => 'zuiddrecht.conduction.cloud']]);
				}
			}
		);
		$this->assertNotNull($directory->environment(clientOrganisationId: 'client-zuiddrecht', environmentRef: 'zuiddrecht.conduction.cloud'));
		$this->assertNull($directory->environment(clientOrganisationId: 'client-zuiddrecht', environmentRef: 'typed-by-staff.example'));
		$this->assertSame([], $directory->environments(clientOrganisationId: 'client-westerhaven'));
	}//end testEnvironmentsComeFromTheAnswer()

	/**
	 * Only contacts marked administrator are administrators.
	 *
	 * @return void
	 */
	public function testOnlyAdministratorsCanReceive(): void {
		$directory = $this->directory(
			listener: static function (Event $event): void {
				if ($event instanceof ClientContactsRequestedEvent) {
					$event->answer(
						rows: [
							['subjectRef' => 'portal:fatima', 'name' => 'Fatima el Idrissi', 'role' => 'beheer', 'isAdministrator' => true],
							['subjectRef' => 'portal:joris', 'name' => 'Joris Smit', 'role' => 'beheer', 'isAdministrator' => true],
							['subjectRef' => 'portal:bram', 'name' => 'Bram Kok', 'role' => 'lezen', 'isAdministrator' => false],
						]
					);
				}
			}
		);
		$this->assertSame(['portal:fatima', 'portal:joris'], array_keys($directory->administrators(clientOrganisationId: 'client-zuiddrecht')));
		$this->assertNull($directory->administrator(clientOrganisationId: 'client-zuiddrecht', subjectRef: 'portal:bram'));
		$this->assertCount(3, $directory->contacts(clientOrganisationId: 'client-zuiddrecht'));
	}//end testOnlyAdministratorsCanReceive()

	/**
	 * A contact whose administrator flag is not a strict boolean is left out.
	 *
	 * @return void
	 */
	public function testAContactWithoutAStrictAdministratorFlagIsLeftOut(): void {
		$directory = $this->directory(
			listener: static function (Event $event): void {
				if ($event instanceof ClientContactsRequestedEvent) {
					$event->answer(
						rows: [
							['subjectRef' => 'portal:fatima', 'name' => 'Fatima el Idrissi', 'role' => 'beheer', 'isAdministrator' => true],
							['subjectRef' => 'portal:joris', 'name' => 'Joris Smit', 'role' => 'beheer', 'isAdministrator' => 'true'],
							['subjectRef' => 'portal:bram', 'name' => 'Bram Kok', 'role' => 'lezen', 'isAdministrator' => 1],
						]
					);
				}
			}
		);
		$this->assertSame(['portal:fatima'], array_column($directory->contacts(clientOrganisationId: 'client-zuiddrecht'), 'subjectRef'));
	}//end testAContactWithoutAStrictAdministratorFlagIsLeftOut()
}//end class
