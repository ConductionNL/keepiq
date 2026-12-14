<?php

/**
 * Keepiq ClientDirectory
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Handover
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

namespace OCA\Keepiq\Service\Handover;

use OCA\Keepiq\Event\Handover\ClientContactsRequestedEvent;
use OCA\Keepiq\Event\Handover\ClientDirectoryRequestedEvent;
use OCA\Keepiq\Event\Handover\ClientEnvironmentsRequestedEvent;
use OCA\Keepiq\Event\Handover\ClientOrganisationsRequestedEvent;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Throwable;

/**
 * keepiq asks, it does not copy (client-organisation-scope D1). The client
 * organisations, their environments and their contacts come from the apps
 * that own them, through typed in-process events. No listener, a throwing
 * listener or a malformed row reads as nothing: no client, no environment,
 * no recipient and no reveal (D5).
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-without-an-answer-there-is-no-client-scope-req-cos-005
 */
class ClientDirectory {
	/**
	 * Constructor.
	 *
	 * @param IEventDispatcher $dispatcher The event dispatcher
	 * @param LoggerInterface  $logger     The logger
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private IEventDispatcher $dispatcher,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The client organisations a staff member may hand over to.
	 *
	 * @param string $staffUid The staff uid
	 *
	 * @return array<int, array{id: string, name: string}>
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
	 */
	public function organisations(string $staffUid): array {
		return $this->ask(event: new ClientOrganisationsRequestedEvent(staffUid: $staffUid));
	}//end organisations()

	/**
	 * One client organisation a staff member may hand over to, or null.
	 *
	 * @param string $staffUid             The staff uid
	 * @param string $clientOrganisationId The client uuid
	 *
	 * @return array{id: string, name: string}|null
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
	 */
	public function organisation(string $staffUid, string $clientOrganisationId): ?array {
		return $this->pick(rows: $this->organisations(staffUid: $staffUid), key: 'id', value: $clientOrganisationId);
	}//end organisation()

	/**
	 * The environments of a client organisation.
	 *
	 * @param string $clientOrganisationId The client uuid
	 *
	 * @return array<int, array{ref: string, label: string}>
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-the-environments-of-a-client-organisation-from-stackiq-req-cos-002
	 */
	public function environments(string $clientOrganisationId): array {
		return $this->ask(event: new ClientEnvironmentsRequestedEvent(clientOrganisationId: $clientOrganisationId));
	}//end environments()

	/**
	 * One environment of a client organisation, or null. Staff cannot type one.
	 *
	 * @param string $clientOrganisationId The client uuid
	 * @param string $environmentRef       The environment ref
	 *
	 * @return array{ref: string, label: string}|null
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-without-an-environment-from-stackiq-no-handover-is-sent-req-cos-002b
	 */
	public function environment(string $clientOrganisationId, string $environmentRef): ?array {
		return $this->pick(rows: $this->environments(clientOrganisationId: $clientOrganisationId), key: 'ref', value: $environmentRef);
	}//end environment()

	/**
	 * The contacts of a client organisation with their portal role.
	 *
	 * @param string             $clientOrganisationId The client uuid
	 * @param array<int, string> $subjectRefs          Limit to these subjects, or [] for all
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
	 */
	public function contacts(string $clientOrganisationId, array $subjectRefs = []): array {
		return $this->ask(event: new ClientContactsRequestedEvent(clientOrganisationId: $clientOrganisationId, subjectRefs: $subjectRefs));
	}//end contacts()

	/**
	 * The administrators of a client organisation, keyed by subject ref.
	 *
	 * @param string             $clientOrganisationId The client uuid
	 * @param array<int, string> $subjectRefs          Limit to these subjects, or [] for all
	 *
	 * @return array<string, array<string, mixed>>
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
	 */
	public function administrators(string $clientOrganisationId, array $subjectRefs = []): array {
		$admins = [];
		foreach ($this->contacts(clientOrganisationId: $clientOrganisationId, subjectRefs: $subjectRefs) as $contact) {
			if ($contact['isAdministrator'] === true) {
				$admins[$contact['subjectRef']] = $contact;
			}
		}

		return $admins;
	}//end administrators()

	/**
	 * The contact when the subject is an administrator of the client right
	 * now, or null. Asked again at every reveal, confirm and rotation request.
	 *
	 * @param string $clientOrganisationId The client uuid
	 * @param string $subjectRef           The portal subject ref
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-the-recipient-s-role-is-checked-again-at-every-use-req-cos-004
	 */
	public function administrator(string $clientOrganisationId, string $subjectRef): ?array {
		if ($clientOrganisationId === '' || $subjectRef === '') {
			return null;
		}

		$admins = $this->administrators(clientOrganisationId: $clientOrganisationId, subjectRefs: [$subjectRef]);
		return ($admins[$subjectRef] ?? null);
	}//end administrator()

	/**
	 * Dispatch a question and return its accepted rows, or [] on any failure.
	 *
	 * @param ClientDirectoryRequestedEvent $event The question
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function ask(ClientDirectoryRequestedEvent $event): array {
		$name = (new ReflectionClass($event))->getShortName();
		try {
			$this->dispatcher->dispatchTyped($event);
		} catch (Throwable $exception) {
			$this->logger->warning('Keepiq: ' . $name . ' failed in a listener; no client scope', ['app' => 'keepiq', 'exception' => $exception]);
			return [];
		}

		if ($event->getRefusedCount() > 0) {
			$this->logger->warning('Keepiq: ' . $name . ' answer held ' . $event->getRefusedCount() . ' malformed row(s), left out', ['app' => 'keepiq']);
		}

		if ($event->isAnswered() === false) {
			$this->logger->info('Keepiq: nobody answered ' . $name . '; no client scope', ['app' => 'keepiq']);
		}

		return $event->getRows();
	}//end ask()

	/**
	 * The row whose key equals a value, or null.
	 *
	 * @param array<int, array<string, mixed>> $rows  The rows
	 * @param string                           $key   The key
	 * @param string                           $value The value
	 *
	 * @return array<string, mixed>|null
	 */
	private function pick(array $rows, string $key, string $value): ?array {
		if ($value === '') {
			return null;
		}

		foreach ($rows as $row) {
			if (($row[$key] ?? null) === $value) {
				return $row;
			}
		}

		return null;
	}//end pick()
}//end class
