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
	 * and a menu count of the items that wait (portaliq-contract.md section 2.4).
	 *
	 * @return array<string, mixed> The page.
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#scenario-the-client-reads-that-the-admin-account-is-theirs-commongroundptcredentials
	 */
	private function page(): array {
		$adminAccount = $this->l10n->t('The administrator account of your environment is yours. We never had its password.');
		$blocks       = [
			['type' => 'richText', 'markdown' => $adminAccount],
			['type' => 'collection', 'collection' => self::COLLECTION],
		];
		$badge        = ['collection' => self::COLLECTION, 'where' => ['status' => [self::WAITING_STATUS]]];

		return ['id' => self::COLLECTION, 'label' => $this->l10n->t('Credential handovers'), 'blocks' => $blocks, 'badge' => $badge];
	}//end page()

	/**
	 * The handover collection: read through the list action, with the actions each row offers.
	 *
	 * @return array<string, mixed> The collection.
	 */
	private function collection(): array {
		return [
			'id'         => self::COLLECTION,
			'label'      => $this->l10n->t('Credential handovers'),
			'source'     => ['action' => self::LIST_ACTION],
			'columns'    => $this->columns(),
			'rowActions' => self::rowActions(),
		];
	}//end collection()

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
			[
				'field'       => 'type',
				'label'       => $this->l10n->t('Type'),
				'valueLabels' => [
					'api_key'           => $this->l10n->t('API key'),
					'client_secret'     => $this->l10n->t('Client secret'),
					'password'          => $this->l10n->t('Password'),
					'login'             => $this->l10n->t('Login'),
					'environment-login' => $this->l10n->t('Environment login'),
				],
			],
			[
				'field'       => 'status',
				'label'       => $this->l10n->t('Status'),
				'render'      => 'badge',
				'valueLabels' => [
					'sent'               => $this->l10n->t('Sent'),
					'shown'              => $this->l10n->t('Shown'),
					'confirmed'          => $this->l10n->t('Confirmed'),
					'expired'            => $this->l10n->t('Expired'),
					'rotation_requested' => $this->l10n->t('Rotation requested'),
					'revoked'            => $this->l10n->t('Revoked'),
				],
			],
			['field' => 'expiresAt', 'label' => $this->l10n->t('Expires'), 'render' => 'date'],
		];
	}//end columns()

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

			$actions[] = $declared;
		}

		return $actions;
	}//end actions()
}//end class
