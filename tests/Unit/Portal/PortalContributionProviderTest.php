<?php

/**
 * Tests for the keepiq portal contribution provider
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Portal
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

namespace OCA\Keepiq\Tests\Unit\Portal;

use OCA\Keepiq\Portal\PortalContribution;
use OCA\Keepiq\Portal\PortalContributionProvider;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * The provider hands the portal the handover collection, its page and the actions.
 */
class PortalContributionProviderTest extends TestCase {
	/**
	 * Only the client audience gets a contribution.
	 *
	 * @return void
	 */
	public function testOnlyTheClientAudienceIsServed(): void {
		$provider = $this->provider();
		$this->assertSame(expected: ['client'], actual: $provider->getAudiences());
		$this->assertSame(expected: 'client', actual: $provider->getAudience());
		$this->assertNull(actual: $provider->getContribution(subject: ['audience' => 'vendor-org']));
		$this->assertNull(actual: $provider->getContribution(subject: []));
	}//end testOnlyTheClientAudienceIsServed()

	/**
	 * The collection reads through the list action and has its own page.
	 *
	 * @return void
	 */
	public function testTheCollectionReadsThroughTheListActionOnItsOwnPage(): void {
		$manifest    = ($this->provider())->getContribution(subject: ['audience' => 'client']);
		$collections = array_map(static fn (array $collection): array => array_diff_key($collection, ['columns' => true]), $manifest['collections']);

		$this->assertSame(
			expected: [
				[
					'id'         => 'credentialHandovers',
					'label'      => 'Toegangsgegevens',
					'source'     => ['action' => 'listCredentialHandovers'],
					'rowActions' => ['revealCredential', 'credentialLog', 'confirmCredential', 'requestCredentialRotation'],
				],
			],
			actual: $collections
		);
		$this->assertSame(expected: 'credentialHandovers', actual: $manifest['pages'][0]['id']);
		$this->assertSame(expected: 'Toegangsgegevens', actual: $manifest['pages'][0]['label']);
		$this->assertSame(expected: ['type' => 'collection', 'collection' => 'credentialHandovers'], actual: $manifest['pages'][0]['blocks'][1]);
	}//end testTheCollectionReadsThroughTheListActionOnItsOwnPage()

	/**
	 * The list declares its columns, so the portal draws the name, type, state and expiry, with the types and states as words.
	 *
	 * @return void
	 */
	public function testTheListDeclaresItsColumnsWithTheTypesAndStatesAsWords(): void {
		$columns = ($this->provider())->getContribution(subject: ['audience' => 'client'])['collections'][0]['columns'];

		$this->assertSame(expected: ['label', 'type', 'status', 'expiresAt'], actual: array_column($columns, 'field'));
		$this->assertSame(expected: ['Naam', 'Type', 'Status', 'Verloopt'], actual: array_column($columns, 'label'));
		$this->assertSame(expected: 'API-sleutel', actual: $columns[1]['valueLabels']['api_key']);
		$this->assertSame(
			expected: ['sent', 'shown', 'confirmed', 'expired', 'rotation_requested', 'revoked'],
			actual: array_keys($columns[2]['valueLabels'])
		);
		$this->assertSame(expected: 'Rotatie aangevraagd', actual: $columns[2]['valueLabels']['rotation_requested']);
		$this->assertSame(expected: 'badge', actual: $columns[2]['render']);
		$this->assertSame(expected: 'date', actual: $columns[3]['render']);
	}//end testTheListDeclaresItsColumnsWithTheTypesAndStatesAsWords()

	/**
	 * The page's menu entry counts the items that wait to be viewed (status sent), not every handover.
	 *
	 * @return void
	 */
	public function testTheMenuEntryCountsTheWaitingItems(): void {
		$manifest = ($this->provider())->getContribution(subject: ['audience' => 'client']);

		$this->assertSame(
			expected: ['collection' => 'credentialHandovers', 'where' => ['status' => ['sent']]],
			actual: $manifest['pages'][0]['badge']
		);
	}//end testTheMenuEntryCountsTheWaitingItems()

	/**
	 * Every declared action is handed over once, and only sensitive ones carry the timer.
	 *
	 * @return void
	 */
	public function testEveryActionIsHandedOverAsAnEndpointForward(): void {
		$actions = ($this->provider())->getContribution(subject: ['audience' => 'client'])['actions'];

		$this->assertSame(expected: array_keys(array: PortalContribution::ACTIONS), actual: array_column(array: $actions, column_key: 'id'));
		foreach ($actions as $action) {
			$declared = PortalContribution::ACTIONS[$action['id']];
			$this->assertSame(expected: 'endpoint-forward', actual: $action['type']);
			$this->assertSame(expected: $declared['endpoint'], actual: $action['endpoint']);
			$this->assertSame(expected: $declared['fields'], actual: $action['fields']);
			$this->assertSame(expected: $declared['minTrust'], actual: $action['minTrust']);
			$this->assertSame(expected: 'pipelinq.clientOrganisation', actual: $action['scopeClaim']);
			if ($declared['sensitive'] === true) {
				$this->assertSame(expected: 60, actual: $action['hideAfterSeconds']);
				continue;
			}

			$this->assertArrayNotHasKey(key: 'hideAfterSeconds', array: $action);
		}
	}//end testEveryActionIsHandedOverAsAnEndpointForward()

