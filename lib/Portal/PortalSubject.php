<?php

/**
 * Keepiq PortalSubject
 *
 * @category Portal
 * @package  OCA\Keepiq\Portal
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

namespace OCA\Keepiq\Portal;

/**
 * A verified portal subject acting for a client organisation: who, for
 * which client (the `clientOrganisation` claim, never the body), with which
 * trust, and their name as portaliq answered it.
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-the-client-organisation-comes-only-from-the-verified-portal-claim-req-cos-004b
 */
final class PortalSubject {
	/**
	 * Constructor.
	 *
	 * @param string $subjectRef           The `sub` claim
	 * @param string $clientOrganisationId The `clientOrganisation` claim
	 * @param string $trust                The `trust` claim
	 * @param string $name                 The display name from the client directory
	 *
	 * @spec exclude Value object wiring only.
	 */
	public function __construct(
		public readonly string $subjectRef,
		public readonly string $clientOrganisationId,
		public readonly string $trust,
		public readonly string $name,
	) {
	}//end __construct()
}//end class
