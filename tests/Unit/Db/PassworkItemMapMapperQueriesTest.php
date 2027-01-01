<?php

/**
 * PassworkItemMapMapper against a recording connection.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use OCA\Keepiq\Db\FindsByStringId;
use OCA\Keepiq\Db\PassworkItemMap;
use OCA\Keepiq\Db\PassworkItemMapMapper;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Tests\Support\RecordingDatabase;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;

/**
 * The SQL each PassworkItemMapMapper query builds: by id, by Passwork item,
 * a vault map's items, and the scoped deletes; plus the attachment pairs.
 */
#[CoversClass(PassworkItemMapMapper::class)]
#[CoversClass(PassworkItemMap::class)]
#[CoversTrait(FindsByStringId::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
class PassworkItemMapMapperQueriesTest extends TestCase {
	use RecordingDatabase;

	/**
	 * The mapper over the recording connection.
	 *
	 * @return PassworkItemMapMapper
	 */
	private function mapper(): PassworkItemMapMapper {
		return new PassworkItemMapMapper(db: $this->recordingConnection());
	}//end mapper()

	/**
	 * By id hydrates the row; no row throws.
	 *
	 * @return void
	 */
	public function testFindById(): void {
		$this->queueRows(rows: [['id' => 'i1', 'passwork_item_id' => 'p1', 'secret_id' => 's1', 'fingerprint' => 'ab12']]);
		$mapper = $this->mapper();

		$map = $mapper->findById(id: 'i1');

		$this->assertSame(expected: 's1', actual: $map->getSecretId());
		$this->assertSame(expected: 'ab12', actual: $map->getFingerprint());
		$this->assertSame(expected: ['select(*)', 'from(keepiq_passwork_item_map)', 'where(eq(id, :p0))'], actual: $this->opsOf(index: 0));

		$this->expectException(exception: DoesNotExistException::class);
		$mapper->findById(id: 'gone');
	}//end testFindById()

	/**
	 * A Passwork item is looked up by its own id.
	 *
	 * @return void
	 */
	public function testFindByPassworkItem(): void {
		$this->queueRows(rows: [['id' => 'i2', 'passwork_item_id' => 'p2']]);

		$this->assertSame(expected: 'i2', actual: $this->mapper()->findByPassworkItem(passworkItemId: 'p2')->getId());
		$this->assertSame(expected: ['select(*)', 'from(keepiq_passwork_item_map)', 'where(eq(passwork_item_id, :p0))'], actual: $this->opsOf(index: 0));
		$this->assertSame(expected: [':p0' => 'p2'], actual: $this->paramsOf(index: 0));
	}//end testFindByPassworkItem()

	/**
	 * A vault map's items come in a stable order.
	 *
	 * @return void
	 */
	public function testFindByVaultMap(): void {
		$this->queueRows(rows: [['id' => 'i3'], ['id' => 'i4']]);

		$items = $this->mapper()->findByVaultMap(vaultMapId: 'm1');

		$this->assertSame(expected: ['i3', 'i4'], actual: array_map(static fn (PassworkItemMap $m): string => $m->getId(), $items));
		$this->assertSame(
			expected: ['select(*)', 'from(keepiq_passwork_item_map)', 'where(eq(vault_map_id, :p0))', 'orderBy(passwork_item_id, ASC)'],
			actual: $this->opsOf(index: 0)
		);
		$this->assertSame(expected: [':p0' => 'm1'], actual: $this->paramsOf(index: 0));
	}//end testFindByVaultMap()

	/**
	 * The deletes are single scoped statements.
	 *
	 * @return void
	 */
	public function testDeletesAreScoped(): void {
		$mapper = $this->mapper();
		$mapper->deleteBySecret(secretId: 's1');
		$mapper->deleteByVaultMap(vaultMapId: 'm1');

		$this->assertSame(expected: ['delete(keepiq_passwork_item_map)', 'where(eq(secret_id, :p0))'], actual: $this->opsOf(index: 0));
		$this->assertSame(expected: [':p0' => 's1'], actual: $this->paramsOf(index: 0));
		$this->assertSame(expected: 'statement', actual: $this->ranOf(index: 0));
		$this->assertSame(expected: ['delete(keepiq_passwork_item_map)', 'where(eq(vault_map_id, :p1))'], actual: $this->opsOf(index: 1));
		$this->assertSame(expected: [':p1' => 'm1'], actual: $this->paramsOf(index: 1));
	}//end testDeletesAreScoped()

	/**
	 * The origin lookup asks once per chunk for the live rows of the given
	 * secrets and answers each one's last run in ISO 8601.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
	 */
	public function testSyncedAtBySecret(): void {
		$this->queueRows(rows: [['secret_id' => 's1', 'last_run_at' => '2026-12-19 14:02:00']]);

		$synced = $this->mapper()->syncedAtBySecret(secretIds: ['s1', 's2', 's1']);

		$this->assertSame(expected: ['s1'], actual: array_keys($synced));
		$this->assertStringStartsWith(prefix: '2026-12-19T14:02:00', string: $synced['s1']);
		$this->assertSame(
			expected: ['select(secret_id, last_run_at)', 'from(keepiq_passwork_item_map)', 'where(in(secret_id, :p0))', 'andWhere(neq(fingerprint, :p1))'],
			actual: $this->opsOf(index: 0)
		);
		$this->assertSame(expected: [':p0' => ['s1', 's2'], ':p1' => 'trashed'], actual: $this->paramsOf(index: 0));
		$this->assertSame(expected: [], actual: $this->mapper()->syncedAtBySecret(secretIds: []));
	}//end testSyncedAtBySecret()

	/**
	 * Attachment pairs decode; absent, broken or malformed pairs are dropped.
	 *
	 * @return void
	 */
	public function testAttachmentPairs(): void {
		$map = new PassworkItemMap();
		$this->assertSame(expected: [], actual: $map->attachmentPairs());

		$map->setAttachments('not json');
		$this->assertSame(expected: [], actual: $map->attachmentPairs());

		$map->setAttachments(json_encode([['passwork' => 'pa', 'keepiq' => 'ka'], ['passwork' => 'pb'], 'x', ['passwork' => 1, 'keepiq' => 'kc']]));
		$this->assertSame(expected: [['passwork' => 'pa', 'keepiq' => 'ka']], actual: $map->attachmentPairs());
		$this->assertSame(expected: [['passwork' => 'pa', 'keepiq' => 'ka']], actual: $map->jsonSerialize()['attachments']);
	}//end testAttachmentPairs()
}//end class
