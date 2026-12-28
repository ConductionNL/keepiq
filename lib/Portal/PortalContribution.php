<?php

/**
 * Keepiq portal contribution
 *
 * The endpoint actions keepiq offers the client portal, exactly as
 * portaliq-contract.md §1 lists them: endpoint actions only, no OpenRegister
 * collection, because handover data is stored nowhere but keepiq's own
 * tables. portaliq's provider interface is not a dependency of keepiq
 * (ADR-006), so this is the declaration a provider adapter hands over.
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
 * The declared portal actions of client handovers.
 *
 * @spec openspec/changes/portal-handover/specs/integration-boundary/spec.md#requirement-handover-status-reaches-the-client-portal-live-from-keepiq
 */
final class PortalContribution {
	/**
	 * The audience of every action.
	 */
	public const AUDIENCE = 'client';

	/**
	 * The scope claim every action declares (client-organisation-scope D7).
	 */
	public const SCOPE_CLAIM = 'clientOrganisation';

	/**
	 * Action id => endpoint, method, whitelisted fields, minimum trust, sensitive.
	 * keepiq may require trust high for reveal, confirm and rotation
	 * (handover_min_trust); it never accepts less than substantial. The four
	 * per-item actions (reveal, log, confirm, rotation) also name `rowField`: the field of the list row whose
	 * value the portal forwards as the item id, so keepiq proves the row itself.
	 * Reveal, confirm and rotation also name `rowWhen`: the row offers the button only when the list
	 * says it may (`canReveal`, `canConfirm`, `canRequestRotation`), so an item
	 * someone else already revealed shows no reveal. keepiq still refuses the
	 * action on a row that does not allow it.
	 *
	 * @var array<string, array{endpoint: string, method: string, fields: array<int, string>, minTrust: string, sensitive: bool,
	 *     rowField?: string, rowWhen?: array{field: string, in: list<bool>}}>
	 */
	public const ACTIONS = [
		'listCredentialHandovers' => [
			'endpoint' => '/apps/keepiq/api/portal/handovers',
			'method' => 'POST',
			'fields' => ['environmentRef'],
			'minTrust' => 'low',
			'sensitive' => false,
		],
		'revealCredential' => [
			'endpoint' => '/apps/keepiq/api/portal/handovers/reveal',
			'method' => 'POST',
			'fields' => ['itemId'],
			'rowField' => 'itemId',
			'rowWhen' => ['field' => 'canReveal', 'in' => [true]],
			'minTrust' => 'substantial',
			'sensitive' => true,
		],
		'credentialLog' => [
			'endpoint' => '/apps/keepiq/api/portal/handovers/log',
			'method' => 'POST',
			'fields' => ['itemId'],
			'rowField' => 'itemId',
			'minTrust' => 'low',
			'sensitive' => false,
		],
		'confirmCredential' => [
			'endpoint' => '/apps/keepiq/api/portal/handovers/confirm',
			'method' => 'POST',
			'fields' => ['itemId', 'statement'],
			'rowField' => 'itemId',
			'rowWhen' => ['field' => 'canConfirm', 'in' => [true]],
			'minTrust' => 'substantial',
			'sensitive' => false,
		],
		'requestCredentialRotation' => [
			'endpoint' => '/apps/keepiq/api/portal/rotation-requests',
			'method' => 'POST',
			'fields' => ['itemId', 'reason', 'urgency', 'note', 'notify'],
			'rowField' => 'itemId',
			'rowWhen' => ['field' => 'canRequestRotation', 'in' => [true]],
			'minTrust' => 'substantial',
			'sensitive' => false,
		],
	];
}//end class
