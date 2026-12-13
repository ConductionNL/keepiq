<?php

/**
 * Keepiq ClientEnvironmentsRequestedEvent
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
 * Which environments does this client organisation have? Answered by stackiq
 * from its installations with rows `{ref, label}`.
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-the-environments-of-a-client-organisation-from-stackiq-req-cos-002
 */
class ClientEnvironmentsRequestedEvent extends ClientDirectoryRequestedEvent {
	/**
	 * Constructor.
	 *
	 * @param string $clientOrganisationId The pipelinq client uuid
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private string $clientOrganisationId,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The client organisation asked for.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-the-environments-of-a-client-organisation-from-stackiq-req-cos-002
	 */
	public function getClientOrganisationId(): string {
		return $this->clientOrganisationId;
	}//end getClientOrganisationId()

	/**
	 * An environment row needs a non-empty ref and label.
	 *
	 * @param array<mixed> $row The row as answered
	 *
	 * @return array<string, mixed>|null
	 */
	protected function acceptRow(array $row): ?array {
		$ref   = $this->text(row: $row, key: 'ref');
		$label = $this->text(row: $row, key: 'label');
		if ($ref === null || $label === null) {
			return null;
		}

		return ['ref' => $ref, 'label' => $label];
	}//end acceptRow()
}//end class
