<?php

/**
 * Keepiq HandoverCheck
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

use OCA\Keepiq\Exception\HandoverException;

/**
 * The server-side checks of a create request against the apps that own the
 * client data: the release gate, the staff permission per secret, the client
 * organisation, the environment, and recipients that are administrators of
 * that client right now. Nothing here trusts a label or role from the body.
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
 */
class HandoverCheck {
	/**
	 * Constructor.
	 *
	 * @param HandoverSettings   $settings   The handover settings
	 * @param HandoverPermission $permission Who may hand over
	 * @param ClientDirectory    $directory  The client directory
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverSettings $settings,
		private HandoverPermission $permission,
		private ClientDirectory $directory,
	) {
	}//end __construct()

	/**
	 * Check a draft and return the client, environment and recipients as the
	 * owning apps answered them.
	 *
	 * @param HandoverDraft $draft The draft
	 * @param string        $uid   The staff uid
	 *
	 * @return array{client: array<string, string>, environment: array<string, string>, recipients: array<int, array{subjectRef: string, name: string}>}
	 *
	 * @throws HandoverException 409 when handovers are off, 404 when a secret may not be handed over,
	 *                           422 on a client, environment or recipient the owning apps do not offer
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
	 */
	public function check(HandoverDraft $draft, string $uid): array {
		if ($this->settings->isEnabled() === false) {
			throw new HandoverException(message: 'Client handovers are switched off', status: 409, check: 'disabled');
		}

		$this->assertMayHandOverEveryItem(draft: $draft, uid: $uid);

		$client = $this->directory->organisation(staffUid: $uid, clientOrganisationId: $draft->clientOrganisationId);
		if ($client === null) {
			throw new HandoverException(message: 'This client organisation is not available', status: 422, check: 'client');
		}

		$environment = $this->directory->environment(clientOrganisationId: $client['id'], environmentRef: $draft->environmentRef);
		if ($environment === null) {
			throw new HandoverException(message: 'No such environment for this client', status: 422, check: 'environment');
		}

		return [
			'client' => $client,
			'environment' => $environment,
			'recipients' => $this->recipients(clientId: $client['id'], refs: $draft->recipients),
		];
	}//end check()

	/**
	 * Refuse a draft with an item the staff member may not hand over; the refusal does not say whether the secret exists.
	 *
	 * @param HandoverDraft $draft The draft
	 * @param string        $uid   The staff uid
	 *
	 * @return void
	 *
	 * @throws HandoverException 404 when a secret may not be handed over
	 */
	private function assertMayHandOverEveryItem(HandoverDraft $draft, string $uid): void {
		foreach ($draft->items as $item) {
			if ($this->permission->canHandOver(uid: $uid, secretId: (string)$item['secretId']) === false) {
				throw new HandoverException(message: 'Secret not found', status: 404, check: 'permission');
			}
		}
	}//end assertMayHandOverEveryItem()

	/**
	 * The recipients, each an administrator of the client now.
	 *
	 * @param string             $clientId The client uuid
	 * @param array<int, string> $refs     The requested subject refs
	 *
	 * @return array<int, array{subjectRef: string, name: string}>
	 *
	 * @throws HandoverException 422 when any is not an administrator
	 */
	private function recipients(string $clientId, array $refs): array {
		$admins     = $this->directory->administrators(clientOrganisationId: $clientId);
		$recipients = [];
		foreach ($refs as $ref) {
			if (isset($admins[$ref]) === false) {
				throw new HandoverException(message: 'Only contacts with the administrator role can receive', status: 422, check: 'recipients');
			}

			$recipients[] = ['subjectRef' => $ref, 'name' => (string)$admins[$ref]['name']];
		}

		return $recipients;
	}//end recipients()
}//end class
