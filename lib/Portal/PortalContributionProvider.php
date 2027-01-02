<?php

/**
 * Keepiq portal contribution provider
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The client portal finds this class by its conventional name
 * (`OCA\{Namespace}\Portal\PortalContributionProvider`) and calls it through
 * method_exists(), so it stays plain: no portal imports, no `implements`
 * clause, no constructor dependencies (ADR-006). Without the portal app it is
 * inert.
 *
 * It hands over the endpoint actions of PortalContribution and one collection,
 * `credentialHandovers`, read through the `listCredentialHandovers` action
 * (portaliq-contract.md §1, "a collection read through an endpoint action"),
 * plus the page that lists it. Handover data stays in keepiq's own tables.
 *
 * @category Portal
 * @package  OCA\Keepiq\Portal
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Portal;

use OCA\Keepiq\Service\Handover\HandoverStatus;
use OCP\IL10N;

/**
 * Keepiq's contribution to the client portal.
 *
 * @spec openspec/changes/portal-handover/specs/integration-boundary/spec.md#requirement-handover-status-reaches-the-client-portal-live-from-keepiq
 */
class PortalContributionProvider {
	/**
	 * The collection and page id of the client's handovers.
	 */
	public const COLLECTION = 'credentialHandovers';

	/**
	 * The action that answers the collection's rows.
	 */
	public const LIST_ACTION = 'listCredentialHandovers';

	/**
	 * Seconds a revealed value stays on screen (portaliq-contract.md §2).
	 */
	public const HIDE_AFTER_SECONDS = 60;

	/**
	 * The status of an item that waits for the client: the menu entry counts these (portaliq-contract.md section 2.4).
	 */
	public const WAITING_STATUS = 'sent';

	/**
	 * The row field that is a handover row's id: rows carry `itemId`, never `id`.
	 */
	public const ID_FIELD = 'itemId';

	/**
	 * The actions after whose success the portal opens the row's own page
	 * (boards PtCredentialDone: confirming shows the done step).
	 */
	public const THEN_OPEN_RECORD = ['confirmCredential'];

