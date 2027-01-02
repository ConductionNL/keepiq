<?php

/**
 * Keepiq PortalForeignItemIsNotFoundTest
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
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Portal\PortalSubject;
use OCA\Keepiq\Service\Handover\PortalItemScope;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;

/**
 * Scenario "Another client's item is not found": Fatima acts for Gemeente
 * Zuiddrecht and asks for an item of Gemeente Westerhaven by its id. The refusal
 * is the same one an id that does not exist gets, and it names no Westerhaven.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-a-portal-request-reaches-only-items-of-its-own-client-and-recipient-req-pho-005b
 */
class PortalForeignItemIsNotFoundTest extends TestCase {
	/**
	 * Refuse a lookup and return what the refusal says.
	 *
	 * @param PortalItemScope $scope  The scope under test
	 * @param string          $itemId The item id asked for
	 *
	 * @return HandoverException
	 */
	private function refusal(PortalItemScope $scope, string $itemId): HandoverException {
		$subject = new PortalSubject('portal:fatima', 'org-zuiddrecht', 'high', 'Fatima');
		try {
			$scope->find($subject, $itemId);
		} catch (HandoverException $exception) {
			return $exception;
		}

		$this->fail('Expected a refusal.');
	}//end refusal()

	/**
	 * A foreign client's item is refused exactly like an id that does not exist.
	 *
	 * @return void
	 */
	public function testAnotherClientsItemIsRefusedLikeAMissingOne(): void {
		$item = new HandoverItem();
		$item->setId('i-west');
		$item->setHandoverId('h-west');
		$item->setLabel('API-sleutel Westerhaven');
		$handover = new Handover();
		$handover->setId('h-west');
		$handover->setClientOrganisationId('org-westerhaven');
		$handover->setClientOrganisationName('Gemeente Westerhaven');
		$handover->setRecipients((string)json_encode([['subjectRef' => 'portal:fatima', 'name' => 'Fatima']]));

		$items = $this->createStub(HandoverItemMapper::class);
		$items->method('findById')->willReturnCallback(
			static function (string $id) use ($item): HandoverItem {
				if ($id !== 'i-west') {
					throw new DoesNotExistException('no such item');
				}

				return $item;
			}
		);
		$handovers = $this->createStub(HandoverMapper::class);
		$handovers->method('findById')->willReturn($handover);
		$scope = new PortalItemScope($items, $handovers);

		$foreign = $this->refusal(scope: $scope, itemId: 'i-west');
		$missing = $this->refusal(scope: $scope, itemId: 'does-not-exist');

		$this->assertSame($missing::class, $foreign::class);
		$this->assertSame($missing->getMessage(), $foreign->getMessage());
		$this->assertSame($missing->getCheck(), $foreign->getCheck());
		$this->assertSame($missing->getStatus(), $foreign->getStatus());
		$this->assertSame($missing->getContext(), $foreign->getContext());
		$this->assertSame('Not found', $foreign->getMessage());

		$text = $foreign->getMessage() . ' ' . $foreign->getCheck() . ' ' . (string)json_encode($foreign->getContext());
		foreach (['Westerhaven', 'org-westerhaven', 'i-west', 'h-west'] as $name) {
			$this->assertStringNotContainsString($name, $text);
		}
	}//end testAnotherClientsItemIsRefusedLikeAMissingOne()
}//end class
