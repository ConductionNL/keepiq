<?php

/**
 * Keepiq ClientDirectory
 *
 * @category Service
 * @package  OCA\Keepiq\Service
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

namespace OCA\Keepiq\Service;

use OCA\Keepiq\Event\ClientContactsRequestedEvent;
use OCA\Keepiq\Event\ClientDirectoryRequestedEvent;
use OCA\Keepiq\Event\ClientEnvironmentsRequestedEvent;
use OCA\Keepiq\Event\ClientOrganisationsRequestedEvent;
use OCA\Keepiq\Exception\NotFoundException;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Throwable;

/**
 * Asks the apps that own clients, environments and contacts (pipelinq, stackiq,
 * portaliq) through in-process events, and keeps nothing (design D1). Fails
 * closed: no listener, a throwing listener or only malformed rows all read as
 * an empty list, with a warning naming the event (design D5), so the rest of
 * keepiq keeps working without those apps.
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-without-an-answer-there-is-no-client-scope-req-cos-005
 */
class ClientDirectory {
	/**
	 * Constructor.
	 *
	 * @param IEventDispatcher $dispatcher The event dispatcher
	 * @param LoggerInterface  $logger     The logger
	 */
	public function __construct(
		private IEventDispatcher $dispatcher,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The client organisations a staff member may hand over to.
	 *
	 * @param string $staffUid The staff member
	 *
	 * @return list<array{id: string, name: string}>
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
	 */
	public function organisationsFor(string $staffUid): array {
		/*
		 * @var list<array{id: string, name: string}>
		 */
		return $this->ask(event: new ClientOrganisationsRequestedEvent(staffUid: $staffUid));
	}//end organisationsFor()

	/**
	 * The environments of one client organisation.
	 *
	 * @param string $clientId The pipelinq client uuid
	 *
	 * @return list<array{ref: string, label: string}>
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-the-environments-of-a-client-organisation-from-stackiq-req-cos-002
	 */
	public function environmentsFor(string $clientId): array {
		/*
		 * @var list<array{ref: string, label: string}>
		 */
		return $this->ask(event: new ClientEnvironmentsRequestedEvent(clientId: $clientId));
	}//end environmentsFor()

	/**
	 * The contacts of one client organisation with their portal role.
	 *
	 * @param string            $clientId    The pipelinq client uuid
	 * @param list<string>|null $subjectRefs Only these portal subjects, or null for all
	 *
	 * @return list<array{subjectRef: string, name: string, role: string, isAdministrator: bool, lastActive: string|null}>
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
	 */
	public function contactsFor(string $clientId, ?array $subjectRefs = null): array {
		/*
		 * @var list<array{subjectRef: string, name: string, role: string, isAdministrator: bool, lastActive: string|null}>
		 */
		return $this->ask(event: new ClientContactsRequestedEvent(clientId: $clientId, subjectRefs: $subjectRefs));
	}//end contactsFor()

	/**
	 * Refuse, as for an unknown item, unless the subject is an administrator of
	 * the client organisation right now. Asked again at every use (design D4).
	 *
	 * @param string $clientId   The handover's client organisation
	 * @param string $subjectRef The acting portal subject
	 *
	 * @return void
	 *
	 * @throws NotFoundException When the subject is not (or no longer) an administrator of that client
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-the-recipients-role-is-checked-again-at-every-use-req-cos-004
	 */
	public function assertAdministrator(string $clientId, string $subjectRef): void {
		if ($clientId !== '' && $subjectRef !== '') {
			foreach ($this->contactsFor(clientId: $clientId, subjectRefs: [$subjectRef]) as $contact) {
				if ($contact['subjectRef'] === $subjectRef && $contact['isAdministrator'] === true) {
					return;
				}
			}
		}

		throw new NotFoundException(message: 'Not found');
	}//end assertAdministrator()

	/**
	 * Dispatch one question and read its accepted rows, failing closed.
	 *
	 * @param ClientDirectoryRequestedEvent $event The question
	 *
	 * @return list<array<string, mixed>>
	 */
	private function ask(ClientDirectoryRequestedEvent $event): array {
		$name = (new ReflectionClass(objectOrClass: $event))->getShortName();
		try {
			$this->dispatcher->dispatchTyped($event);
		} catch (Throwable $e) {
			$this->logger->warning(
				'keepiq: a listener of {event} failed; treating the answer as empty',
				['event' => $name, 'exception' => $e]
			);
			return [];
		}

		if ($event->getRefusedCount() > 0) {
			$this->logger->warning(
				'keepiq: {count} malformed row(s) in the answer to {event} left out',
				['event' => $name, 'count' => $event->getRefusedCount()]
			);
		}

		return $event->getRows();
	}//end ask()
}//end class