	/**
	 * Constructor.
	 *
	 * @param IL10N $l10n Keepiq's translator; portaliq sets the portal's language before it asks for the contribution.
	 */
	public function __construct(
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * The portal account claim whose value the portal signs into every
	 * forward's assertion as `clientOrganisation` (the app prefix is dropped);
	 * PortalRequestGate refuses a forward without it.
	 */
	public const SCOPE_CLAIM = 'pipelinq.' . PortalContribution::SCOPE_CLAIM;

	/**
	 * The audiences keepiq contributes to.
	 *
	 * @return list<string> The audience identifiers.
	 *
	 * @spec openspec/changes/portal-handover/specs/integration-boundary/spec.md#requirement-handover-status-reaches-the-client-portal-live-from-keepiq
	 */
	public function getAudiences(): array {
		return [PortalContribution::AUDIENCE];
	}//end getAudiences()

	/**
	 * The primary audience (contract v1 fallback).
	 *
	 * @return string The audience identifier.
	 *
	 * @spec openspec/changes/portal-handover/specs/integration-boundary/spec.md#requirement-handover-status-reaches-the-client-portal-live-from-keepiq
	 */
	public function getAudience(): string {
		return PortalContribution::AUDIENCE;
	}//end getAudience()

	/**
	 * The manifest for one resolved subject, or null for any other audience.
	 *
	 * @param array<string, mixed> $subject The resolved portal subject.
	 *
	 * @return array<string, mixed>|null The manifest.
	 *
	 * @spec openspec/changes/portal-handover/specs/integration-boundary/spec.md#requirement-handover-status-reaches-the-client-portal-live-from-keepiq
	 */
	public function getContribution(array $subject): ?array {
		if (($subject['audience'] ?? '') !== PortalContribution::AUDIENCE) {
			return null;
		}

		return [
			'label'         => 'Keepiq',
			'collections'   => [$this->collection()],
			'actions'       => self::actions(),
			'pages'         => [$this->page()],
			'notifications' => [],
		];
	}//end getContribution()

	/**
	 * The handover page: a line that the environment's administrator account is the client's, the collection,
	 * a menu count of the items that wait (portaliq-contract.md section 2.4), and the collection as its record,
	 * so one handover opens on its own page.
	 *
	 * @return array<string, mixed> The page.
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#scenario-the-client-reads-that-the-admin-account-is-theirs-commongroundptcredentials
	 */
	private function page(): array {
		$badge = ['collection' => self::COLLECTION, 'where' => ['status' => [self::WAITING_STATUS]]];

		return [
			'id'     => self::COLLECTION,
			'label'  => $this->l10n->t('Credential handovers'),
			'blocks' => $this->pageBlocks(),
			'badge'  => $badge,
			'record' => ['collection' => self::COLLECTION],
		];
	}//end page()

	/**
	 * The handover page's blocks: the administrator-account line, the collection and the rotate action.
	 *
	 * @return array<int, array<string, mixed>> The blocks, in page order.
	 */
	private function pageBlocks(): array {
		$adminAccount = $this->l10n->t('The administrator account of your environment is yours. We never had its password.');

		return [
			['type' => 'richText', 'markdown' => $adminAccount],
			$this->collectionBlock(),
			['type' => 'action', 'action' => 'rotateCredential'],
		];
	}//end pageBlocks()

	/**
	 * The page's collection block: one row per item, titled by its label. An item someone revealed
	 * reads "Viewed, not yet confirmed" with who revealed it and when, to the minute (`:time`, portaliq
	 * row-sub-line-time), so a second recipient sees it was opened (conduction/PtCredentials). Every other item reads its type, who sent it and when it
	 * expires, which the rows display would otherwise drop with the columns.
	 *
	 * @return array<string, mixed> The block.
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#scenario-joris-opens-it-after-fatima-conductionptcredentials
	 */
	private function collectionBlock(): array {
		return [
			'type'              => 'collection',
			'collection'        => self::COLLECTION,
			'display'           => 'rows',
			'titleTemplate'     => '{label}',
			'statusField'       => 'status',
			'statusLabels'      => [HandoverStatus::SHOWN => $this->l10n->t('Viewed, not yet confirmed')],
			'subtitleTemplate'  => '{type} · '.$this->l10n->t('From').' {sentByName} · '.$this->l10n->t('Expires').' {expiresAt}',
			'subtitleTemplates' => [HandoverStatus::SHOWN => '{revealedByName} · {revealedAt:time}'],
		];
	}//end collectionBlock()

	/**
	 * The handover collection: read through the list action, with the actions each row offers.
	 *
	 * @return array<string, mixed> The collection.
	 */
	private function collection(): array {
		return [
			'id'         => self::COLLECTION,
			'label'      => $this->l10n->t('Credential handovers'),
			'source'     => ['action' => self::LIST_ACTION, 'idField' => self::ID_FIELD],
			'columns'    => $this->columns(),
			'rowActions' => self::rowActions(),
		];
	}//end collection()

	/**
	 * The words a handover item's type shows as, by its stored code.
	 *
	 * @var array<string, string>
	 */
	private const TYPE_WORDS = [
		'api_key'           => 'API key',
		'client_secret'     => 'Client secret',
		'password'          => 'Password',
		'login'             => 'Login',
		'environment-login' => 'Environment login',
	];

	/**
	 * The words a handover item's status shows as, by its stored code.
	 *
	 * @var array<string, string>
	 */
	private const STATUS_WORDS = [
		'sent'               => 'Sent',
		'shown'              => 'Shown',
		'confirmed'          => 'Confirmed',
		'expired'            => 'Expired',
		'rotation_requested' => 'Rotation requested',
		'revoked'            => 'Revoked',
	];

	/**
	 * The columns the portal list draws: the item's name, type, state and expiry, with the types and states as words.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @spec openspec/changes/handover-list-columns/specs/portal-handover/spec.md#requirement-the-handover-list-declares-its-columns
	 */
	private function columns(): array {
		return [
			['field' => 'label', 'label' => $this->l10n->t('Name')],
			['field' => 'type', 'label' => $this->l10n->t('Type'), 'valueLabels' => $this->words(words: self::TYPE_WORDS)],
			['field' => 'status', 'label' => $this->l10n->t('Status'), 'render' => 'badge', 'valueLabels' => $this->words(words: self::STATUS_WORDS)],
			['field' => 'expiresAt', 'label' => $this->l10n->t('Expires'), 'render' => 'date'],
		];
	}//end columns()

	/**
	 * Each code's word in the language the portal asked in.
	 *
	 * @param array<string, string> $words The English word by code.
	 *
	 * @return array<string, string>
	 */
	private function words(array $words): array {
		return array_map(fn (string $word): string => $this->l10n->t($word), $words);
	}//end words()

	/**
	 * The ids of the actions a handover row offers: those that name a `rowField`.
	 *
	 * @return list<string> The action ids, in the order the actions are declared.
	 */
	private static function rowActions(): array {
		$ids = [];
		foreach (PortalContribution::ACTIONS as $id => $action) {
			if (isset($action['rowField']) === true) {
				$ids[] = $id;
			}
		}

		return $ids;
	}//end rowActions()

	/**
	 * PortalContribution::ACTIONS as endpoint-forward action declarations.
	 *
	 * @return list<array<string, mixed>> The actions.
	 */
	private static function actions(): array {
		$actions = [];
		foreach (PortalContribution::ACTIONS as $id => $action) {
			$declared = ['id' => $id, 'type' => 'endpoint-forward', 'scopeClaim' => self::SCOPE_CLAIM, ...$action];
			if ($action['sensitive'] === true) {
				$declared['hideAfterSeconds'] = self::HIDE_AFTER_SECONDS;
			}

			if (in_array($id, self::THEN_OPEN_RECORD, true) === true) {
				$declared['thenOpen'] = 'record';
			}

			$actions[] = $declared;
		}

		return $actions;
	}//end actions()
}//end class
