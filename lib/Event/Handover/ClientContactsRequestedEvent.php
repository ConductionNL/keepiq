<?php

/**
 * Keepiq ClientContactsRequestedEvent
 *
 * @category Event
 * @package  OCA\Keepiq\Event\Handover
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

namespace OCA\Keepiq\Event\Handover;

/**
 * Which contacts of this client organisation have which portal role?
 * Answered by portaliq with rows
 * `{subjectRef, name, role, isAdministrator, lastActive?}`. When subject refs
 * are given the answer may be limited to those subjects.
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
 */
class ClientContactsRequestedEvent extends ClientDirectoryRequestedEvent {
	/**
	 * Constructor.
	 *
	 * @param string             $clientOrganisationId The pipelinq client uuid
	 * @param array<int, string> $subjectRefs          Limit the answer to these portal subjects, or [] for all
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private string $clientOrganisationId,
		private array $subjectRefs = [],
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The client organisation asked for.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
	 */
	public function getClientOrganisationId(): string {
		return $this->clientOrganisationId;
	}//end getClientOrganisationId()

	/**
	 * The portal subjects asked for, or [] for every contact.
	 *
	 * @return array<int, string>
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-the-recipient-s-role-is-checked-again-at-every-use-req-cos-004
	 */
	public function getSubjectRefs(): array {
		return $this->subjectRefs;
	}//end getSubjectRefs()

	/**
	 * A contact row needs a subject ref, a name, a role and a strict boolean
	 * administrator flag; lastActive is optional text.
	 *
	 * @param array<mixed> $row The row as answered
	 *
	 * @return array<string, mixed>|null
	 */
	protected function acceptRow(array $row): array|null {
		$subjectRef = $this->text(row: $row, key: 'subjectRef');
		$name       = $this->text(row: $row, key: 'name');
		$role       = $this->text(row: $row, key: 'role');
		$isAdmin    = ($row['isAdministrator'] ?? null);
		if ($subjectRef === null || $name === null || $role === null || is_bool($isAdmin) === false) {
			return null;
		}

		return [
			'subjectRef' => $subjectRef,
			'name' => $name,
			'role' => $role,
			'isAdministrator' => $isAdmin,
			'lastActive' => $this->text(row: $row, key: 'lastActive'),
		];
	}//end acceptRow()
}//end class
