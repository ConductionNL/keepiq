<?php

/**
 * Unit tests for HandoverWriter.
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

use DateTime;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Db\SecretVersionMapper;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\HandoverDraft;
use OCA\Keepiq\Service\Handover\HandoverSealer;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use OCA\Keepiq\Service\Handover\HandoverWriter;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Writing a checked draft as one handover with its items.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverWriterTest extends TestCase {
	/**
	 * @var HandoverMapper&MockObject
	 */
	private $handovers;

	/**
	 * @var HandoverItemMapper&MockObject
	 */
	private $items;

	/**
	 * @var IDBConnection&MockObject
	 */
	private $db;

	/**
	 * Build the writer with mocked storage.
	 *
	 * @return HandoverWriter
	 */
	private function writer(): HandoverWriter {
		$sealer = $this->createMock(HandoverSealer::class);
		$sealer->method('wrap')->willReturn('wrapped');
		$versions = $this->createMock(SecretVersionMapper::class);
		$versions->method('nextVersionNumber')->willReturn(4);
		$this->handovers = $this->createMock(HandoverMapper::class);
		$this->items = $this->createMock(HandoverItemMapper::class);
		$this->db = $this->createMock(IDBConnection::class);
		return new HandoverWriter($sealer, $this->handovers, $this->items, $versions, $this->db);
	}//end writer()

	/**
	 * Build a draft with one item.
	 *
	 * @return HandoverDraft
	 */
	private function draft(): HandoverDraft {
		return new HandoverDraft(
			body: [
				'clientOrganisationId' => 'org-1',
				'environmentRef' => 'env-1',
				'recipients' => ['portal:a'],
				'items' => [
					[
						'id' => '5b0c8f3e-7a1d-4c2e-9f00-1234567890ab',
						'secretId' => 'secret-1',
						'label' => 'API key',
						'type' => 'api_key',
						'fieldLabels' => ['Key'],
						'ciphertext' => base64_encode(random_bytes(64)),
						'nonce' => base64_encode(random_bytes(12)),
						'key' => base64_encode(random_bytes(32)),
					],
				],
				'expiryHours' => 24,
				'confirmationRequired' => true,
				'rotationAllowed' => false,
				'note' => 'Hello',
			]
		);
	}//end draft()

	/**
	 * The checked result the writer receives.
	 *
	 * @return array<string, mixed>
	 */
	private function checked(): array {
		return [
			'client' => ['id' => 'org-1', 'name' => 'Acme'],
			'environment' => ['ref' => 'env-1', 'label' => 'Production'],
			'recipients' => [['subjectRef' => 'portal:a', 'name' => 'Anna']],
		];
	}//end checked()

	/**
	 * A handover and its sent item are inserted in one transaction.
	 *
	 * @return void
	 */
	public function testWriteInsertsHandoverAndItemsInOneTransaction(): void {
		$writer = $this->writer();
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->handovers->expects($this->once())->method('insert');
		$this->items->expects($this->once())->method('insert');

		$now = new DateTime('2026-12-17 10:00:00');
		[$handover, $rows] = $writer->write($this->draft(), $this->checked(), ['uid' => 'alice', 'name' => 'Alice'], $now);

		$this->assertSame('Acme', $handover->getClientOrganisationName());
		$this->assertSame('2026-12-18 10:00:00', $handover->getExpiresAt()->format('Y-m-d H:i:s'));
		$this->assertSame('alice', $handover->getCreatedBy());
		$this->assertCount(1, $rows);
		$this->assertSame(HandoverStatus::SENT, $rows[0]->getStatus());
		$this->assertSame('wrapped', $rows[0]->getWrappedKey());
		$this->assertSame(4, $rows[0]->getSecretVersion());
		$this->assertSame($handover->getId(), $rows[0]->getHandoverId());
	}//end testWriteInsertsHandoverAndItemsInOneTransaction()

	/**
	 * An item id that was used before is refused before anything is written.
	 *
	 * @return void
	 */
	public function testWriteRefusesAUsedItemId(): void {
		$writer = $this->writer();
		$this->items->method('exists')->willReturn(true);
		$this->db->expects($this->never())->method('beginTransaction');

		$this->expectException(HandoverException::class);
		$writer->write($this->draft(), $this->checked(), ['uid' => 'alice', 'name' => 'Alice'], new DateTime());
	}//end testWriteRefusesAUsedItemId()

	/**
	 * A failing insert rolls back and rethrows.
	 *
	 * @return void
	 */
	public function testWriteRollsBackOnFailure(): void {
		$writer = $this->writer();
		$this->handovers->method('insert')->willThrowException(new RuntimeException('db down'));
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		$this->expectException(RuntimeException::class);
		$writer->write($this->draft(), $this->checked(), ['uid' => 'alice', 'name' => 'Alice'], new DateTime());
	}//end testWriteRollsBackOnFailure()
}//end class
