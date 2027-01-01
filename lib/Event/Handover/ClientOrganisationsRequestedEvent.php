<?php

/**
 * Keepiq ClientOrganisationsRequestedEvent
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
 * Which client organisations may this staff member hand over to? Answered by
 * the app that owns the client list (pipelinq) with rows `{id, name}`; `id`
 * is the OpenRegister uuid of the pipelinq `client` object.
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
 */
class ClientOrganisationsRequestedEvent extends ClientDirectoryRequestedEvent {
	/**
	 * Constructor.
	 *
	 * @param string $staffUid The Nextcloud uid of the staff member
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private string $staffUid,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The staff member asked for.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
	 */
	public function getStaffUid(): string {
		return $this->staffUid;
	}//end getStaffUid()

	/**
	 * A client row needs a non-empty id and name.
	 *
	 * @param array<mixed> $row The row as answered
	 *
	 * @return array<string, mixed>|null
	 */
	protected function acceptRow(array $row): ?array {
		$id   = $this->text(row: $row, key: 'id');
		$name = $this->text(row: $row, key: 'name');
		if ($id === null || $name === null) {
			return null;
		}

		return ['id' => $id, 'name' => $name];
	}//end acceptRow()
}//end class
