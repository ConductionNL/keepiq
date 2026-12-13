<?php

/**
 * Keepiq - ClientDirectory and directory event tests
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
use OCA\Keepiq\Tests\Support\HandoverFixture;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * No listener, a throwing listener and malformed rows read as nothing; a
 * good answer comes through; the role is checked for one subject.
 */
class ClientDirectoryTest extends TestCase {
	/**
	 * A directory whose dispatcher answers with a callback.
	 *
	 * @param callable|null        $answer Answers the event, or null for no listener
	 * @param LoggerInterface|null $logger The logger
	 *
	 * @return ClientDirectory
	 */
	private function directory(?callable $answer, ?LoggerInterface $logger = null): ClientDirectory {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(static function (Event $event) use ($answer): void {
			if ($answer !== null) {
				$answer($event);
			}
		});

		return new ClientDirectory(dispatcher: $dispatcher, logger: $logger ?? $this->createMock(LoggerInterface::class));
	}

	/**
	 * Zuiddrecht's contacts: Fatima and Joris administer, Bram reads.
	 *
	 * @return callable
	 */
	private function zuiddrecht(): callable {
		return static function (Event $event): void {
			if ($event instanceof ClientOrganisationsRequestedEvent) {
				$event->answer([['id' => HandoverFixture::CLIENT, 'name' => 'Gemeente Zuiddrecht'], ['name' => 'no id']]);
			}

			if ($event instanceof ClientEnvironmentsRequestedEvent && $event->getClientOrganisationId() === HandoverFixture::CLIENT) {
				$event->answer([['ref' => 'zuiddrecht.conduction.cloud', 'label' => 'zuiddrecht.conduction.cloud']]);
			}

			if ($event instanceof ClientContactsRequestedEvent && $event->getClientOrganisationId() === HandoverFixture::CLIENT) {
				$rows = [
					['subjectRef' => HandoverFixture::FATIMA, 'name' => 'Fatima el Idrissi', 'role' => 'beheer', 'isAdministrator' => true],
					['subjectRef' => HandoverFixture::JORIS, 'name' => 'Joris Smit', 'role' => 'beheer', 'isAdministrator' => true],
					['subjectRef' => HandoverFixture::BRAM, 'name' => 'Bram Kok', 'role' => 'lezen', 'isAdministrator' => false],
					['subjectRef' => 'x', 'name' => 'Malformed', 'role' => 'beheer', 'isAdministrator' => 'yes'],
				];
				$refs = $event->getSubjectRefs();
				$event->answer(array_values(array_filter($rows, static fn (array $r): bool => $refs === [] || in_array($r['subjectRef'], $refs, true))));
			}
		};
	}

	/**
	 * Without a listener there is no client scope.
	 *
	 * @return void
	 */
	public function testNoListenerIsEmpty(): void {
		$directory = $this->directory(answer: null);
		$this->assertSame([], $directory->organisations(staffUid: 'noor'));
		$this->assertSame([], $directory->environments(clientOrganisationId: HandoverFixture::CLIENT));
		$this->assertNull($directory->administrator(clientOrganisationId: HandoverFixture::CLIENT, subjectRef: HandoverFixture::FATIMA));
	}

	/**
	 * A throwing listener is logged and read as empty.
	 *
	 * @return void
	 */
	public function testThrowingListenerIsEmpty(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('ClientOrganisationsRequestedEvent'));
		$directory = $this->directory(answer: static function (): void {
			throw new RuntimeException('pipelinq broke');
		}, logger: $logger);

		$this->assertSame([], $directory->organisations(staffUid: 'noor'));
	}

	/**
	 * A malformed row is left out and logged by event name.
	 *
	 * @return void
	 */
	public function testMalformedRowIsLeftOut(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->atLeastOnce())->method('warning')->with($this->stringContains('malformed'));
		$directory = $this->directory(answer: $this->zuiddrecht(), logger: $logger);

		$this->assertSame([['id' => HandoverFixture::CLIENT, 'name' => 'Gemeente Zuiddrecht']], $directory->organisations(staffUid: 'noor'));
	}

	/**
	 * Administrators only; Bram reads and is no recipient.
	 *
	 * @return void
	 */
	public function testAdministrators(): void {
		$directory = $this->directory(answer: $this->zuiddrecht());
		$this->assertSame([HandoverFixture::FATIMA, HandoverFixture::JORIS], array_keys($directory->administrators(clientOrganisationId: HandoverFixture::CLIENT)));
		$this->assertSame('Fatima el Idrissi', $directory->administrator(clientOrganisationId: HandoverFixture::CLIENT, subjectRef: HandoverFixture::FATIMA)['name']);
		$this->assertNull($directory->administrator(clientOrganisationId: HandoverFixture::CLIENT, subjectRef: HandoverFixture::BRAM));
		$this->assertNull($directory->administrator(clientOrganisationId: HandoverFixture::OTHER_CLIENT, subjectRef: HandoverFixture::FATIMA));
		$this->assertNull($directory->administrator(clientOrganisationId: HandoverFixture::CLIENT, subjectRef: 'unknown'));
	}

	/**
	 * Environments come from the answer and cannot be typed.
	 *
	 * @return void
	 */
	public function testEnvironmentMustBeAnswered(): void {
		$directory = $this->directory(answer: $this->zuiddrecht());
		$this->assertSame('zuiddrecht.conduction.cloud', $directory->environment(clientOrganisationId: HandoverFixture::CLIENT, environmentRef: 'zuiddrecht.conduction.cloud')['label']);
		$this->assertNull($directory->environment(clientOrganisationId: HandoverFixture::CLIENT, environmentRef: 'typed.example'));
	}

	/**
	 * The events count refused rows and report whether anyone answered.
	 *
	 * @return void
	 */
	public function testEventShape(): void {
		$event = new ClientContactsRequestedEvent(clientOrganisationId: 'c', subjectRefs: ['s']);
		$this->assertFalse($event->isAnswered());
		$event->answer([['subjectRef' => 's', 'name' => 'S', 'role' => 'beheer', 'isAdministrator' => true, 'lastActive' => 'vandaag'], 'not a row']);
		$this->assertTrue($event->isAnswered());
		$this->assertSame(1, $event->getRefusedCount());
		$this->assertSame('vandaag', $event->getRows()[0]['lastActive']);
	}
}
