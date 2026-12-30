<?php

/**
 * PassworkVaultMapMapper against a recording connection.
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
use OCA\Keepiq\Db\PassworkVaultMap;
use OCA\Keepiq\Db\PassworkVaultMapMapper;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Tests\Support\RecordingDatabase;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;

/**
 * The SQL each PassworkVaultMapMapper query builds: by id, by Passwork vault,
 * all and enabled maps in creation order, and the stop-sync disable.
 */
#[CoversClass(PassworkVaultMapMapper::class)]
#[CoversClass(PassworkVaultMap::class)]
#[CoversTrait(FindsByStringId::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
class PassworkVaultMapMapperQueriesTest extends TestCase {
	use RecordingDatabase;

	/**
	 * The mapper over the recording connection.
	 *
	 * @return PassworkVaultMapMapper
	 */
	private function mapper(): PassworkVaultMapMapper {
		return new PassworkVaultMapMapper(db: $this->recordingConnection());
	}//end mapper()

	/**
	 * By id hydrates the row; no row throws.
	 *
	 * @return void
	 */
	public function testFindById(): void {
		$this->queueRows(rows: [['id' => 'm1', 'passwork_vault_id' => 'v1', 'team_folder_id' => 'tf1', 'sync_owner' => 'alice', 'enabled' => true]]);
		$mapper = $this->mapper();

		$map = $mapper->findById(id: 'm1');

		$this->assertSame(expected: 'm1', actual: $map->getId());
		$this->assertSame(expected: 'tf1', actual: $map->getTeamFolderId());
		$this->assertSame(expected: 'alice', actual: $map->getSyncOwner());
		$this->assertSame(expected: ['select(*)', 'from(keepiq_passwork_vault_map)', 'where(eq(id, :p0))'], actual: $this->opsOf(index: 0));
		$this->assertSame(expected: [':p0' => 'm1'], actual: $this->paramsOf(index: 0));

		$this->expectException(exception: DoesNotExistException::class);
		$mapper->findById(id: 'gone');
	}//end testFindById()

	/**
	 * A Passwork vault has at most one map; none throws, two is ambiguous.
	 *
	 * @return void
	 */
	public function testFindByPassworkVault(): void {
		$this->queueRows(rows: [['id' => 'm2', 'passwork_vault_id' => 'v2']]);
		$mapper = $this->mapper();

		$this->assertSame(expected: 'v2', actual: $mapper->findByPassworkVault(passworkVaultId: 'v2')->getPassworkVaultId());
		$this->assertSame(expected: ['select(*)', 'from(keepiq_passwork_vault_map)', 'where(eq(passwork_vault_id, :p0))'], actual: $this->opsOf(index: 0));
		$this->assertSame(expected: [':p0' => 'v2'], actual: $this->paramsOf(index: 0));

		$this->queueRows(rows: [['id' => 'm3'], ['id' => 'm4']]);
		$this->expectException(exception: MultipleObjectsReturnedException::class);
		$mapper->findByPassworkVault(passworkVaultId: 'v3');
	}//end testFindByPassworkVault()

	/**
	 * All maps and enabled maps come oldest first; enabled filters on the flag.
	 *
	 * @return void
	 */
	public function testListsInCreationOrder(): void {
		$this->queueRows(rows: [['id' => 'm5'], ['id' => 'm6']]);
		$mapper = $this->mapper();

		$all = $mapper->findAllMaps();

		$this->assertSame(expected: ['m5', 'm6'], actual: array_map(static fn (PassworkVaultMap $m): string => $m->getId(), $all));
		$this->assertSame(expected: ['select(*)', 'from(keepiq_passwork_vault_map)', 'orderBy(created_at, ASC)'], actual: $this->opsOf(index: 0));

		$this->queueRows(rows: [['id' => 'm7']]);
		$this->assertCount(expectedCount: 1, haystack: $mapper->findEnabled());
		$this->assertSame(
			expected: ['select(*)', 'from(keepiq_passwork_vault_map)', 'where(eq(enabled, :p0))', 'orderBy(created_at, ASC)'],
			actual: $this->opsOf(index: 1)
		);
		$this->assertSame(expected: [':p0' => true], actual: $this->paramsOf(index: 1));
	}//end testListsInCreationOrder()

	/**
	 * Stop sync disables every map in one statement.
	 *
	 * @return void
	 */
	public function testDisableAllRunsOneStatement(): void {
		$this->mapper()->disableAll();

		$this->assertSame(expected: ['update(keepiq_passwork_vault_map)', 'set(enabled, :p0)'], actual: $this->opsOf(index: 0));
		$this->assertSame(expected: [':p0' => false], actual: $this->paramsOf(index: 0));
		$this->assertSame(expected: 'statement', actual: $this->ranOf(index: 0));
	}//end testDisableAllRunsOneStatement()

	/**
	 * The API form carries ids, the flag and ISO times only.
	 *
	 * @return void
	 */
	public function testJsonCarriesIdsOnly(): void {
		$map = new PassworkVaultMap();
		$map->setId('m8');
		$map->setPassworkVaultId('v8');
		$map->setTeamFolderId('tf8');
		$map->setSyncOwner('bob');
		$map->setEnabled(false);
		$map->setCreatedAt(new \DateTime('2026-12-13T19:00:00+00:00'));

		$this->assertSame(
			expected: [
				'id' => 'm8', 'passworkVaultId' => 'v8', 'teamFolderId' => 'tf8', 'syncOwner' => 'bob',
				'enabled' => false, 'createdAt' => '2026-12-13T19:00:00+00:00', 'updatedAt' => null,
			],
			actual: $map->jsonSerialize()
		);
	}//end testJsonCarriesIdsOnly()
}//end class
