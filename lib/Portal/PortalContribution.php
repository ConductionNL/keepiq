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
	 *
	 * @var array<string, array{
	 *   endpoint: string,
	 *   method: string,
	 *   fields: array<int, string>,
	 *   minTrust: string,
	 *   sensitive: bool,
	 *   rowField?: string,
	 *   fieldConfigs?: array<string, array<string, mixed>>,
	 *   optionsProviders?: array<string, array{type: string, options: list<array{value: string, label: string}>}>
	 * }>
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
			'minTrust' => 'substantial',
			'sensitive' => false,
		],
		'requestCredentialRotation' => [
			'endpoint' => '/apps/keepiq/api/portal/rotation-requests',
			'method' => 'POST',
			'fields' => ['itemId', 'reason', 'urgency', 'note', 'notify'],
			'rowField' => 'itemId',
			'minTrust' => 'substantial',
			'sensitive' => false,
			'fieldConfigs' => [
				'itemId' => [
					'optionsFrom' => [
						'app' => 'keepiq',
						'collection' => 'credentialHandovers',
						'value' => 'itemId',
						'label' => 'label',
					],
				],
			],
			'optionsProviders' => [
				'reason' => [
					'type' => 'static',
					'options' => [
						['value' => 'suspected_misuse', 'label' => 'Vermoeden van misbruik'],
						['value' => 'person_left', 'label' => 'Iemand is vertrokken'],
						['value' => 'lost', 'label' => 'Kwijt'],
						['value' => 'periodic', 'label' => 'Periodieke rotatie'],
						['value' => 'viewed_too_late', 'label' => 'Te laat bekeken of verlopen'],
						['value' => 'other', 'label' => 'Anders'],
					],
				],
				'urgency' => [
					'type' => 'static',
					'options' => [
						['value' => 'today', 'label' => 'Vandaag, een korte onderbreking is goed'],
						['value' => 'maintenance_window', 'label' => 'Bij de volgende update'],
					],
				],
			],
		],
		'rotateCredential' => [
			'endpoint' => '/apps/keepiq/api/portal/rotation-requests',
			'method' => 'POST',
			'fields' => ['itemId', 'reason', 'urgency', 'note', 'notify'],
			'minTrust' => 'substantial',
			'sensitive' => false,
			'fieldConfigs' => [
				'itemId' => [
					'label' => 'Which value',
					'required' => true,
					'optionsFrom' => [
						'app' => 'keepiq',
						'collection' => 'credentialHandovers',
						'value' => 'itemId',
						'label' => 'label',
					],
				],
			],
			'optionsProviders' => [
				'reason' => [
					'type' => 'static',
					'options' => [
						['value' => 'suspected_misuse', 'label' => 'Vermoeden van misbruik'],
						['value' => 'person_left', 'label' => 'Iemand is vertrokken'],
						['value' => 'lost', 'label' => 'Kwijt'],
						['value' => 'periodic', 'label' => 'Periodieke rotatie'],
						['value' => 'viewed_too_late', 'label' => 'Te laat bekeken of verlopen'],
						['value' => 'other', 'label' => 'Anders'],
					],
				],
				'urgency' => [
					'type' => 'static',
					'options' => [
						['value' => 'today', 'label' => 'Vandaag, een korte onderbreking is goed'],
						['value' => 'maintenance_window', 'label' => 'Bij de volgende update'],
					],
				],
			],
		],
	];
}//end class
