<?php

/**
 * Keepiq ClientOrganisationsRequestedEvent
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
 * Which client organisations may this staff member hand over to? Answered by
 * pipelinq (its clients) with rows `{id, name}`; `id` is the OpenRegister uuid
 * of the pipelinq `client` object (design D7).
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
 */
class ClientOrganisationsRequestedEvent extends ClientDirectoryRequestedEvent {
	/**
	 * Constructor.
	 *
	 * @param string $staffUid The staff member asking
	 */
	public function __construct(
		private string $staffUid,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The staff member asking.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
	 */
	public function getStaffUid(): string {
		return $this->staffUid;
	}//end getStaffUid()

	/**
	 * Add one client organisation.
	 *
	 * @param string $id   The pipelinq client uuid
	 * @param string $name The client's name
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When id or name is blank
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
	 */
	public function addOrganisation(string $id, string $name): void {
		$this->accept(row: ['id' => $id, 'name' => $name]);
	}//end addOrganisation()

	/**
	 * Check one offered row.
	 *
	 * @param array<array-key, mixed> $row The row
	 *
	 * @return array{id: string, name: string}
	 *
	 * @throws InvalidArgumentException When the row is malformed
	 */
	protected function normalise(array $row): array {
		return ['id' => self::requiredString(row: $row, field: 'id'), 'name' => self::requiredString(row: $row, field: 'name')];
	}//end normalise()
}//end class
