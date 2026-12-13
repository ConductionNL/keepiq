<?php

/**
 * Keepiq ClientEnvironmentsRequestedEvent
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
 * Which environments does this client organisation have? Answered by stackiq
 * (its installations) with rows `{ref, label}`. Without an answer keepiq
 * offers no environment (design D3, fail closed).
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-the-environments-of-a-client-organisation-from-stackiq-req-cos-002
 */
class ClientEnvironmentsRequestedEvent extends ClientDirectoryRequestedEvent {
	/**
	 * Constructor.
	 *
	 * @param string $clientId The pipelinq client uuid
	 */
	public function __construct(
		private string $clientId,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The client organisation asked about.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-the-environments-of-a-client-organisation-from-stackiq-req-cos-002
	 */
	public function getClientId(): string {
		return $this->clientId;
	}//end getClientId()

	/**
	 * Add one environment.
	 *
	 * @param string $ref   The installation reference
	 * @param string $label The label shown to staff
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When ref or label is blank
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-the-environments-of-a-client-organisation-from-stackiq-req-cos-002
	 */
	public function addEnvironment(string $ref, string $label): void {
		$this->accept(row: ['ref' => $ref, 'label' => $label]);
	}//end addEnvironment()

	/**
	 * Check one offered row.
	 *
	 * @param array<array-key, mixed> $row The row
	 *
	 * @return array{ref: string, label: string}
	 *
	 * @throws InvalidArgumentException When the row is malformed
	 */
	protected function normalise(array $row): array {
		return ['ref' => self::requiredString(row: $row, field: 'ref'), 'label' => self::requiredString(row: $row, field: 'label')];
	}//end normalise()
}//end class
