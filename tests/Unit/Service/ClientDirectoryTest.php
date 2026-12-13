<?php

/**
 * Unit tests for ClientDirectory: asks by event, fails closed, re-checks the role.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Event\ClientContactsRequestedEvent;
use OCA\Keepiq\Event\ClientDirectoryRequestedEvent;
use OCA\Keepiq\Event\ClientEnvironmentsRequestedEvent;
use OCA\Keepiq\Event\ClientOrganisationsRequestedEvent;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\ClientDirectory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for the client directory.
 */
#[CoversClass(ClientDirectory::class)]
#[CoversClass(ClientDirectoryRequestedEvent::class)]
#[CoversClass(ClientOrganisationsRequestedEvent::class)]
#[CoversClass(ClientEnvironmentsRequestedEvent::class)]
#[CoversClass(ClientContactsRequestedEvent::class)]
class ClientDirectoryTest extends TestCase {
	/**
	 * Warnings logged, as [message, context].
	 *
	 * @var list<array{0: string, 1: array<string, mixed>}>
	 */
	private array $warnings = [];

	/**
	 * A directory whose dispatcher runs the given listener (or none).
	 *
	 * @param callable|null $listener Receives the dispatched event
	 *
	 * @return ClientDirectory
	 */
	private function directory(?callable $listener): ClientDirectory {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (Event $event) use ($listener): void {
				if ($listener !== null) {
					$listener($event);
				}
			}
		);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(
			function (string $message, array $context = []): void {
				$this->warnings[] = [$message, $context];
			}
		);
		return new ClientDirectory($dispatcher, $logger);
	}//end directory()

	/**
	 * No listener: every list is empty and no administrator is found (REQ-COS-005).
	 *
	 * @return void
	 */
	public function testNoListenerMeansEmptyListsAndNoAccess(): void {
		$directory = $this->directory(null);

		$this->assertSame([], $directory->organisationsFor('noor'));
		$this->assertSame([], $directory->environmentsFor('c-zuiddrecht'));
		$this->assertSame([], $directory->contactsFor('c-zuiddrecht'));
		$this->expectException(NotFoundException::class);
		$directory->assertAdministrator('c-zuiddrecht', 'fatima');
	}//end testNoListenerMeansEmptyListsAndNoAccess()

	/**
	 * A throwing listener: empty list, warning naming the event, even after it added rows.
	 *
	 * @return void
	 */
	public function testThrowingListenerReadsAsEmptyWithAWarning(): void {
		$directory = $this->directory(
			function (Event $event): void {
				if ($event instanceof ClientOrganisationsRequestedEvent) {
					$event->addOrganisation('c-zuiddrecht', 'Gemeente Zuiddrecht');
				}

				throw new RuntimeException('pipelinq down');
			}
		);

		$this->assertSame([], $directory->organisationsFor('noor'));
		$this->assertCount(1, $this->warnings);
		$this->assertSame('ClientOrganisationsRequestedEvent', $this->warnings[0][1]['event']);
	}//end testThrowingListenerReadsAsEmptyWithAWarning()

	/**
	 * A malformed row is left out and a warning names the event (REQ-COS-001 scenario).
	 *
	 * @return void
	 */
	public function testMalformedRowIsLeftOutWithAWarning(): void {
		$directory = $this->directory(
			function (Event $event): void {
				if ($event instanceof ClientOrganisationsRequestedEvent) {
					$this->assertSame('noor', $event->getStaffUid());
					$event->answer([['id' => 'c-zuiddrecht', 'name' => 'Gemeente Zuiddrecht'], ['name' => 'No id']]);
				}
			}
		);

		$this->assertSame([['id' => 'c-zuiddrecht', 'name' => 'Gemeente Zuiddrecht']], $directory->organisationsFor('noor'));
		$this->assertCount(1, $this->warnings);
		$this->assertSame(['event' => 'ClientOrganisationsRequestedEvent', 'count' => 1], $this->warnings[0][1]);
	}//end testMalformedRowIsLeftOutWithAWarning()

	/**
	 * A good answer for each question comes back as given, without warnings.
	 *
	 * @return void
	 */
	public function testGoodAnswersComeBackAsGiven(): void {
		$directory = $this->directory(
			function (Event $event): void {
				if ($event instanceof ClientEnvironmentsRequestedEvent && $event->getClientId() === 'c-zuiddrecht') {
					$event->addEnvironment('zuiddrecht.conduction.cloud', 'zuiddrecht.conduction.cloud');
				}

				if ($event instanceof ClientContactsRequestedEvent) {
					$event->addContact('fatima', 'Fatima el Idrissi', 'beheer', true);
					$event->addContact('bram', 'Bram Kok', 'lezen', false);
				}
			}
		);

		$this->assertSame([['ref' => 'zuiddrecht.conduction.cloud', 'label' => 'zuiddrecht.conduction.cloud']], $directory->environmentsFor('c-zuiddrecht'));
		$this->assertSame([], $directory->environmentsFor('c-other'));
		$this->assertSame(['fatima', 'bram'], array_column($directory->contactsFor('c-zuiddrecht'), 'subjectRef'));
		$this->assertSame([], $this->warnings);
	}//end testGoodAnswersComeBackAsGiven()

	/**
	 * The administrator re-check (REQ-COS-004): an administrator passes; a removed
	 * role, an unknown subject and another client's administrator are refused.
	 *
	 * @return void
	 */
	public function testAssertAdministratorAsksForTheOneSubjectEveryTime(): void {
		$asked = [];
		$directory = $this->directory(
			function (Event $event) use (&$asked): void {
				if ($event instanceof ClientContactsRequestedEvent === false) {
					return;
				}

				$asked[] = [$event->getClientId(), $event->getSubjectRefs()];
				$roster = [
					'c-zuiddrecht'   => [['fatima', true], ['former', false]],
					'c-noorderwaard' => [['sanne', true]],
				];
				foreach ($roster[$event->getClientId()] ?? [] as [$ref, $admin]) {
					if (in_array($ref, $event->getSubjectRefs() ?? [], true) === true) {
						$event->addContact($ref, $ref, $admin === true ? 'beheer' : 'lezen', $admin);
					}
				}
			}
		);

		$directory->assertAdministrator('c-zuiddrecht', 'fatima');
		$this->assertSame([['c-zuiddrecht', ['fatima']]], $asked);

		foreach ([['c-zuiddrecht', 'former'], ['c-zuiddrecht', 'unknown'], ['c-zuiddrecht', 'sanne'], ['', 'fatima']] as [$client, $subject]) {
			try {
				$directory->assertAdministrator($client, $subject);
				$this->fail('Expected a refusal for '.$subject.' at '.$client);
			} catch (NotFoundException) {
				$this->addToAssertionCount(1);
			}
		}
	}//end testAssertAdministratorAsksForTheOneSubjectEveryTime()
}//end class
