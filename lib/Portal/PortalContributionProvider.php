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
			'collections'   => [self::collection()],
			'actions'       => self::actions(),
			'pages'         => [self::page()],
			'notifications' => [],
		];
	}//end getContribution()

	/**
	 * The handover page: the collection, a menu count of the items that wait (portaliq-contract.md section 2.4),
	 * and the collection as its record, so one handover opens on its own page.
	 *
	 * @return array<string, mixed> The page.
	 */
	private static function page(): array {
		$blocks = [['type' => 'collection', 'collection' => self::COLLECTION]];
		$badge  = ['collection' => self::COLLECTION, 'where' => ['status' => [self::WAITING_STATUS]]];

		return [
			'id'     => self::COLLECTION,
			'label'  => 'Credential handovers',
			'blocks' => $blocks,
			'badge'  => $badge,
			'record' => ['collection' => self::COLLECTION],
		];
	}//end page()

	/**
	 * The handover collection: read through the list action, with the actions each row offers.
	 *
	 * @return array<string, mixed> The collection.
	 */
	private static function collection(): array {
		return [
			'id'         => self::COLLECTION,
			'label'      => 'Credential handovers',
			'source'     => ['action' => self::LIST_ACTION, 'idField' => self::ID_FIELD],
			'rowActions' => self::rowActions(),
		];
	}//end collection()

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
