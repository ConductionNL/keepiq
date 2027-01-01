<?php

/**
 * Keepiq PortalHandoverVaultNamesStayTest
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use DateTime;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Db\SecretVersionMapper;
use OCA\Keepiq\Portal\PortalSubject;
use OCA\Keepiq\Service\Handover\HandoverDraft;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverLog;
use OCA\Keepiq\Service\Handover\HandoverSealer;
use OCA\Keepiq\Service\Handover\HandoverWriter;
use OCA\Keepiq\Service\Handover\PortalHandoverList;
use OCA\Keepiq\Service\Handover\PortalItemScope;
use OCP\AppFramework\Db\Entity;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * Scenario "The vault's own names stay in keepiq": an item handed over from the
 * vault "Omgevingen klanten", folder "Noorderwaard", reaches the portal list with
 * its client-facing label and without the vault's or the folder's name.
 *
 * The test follows the item the whole way: the form's request body (which here
 * also carries the vault and folder, as a careless client could send), the draft,
 * the stored rows, and the list the portal is answered with.
 *
 * @spec openspec/changes/portal-handover/specs/integration-boundary/spec.md#requirement-handover-status-reaches-the-client-portal-live-from-keepiq
 */
class PortalHandoverVaultNamesStayTest extends TestCase {

	private const VAULT = 'Omgevingen klanten';

	private const FOLDER = 'Noorderwaard';

	/**
	 * The vault's and folder's names are in no stored row and not in the portal answer.
	 *
	 * @return void
	 */
	public function testThePortalListHoldsTheLabelAndNoVaultOrFolderName(): void {
		$draft = new HandoverDraft(
			body: [
				'clientOrganisationId' => 'org-1',
				'environmentRef' => 'omgeving-17',
				'recipients' => ['portal:sanne'],
				'items' => [
					[
						'id' => '5b0c8f3e-7a1d-4c2e-9f00-1234567890ab',
						'secretId' => 'secret-7f3a91',
						'label' => 'API-sleutel OpenRegister',
						'type' => 'api_key',
						'fieldLabels' => ['Sleutel'],
						'ciphertext' => base64_encode(random_bytes(64)),
						'nonce' => base64_encode(random_bytes(12)),
						'key' => base64_encode(random_bytes(32)),
						'vault' => self::VAULT,
						'vaultName' => self::VAULT,
						'folder' => self::FOLDER,
						'folderName' => self::FOLDER,
					],
				],
				'expiryHours' => 168,
				'confirmationRequired' => true,
				'rotationAllowed' => false,
				'note' => '',
			]
		);

		$this->assertStringNotContainsString(self::VAULT, (string)json_encode($draft->items));
		$this->assertStringNotContainsString(self::FOLDER, (string)json_encode($draft->items));

		[$handover, $rows] = $this->writer()->write(
			$draft,
			[
				'client' => ['id' => 'org-1', 'name' => 'Gemeente Zuiddrecht'],
				'environment' => ['ref' => 'omgeving-17', 'label' => 'Productie'],
				'recipients' => [['subjectRef' => 'portal:sanne', 'name' => 'Sanne']],
			],
			['uid' => 'noor', 'name' => 'Noor'],
			new DateTime('2026-12-04 10:00:00')
		);

		$this->assertCount(1, $rows);
		$stored = (string)json_encode([$this->fields($handover), $this->fields($rows[0])]);
		$this->assertStringNotContainsString(self::VAULT, $stored);
		$this->assertStringNotContainsString(self::FOLDER, $stored);

		$handovers = $this->createStub(HandoverMapper::class);
		$handovers->method('findByClient')->willReturn([$handover]);
		$items = $this->createStub(HandoverItemMapper::class);
		$items->method('findByHandoverIds')->willReturn($rows);
		$requests = $this->createStub(RotationRequestMapper::class);
		$requests->method('findByItemIds')->willReturn([]);
		$scope = $this->createStub(PortalItemScope::class);
		$scope->method('names')->willReturn(true);

		$list = new PortalHandoverList(
			$handovers,
			$items,
			$requests,
			$scope,
			$this->createStub(HandoverExpiry::class),
			$this->createStub(HandoverLog::class)
		);
		$answer = $list->list(new PortalSubject('portal:sanne', 'org-1', 'high', 'Sanne'), 'omgeving-17');

		$this->assertCount(1, $answer['results']);
		$this->assertSame('API-sleutel OpenRegister', $answer['results'][0]['label']);

		$encoded = (string)json_encode($answer);
		$this->assertStringNotContainsString(self::VAULT, $encoded);
		$this->assertStringNotContainsString(self::FOLDER, $encoded);
		foreach (['vault', 'vaultName', 'folder', 'folderName'] as $key) {
			$this->assertArrayNotHasKey($key, $answer['results'][0]);
		}
	}//end testThePortalListHoldsTheLabelAndNoVaultOrFolderName()

	/**
	 * Every stored column of an entity, read through its getters.
	 *
	 * @param Entity $entity The row
	 *
	 * @return array<string, mixed>
	 */
	private function fields(Entity $entity): array {
		$fields = [];
		foreach (array_keys($entity->getFieldTypes()) as $field) {
			$value = $entity->{'get' . ucfirst($field)}();
			if ($value instanceof DateTime) {
				$value = $value->format('c');
			}

			$fields[$field] = $value;
		}

		return $fields;
	}//end fields()

	/**
	 * A writer on stubbed storage.
	 *
	 * @return HandoverWriter
	 */
	private function writer(): HandoverWriter {
		$sealer = $this->createStub(HandoverSealer::class);
		$sealer->method('wrap')->willReturn('wrapped');
		$versions = $this->createStub(SecretVersionMapper::class);
		$versions->method('nextVersionNumber')->willReturn(1);

		return new HandoverWriter(
			$sealer,
			$this->createStub(HandoverMapper::class),
			$this->createStub(HandoverItemMapper::class),
			$versions,
			$this->createStub(IDBConnection::class)
		);
	}//end writer()
}//end class
