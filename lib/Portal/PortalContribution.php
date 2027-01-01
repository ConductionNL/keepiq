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
	 * Where a rotation form takes the value to rotate from: the client's own handovers.
	 *
	 * @var array<string, string>
	 */
	public const HANDOVER_ITEMS = [
		'app' => 'keepiq',
		'collection' => 'credentialHandovers',
		'value' => 'itemId',
		'label' => 'label',
	];

	/**
	 * The questions of the rotation form: the same whether it opens from a row or from the page.
	 * The note's `help` is the line the portal shows under it (REQ-CRR-002): never a secret in the note.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public const ROTATION_FIELD_CONFIGS = [
		'reason' => ['label' => 'Why do you want a new value?', 'required' => true],
		'urgency' => ['label' => 'How fast', 'required' => true],
		'note' => ['label' => 'Explanation', 'help' => 'Never name a password or key here.'],
	];

	/**
	 * The reasons and urgencies a rotation request accepts, as the form's options.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public const ROTATION_OPTIONS = [
		'reason' => [
			'type' => 'static',
			'options' => [
				['value' => 'suspected_misuse', 'label' => 'Suspected misuse'],
				['value' => 'person_left', 'label' => 'Someone with access left'],
				['value' => 'lost', 'label' => 'Lost or in doubt'],
				['value' => 'periodic', 'label' => 'Periodic rotation'],
				['value' => 'viewed_too_late', 'label' => 'Viewed too late'],
				['value' => 'other', 'label' => 'Something else'],
			],
		],
		'urgency' => [
			'type' => 'static',
			'options' => [
				['value' => 'today', 'label' => 'Today'],
				['value' => 'maintenance_window', 'label' => 'In the next maintenance window'],
			],
		],
	];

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
	 * @var array<string, array{
	 *   endpoint: string,
	 *   method: string,
	 *   fields: array<int, string>,
	 *   minTrust: string,
	 *   sensitive: bool,
	 *   rowField?: string,
	 *   rowWhen?: array{field: string, in: list<bool>},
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
			'fieldConfigs' => [
				'itemId' => ['optionsFrom' => self::HANDOVER_ITEMS],
			] + self::ROTATION_FIELD_CONFIGS,
			'optionsProviders' => self::ROTATION_OPTIONS,
		],
		'rotateCredential' => [
			'endpoint' => '/apps/keepiq/api/portal/rotation-requests',
			'method' => 'POST',
			'fields' => ['itemId', 'reason', 'urgency', 'note', 'notify'],
			'minTrust' => 'substantial',
			'sensitive' => false,
			'fieldConfigs' => [
				'itemId' => ['label' => 'Which value', 'required' => true, 'optionsFrom' => self::HANDOVER_ITEMS],
			] + self::ROTATION_FIELD_CONFIGS,
			'optionsProviders' => self::ROTATION_OPTIONS,
		],
	];
}//end class
