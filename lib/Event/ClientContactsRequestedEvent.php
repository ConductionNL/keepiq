<?php

/**
 * Keepiq ClientContactsRequestedEvent
 *
 * @category Event
 * @package  OCA\Keepiq\Event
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

namespace OCA\Keepiq\Event;

use InvalidArgumentException;

/**
 * Which contacts of this client organisation have which portal role? Answered
 * by portaliq with rows `{subjectRef, name, role, isAdministrator, lastActive?}`.
 * With subject refs given, only those subjects are asked about (the re-check at
 * every reveal, design D4).
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
 */
class ClientContactsRequestedEvent extends ClientDirectoryRequestedEvent {
	/**
	 * Constructor.
	 *
	 * @param string            $clientId    The pipelinq client uuid
	 * @param list<string>|null $subjectRefs Only these portal subjects, or null for all
	 */
	public function __construct(
		private string $clientId,
		private ?array $subjectRefs = null,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The client organisation asked about.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
	 */
	public function getClientId(): string {
		return $this->clientId;
	}//end getClientId()

	/**
	 * The portal subjects asked about, or null for every contact.
	 *
	 * @return list<string>|null
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
	 */
	public function getSubjectRefs(): ?array {
		return $this->subjectRefs;
	}//end getSubjectRefs()

	/**
	 * Add one contact.
	 *
	 * @param string      $subjectRef      The portal subject reference
	 * @param string      $name            The display name
	 * @param string      $role            The portal role label
	 * @param bool        $isAdministrator Whether the contact holds the client administrator role
	 * @param string|null $lastActive      Last activity (ISO 8601), when known
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a required field is blank
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
	 */
	public function addContact(string $subjectRef, string $name, string $role, bool $isAdministrator, ?string $lastActive = null): void {
		$this->accept(
			row: [
				'subjectRef'      => $subjectRef,
				'name'            => $name,
				'role'            => $role,
				'isAdministrator' => $isAdministrator,
				'lastActive'      => $lastActive,
			]
		);
	}//end addContact()

	/**
	 * Check one offered row. A contact asked about by ref must be one of those refs.
	 *
	 * @param array<array-key, mixed> $row The row
	 *
	 * @return array{subjectRef: string, name: string, role: string, isAdministrator: bool, lastActive: string|null}
	 *
	 * @throws InvalidArgumentException When the row is malformed
	 */
	protected function normalise(array $row): array {
		$subjectRef = self::requiredString(row: $row, field: 'subjectRef');
		if ($this->subjectRefs !== null && in_array($subjectRef, $this->subjectRefs, true) === false) {
			throw new InvalidArgumentException('Row for a subject that was not asked about');
		}

		if (is_bool($row['isAdministrator'] ?? null) === false) {
			throw new InvalidArgumentException('Row without a boolean isAdministrator');
		}

		$lastActive = $row['lastActive'] ?? null;
		if ($lastActive !== null && is_string($lastActive) === false) {
			throw new InvalidArgumentException('Row with a non-string lastActive');
		}

		return [
			'subjectRef'      => $subjectRef,
			'name'            => self::requiredString(row: $row, field: 'name'),
			'role'            => self::requiredString(row: $row, field: 'role'),
			'isAdministrator' => $row['isAdministrator'],
			'lastActive'      => $lastActive,
		];
	}//end normalise()
}//end class