	/**
	 * Each row action is offered only on a row whose list flag allows it, so
	 * an item another recipient already revealed offers no reveal.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#scenario-joris-opens-it-after-fatima-conductionptcredentials
	 */
	public function testEachRowActionIsOfferedOnlyWhereTheListAllowsIt(): void {
		$actions = ($this->provider())->getContribution(subject: ['audience' => 'client'])['actions'];
		$byId    = array_column(array: $actions, column_key: null, index_key: 'id');

		$expected = [
			'revealCredential'          => 'canReveal',
			'confirmCredential'         => 'canConfirm',
			'requestCredentialRotation' => 'canRequestRotation',
		];
		foreach ($expected as $id => $flag) {
			$this->assertSame(expected: ['field' => $flag, 'in' => [true]], actual: $byId[$id]['rowWhen'], message: $id);
		}

		$this->assertArrayNotHasKey(key: 'rowWhen', array: $byId['listCredentialHandovers']);
		$this->assertArrayNotHasKey(key: 'rowWhen', array: $byId['credentialLog']);

		// A row Fatima already revealed: the list says canReveal false, so the portal's
		// strict `in` check offers no reveal on it, and a waiting row still offers it.
		$shown   = ['status' => 'shown', 'canReveal' => false];
		$waiting = ['status' => 'sent', 'canReveal' => true];
		$reveal  = $byId['revealCredential']['rowWhen'];
		$this->assertFalse(condition: in_array($shown[$reveal['field']], $reveal['in'], true));
		$this->assertTrue(condition: in_array($waiting[$reveal['field']], $reveal['in'], true));
	}//end testEachRowActionIsOfferedOnlyWhereTheListAllowsIt()

	/**
	 * The list offers reveal, log, confirm and rotation on each row, and each forwards the row's item id.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/portal-handover-row-actions/specs/integration-boundary/spec.md#requirement-the-handover-list-offers-its-row-actions-to-the-portal
	 * @spec openspec/changes/handover-log-row-action/specs/integration-boundary/spec.md#requirement-the-handover-log-is-a-row-action
	 */
	public function testTheListOffersTheRowActionsAndForwardsTheRowItemId(): void {
		$manifest = ($this->provider())->getContribution(subject: ['audience' => 'client']);
		$byId     = array_column(array: $manifest['actions'], column_key: null, index_key: 'id');

		$this->assertSame(
			expected: ['revealCredential', 'credentialLog', 'confirmCredential', 'requestCredentialRotation'],
			actual: $manifest['collections'][0]['rowActions']
		);
		foreach ($manifest['collections'][0]['rowActions'] as $id) {
			$this->assertSame(expected: 'itemId', actual: $byId[$id]['rowField'], message: $id);
			$this->assertContains(needle: 'itemId', haystack: $byId[$id]['fields'], message: $id);
		}

		$this->assertArrayNotHasKey(key: 'rowField', array: $byId['listCredentialHandovers']);
	}//end testTheListOffersTheRowActionsAndForwardsTheRowItemId()

	/**
	 * The list action is never sensitive, else the portal drops the collection's source.
	 *
	 * @return void
	 */
	public function testTheListActionIsNotSensitive(): void {
		$this->assertFalse(condition: PortalContribution::ACTIONS[PortalContributionProvider::LIST_ACTION]['sensitive']);
	}//end testTheListActionIsNotSensitive()

	/**
	 * The admin-account line leads the page, in the portal's language, ahead of the collection.
	 *
	 * @return void
	 */
	public function testThePageSaysTheAdministratorAccountIsTheClients(): void {
		$manifest = $this->provider()->getContribution(subject: ['audience' => 'client']);

		$this->assertSame(
			expected: [
				'type'     => 'richText',
				'markdown' => 'Het beheerdersaccount van je omgeving is van jou. Wij hebben het wachtwoord nooit gehad.',
			],
			actual: $manifest['pages'][0]['blocks'][0]
		);
		$this->assertCount(expectedCount: 2, haystack: $manifest['pages'][0]['blocks']);
	}//end testThePageSaysTheAdministratorAccountIsTheClients()

	/**
	 * A provider whose translator answers in Dutch, so a label that is not translated shows up in the assertions.
	 *
	 * @return PortalContributionProvider
	 */
	private function provider(): PortalContributionProvider {
		$adminAccount = 'The administrator account of your environment is yours. We never had its password.';
		$dutch        = [
			'Credential handovers' => 'Toegangsgegevens',
			'Name'                 => 'Naam',
			'Expires'              => 'Verloopt',
			'API key'              => 'API-sleutel',
			'Rotation requested'   => 'Rotatie aangevraagd',
			$adminAccount          => 'Het beheerdersaccount van je omgeving is van jou. Wij hebben het wachtwoord nooit gehad.',
		];
		$l10n         = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => ($dutch[$text] ?? $text));

		return new PortalContributionProvider(l10n: $l10n);
	}//end provider()
}//end class
