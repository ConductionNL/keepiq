<?php

/**
 * Keepiq PortalContributionProvider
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
 * keepiq's contribution to the client portal (portaliq-contract.md §1).
 * portaliq finds this class by its conventional name and duck-types it, so it
 * is plain data: no portaliq import, no I/O. Audience `client`; endpoint
 * actions only, because handover data is never stored in OpenRegister
 * (integration-boundary). Every action is scoped by the server-resolved
 * `clientOrganisation` claim. The reveal is marked sensitive: portaliq relays
 * it without logging, caching or retrying.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-portal-endpoints-accept-only-a-verified-portal-assertion-req-pho-005
 */
class PortalContributionProvider {
	public const AUDIENCE = 'client';
	public const SCOPE_CLAIM = 'clientOrganisation';
	private const BASE = '/apps/keepiq/api/portal';

	/**
	 * Actions whose answer carries a revealed value.
	 *
	 * @var array<int, string>
	 */
	private const SENSITIVE = ['revealCredential'];

	/**
	 * The audiences this provider serves.
	 *
	 * @return array<int, string>
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-portal-endpoints-accept-only-a-verified-portal-assertion-req-pho-005
	 */
	public function getAudiences(): array {
		return [self::AUDIENCE];
	}//end getAudiences()

	/**
	 * The primary audience (contract v1 fallback).
	 *
	 * @return string
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-portal-endpoints-accept-only-a-verified-portal-assertion-req-pho-005
	 */
	public function getAudience(): string {
		return self::AUDIENCE;
	}//end getAudience()

	/**
	 * The manifest for a resolved subject, or null for another audience.
	 *
	 * @param array<string, mixed> $subject The resolved portal subject
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-client-lists-the-items-of-their-environment-req-pho-006
	 */
	public function getContribution(array $subject): ?array {
		if (($subject['audience'] ?? '') !== self::AUDIENCE) {
			return null;
		}

		return [
			'label' => 'Toegangsgegevens',
			'collections' => [
				[
					'id' => 'credentialHandovers',
					'label' => 'Toegangsgegevens',
					'source' => ['action' => 'listCredentialHandovers'],
					'rowField' => 'itemId',
					'listable' => true,
					'countStatus' => 'sent',
					'rowActions' => ['revealCredential', 'credentialLog', 'confirmCredential', 'requestCredentialRotation'],
				],
			],
			'actions' => $this->actions(),
			'notifications' => [],
		];
	}//end getContribution()

	/**
	 * The five endpoint actions of portaliq-contract.md §1.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-portal-endpoints-accept-only-a-verified-portal-assertion-req-pho-005
	 */
	public function actions(): array {
		return [
			$this->action(id: 'listCredentialHandovers', path: '/handovers', fields: ['environmentRef'], minTrust: 'low'),
			$this->action(id: 'revealCredential', path: '/handovers/reveal', fields: ['itemId'], minTrust: 'substantial') + ['rowField' => 'itemId'],
			$this->action(id: 'credentialLog', path: '/handovers/log', fields: ['itemId'], minTrust: 'low') + ['rowField' => 'itemId'],
			$this->action(id: 'confirmCredential', path: '/handovers/confirm', fields: ['itemId', 'statement'], minTrust: 'substantial') + ['rowField' => 'itemId'],
			$this->action(id: 'requestCredentialRotation', path: '/rotation-requests', fields: ['itemId', 'reason', 'urgency', 'note', 'notify'], minTrust: 'substantial') + ['rowField' => 'itemId'],
		];
	}//end actions()

	/**
	 * One endpoint action.
	 *
	 * @param string             $id       The action id
	 * @param string             $path     The path under the portal base
	 * @param array<int, string> $fields   The whitelisted body fields
	 * @param string             $minTrust The minimum portal trust
	 *
	 * @return array<string, mixed>
	 */
	private function action(string $id, string $path, array $fields, string $minTrust): array {
		return [
			'id' => $id,
			'type' => 'endpoint',
			'endpoint' => self::BASE . $path,
			'method' => 'POST',
			'scopeClaim' => self::SCOPE_CLAIM,
			'fields' => $fields,
			'minTrust' => $minTrust,
			'sensitive' => in_array($id, self::SENSITIVE, true),
		];
	}//end action()
}//end class
