<?php

/**
 * Keepiq PortalHandoverListLabelsOnlyTest
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Portal\PortalSubject;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverLog;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use OCA\Keepiq\Service\Handover\PortalHandoverList;
use OCA\Keepiq\Service\Handover\PortalItemScope;
use PHPUnit\Framework\TestCase;

/**
 * Scenario "The list holds labels, not values": an item handed over from a vault
 * is listed to the client contact with its label and status, and the row holds no
 * key, no ciphertext, no secret id and no version.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-client-list-never-carries-a-value-or-vault-structure-req-pho-006b
 */
class PortalHandoverListLabelsOnlyTest extends TestCase {
	/**
	 * The portal row carries only the client-facing fields.
	 *
	 * @return void
	 */
	public function testThePortalRowHoldsTheLabelAndStatusButNoSecretMaterial(): void {
		$handover = new Handover();
		$handover->setId('h-1');
		$handover->setEnvironmentRef('noorderwaard.commonground.nu');
		$handover->setEnvironmentLabel('Noorderwaard');
		$handover->setCreatedByName('Noor');
		$handover->setConfirmationRequired(true);
		$handover->setRotationAllowed(true);
		$handover->setRecipients((string)json_encode([['subjectRef' => 'portal:sanne', 'name' => 'Sanne']]));

		$item = new HandoverItem();
		$item->setId('i-1');
		$item->setHandoverId('h-1');
		$item->setSecretId('secret-7f3a91');
		$item->setSecretVersion(3);
		$item->setLabel('API-sleutel OpenRegister');
		$item->setType('api_key');
		$item->setFieldLabels('["Sleutel"]');
		$item->setStatus(HandoverStatus::SENT);
		$item->setCiphertext('ciphertext-c0ffee');
		$item->setNonce('nonce-d00d');
		$item->setWrappedKey('wrappedkey-badc0de');

		$handovers = $this->createMock(HandoverMapper::class);
		$handovers->method('findByClient')->willReturn([$handover]);
		$items = $this->createMock(HandoverItemMapper::class);
		$items->method('findByHandoverIds')->willReturn([$item]);
		$requests = $this->createMock(RotationRequestMapper::class);
		$requests->method('findByItemIds')->willReturn([]);
		$scope = $this->createMock(PortalItemScope::class);
		$scope->method('names')->willReturn(true);

		$expiry = $this->createMock(HandoverExpiry::class);
		$log = $this->createMock(HandoverLog::class);
		$list = new PortalHandoverList($handovers, $items, $requests, $scope, $expiry, $log);
		$result = $list->list(new PortalSubject('portal:sanne', 'org-1', 'high', 'Sanne'), 'noorderwaard.commonground.nu');

		$this->assertCount(1, $result['results']);
		$row = $result['results'][0];
		$this->assertSame('API-sleutel OpenRegister', $row['label']);
		$this->assertSame(HandoverStatus::SENT, $row['status']);

		foreach (['secretId', 'secretVersion', 'ciphertext', 'nonce', 'wrappedKey', 'vault', 'folder'] as $forbidden) {
			$this->assertArrayNotHasKey($forbidden, $row);
		}

		$encoded = (string)json_encode($result);
		foreach (['secret-7f3a91', 'ciphertext-c0ffee', 'nonce-d00d', 'wrappedkey-badc0de'] as $value) {
			$this->assertStringNotContainsString($value, $encoded);
		}
	}//end testThePortalRowHoldsTheLabelAndStatusButNoSecretMaterial()
}//end class
