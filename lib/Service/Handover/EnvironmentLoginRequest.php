<?php

/**
 * Keepiq EnvironmentLoginRequest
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

use DateTime;
use OCA\Keepiq\Db\SecretRequest;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\RequestedFields;
use OCA\Keepiq\Service\SecretRequestService;

/**
 * The deposit of a named client admin's login: a secret request for one
 * environment of one client, asking for username, password and url, whose
 * placeholder is filed in that client's customer-service team folder. The
 * platform fills it once, encrypted under the requester's certificate; the
 * existing secret-request rules (write once, expiry, revoke) apply unchanged.
 *
 * @spec openspec/changes/client-admin-handover/specs/client-admin-handover/spec.md#requirement-the-login-arrives-by-a-filled-secret-request-never-in-plaintext-req-elh-003
 * @spec openspec/changes/client-admin-handover/specs/client-admin-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
 */
class EnvironmentLoginRequest {
	/**
	 * The requested fields: the Login type's username (`login`), password (`key`) and `url`.
	 *
	 * @var array<int, string>
	 */
	public const FIELDS = ['login', 'key', 'url'];

	/**
	 * Constructor.
	 *
	 * @param ClientDirectory      $directory  The client organisations and environments
	 * @param HandoverPermission   $permission Who may hand over
	 * @param DepositFolders       $folders    The deposit folders
	 * @param SecretRequestService $requests   The secret requests
	 *
	 * @return void
	 */
	public function __construct(
		private ClientDirectory $directory,
		private HandoverPermission $permission,
		private DepositFolders $folders,
		private SecretRequestService $requests,
	) {
	}//end __construct()

	/**
	 * Create the request for one environment's client admin login.
	 *
	 * @param string        $staffUid             The customer-service member asking
	 * @param string        $clientOrganisationId The client uuid
	 * @param string        $environmentRef       The environment ref stackiq answered
	 * @param DateTime|null $expiresAt            Optional expiry of the fill link
	 *
	 * @return SecretRequest
	 *
	 * @throws HandoverException 403 for non-staff or a client out of reach, 422 for an
	 *                           unknown environment, 409 when the client has no folder
	 *
	 * @spec openspec/changes/client-admin-handover/specs/client-admin-handover/spec.md#requirement-the-login-arrives-by-a-filled-secret-request-never-in-plaintext-req-elh-003
	 */
	public function create(string $staffUid, string $clientOrganisationId, string $environmentRef, ?DateTime $expiresAt = null): SecretRequest {
		if ($this->permission->isHandoverStaff(uid: $staffUid) === false) {
			throw new HandoverException(message: 'Only customer service can request an environment login', status: 403, check: 'staff');
		}

		if ($this->directory->organisation(staffUid: $staffUid, clientOrganisationId: $clientOrganisationId) === null) {
			throw new HandoverException(message: 'Unknown client organisation', status: 403, check: 'client');
		}

		$environment = $this->directory->environment(clientOrganisationId: $clientOrganisationId, environmentRef: $environmentRef);
		if ($environment === null) {
			throw new HandoverException(message: 'Unknown environment for this client', status: 422, check: 'environment');
		}

		// REQ-ELH-004: never a personal vault, so no folder means no request.
		$folderId = $this->folders->folder(clientOrganisationId: $clientOrganisationId);
		if ($folderId === null) {
			throw new HandoverException(message: 'This client has no customer-service folder for deposits', status: 409, check: 'deposit_folder');
		}

		return $this->requests->createForUserVault(
			userId: $staffUid,
			requestedFields: new RequestedFields(names: self::FIELDS),
			placeholder: [
				'name' => 'Administrator login ' . $environment['ref'],
				'folderId' => $folderId,
				'typeId' => null,
			],
			expiresAt: $expiresAt
		);
	}//end create()
}//end class
