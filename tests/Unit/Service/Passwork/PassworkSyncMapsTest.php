<?php

/**
 * Tests for PassworkSyncMaps: the sync owner's vault map and item map (passwork-sync design D4).
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Passwork
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service\Passwork;

use OCA\Keepiq\Db\PassworkItemMap;
use OCA\Keepiq\Db\PassworkItemMapMapper;
use OCA\Keepiq\Db\PassworkVaultMap;
use OCA\Keepiq\Db\PassworkVaultMapMapper;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Exception\PassworkSyncException;
use OCA\Keepiq\Service\Passwork\PassworkSyncMaps;
use OCA\Keepiq\Service\Passwork\PassworkSyncSettings;
use OCA\Keepiq\Service\Passwork\PassworkTeamFolderCheck;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class PassworkSyncMapsTest extends TestCase {

	private PassworkSyncSettings&MockObject $settings;

	private PassworkVaultMapMapper&MockObject $vaultMaps;

	private PassworkItemMapMapper&MockObject $itemMaps;

	private TeamFolderMapper&MockObject $teamFolders;

	private TeamFolderQueryService&MockObject $grades;

	protected function setUp(): void {
		$this->settings = $this->createMock(PassworkSyncSettings::class);
		$this->vaultMaps = $this->createMock(PassworkVaultMapMapper::class);
		$this->itemMaps = $this->createMock(PassworkItemMapMapper::class);
		$this->teamFolders = $this->createMock(TeamFolderMapper::class);
		$this->grades = $this->createMock(TeamFolderQueryService::class);
		$this->vaultMaps->method('insert')->willReturnArgument(0);
		$this->vaultMaps->method('update')->willReturnArgument(0);
		$this->itemMaps->method('insert')->willReturnArgument(0);
		$this->itemMaps->method('update')->willReturnArgument(0);
	}

	private function maps(): PassworkSyncMaps {
		return new PassworkSyncMaps(
			settings: $this->settings,
			vaultMaps: $this->vaultMaps,
			itemMaps: $this->itemMaps,
			folders: new PassworkTeamFolderCheck(teamFolders: $this->teamFolders, grades: $this->grades),
		);
	}

	private function owner(bool $owner = true, bool $stopped = false): void {
		$this->settings->method('isSyncOwner')->willReturn($owner);
		$this->settings->method('isStopped')->willReturn($stopped);
	}

	private function folder(string $ownerId = 'ruben', ?string $grade = null): void {
		$folder = new TeamFolder();
		$folder->setOwnerId($ownerId);
		$this->teamFolders->method('findById')->willReturn($folder);
		$this->grades->method('gradeOnTeamFolder')->willReturn($grade);
	}

	private function refusal(callable $call): PassworkSyncException {
		try {
			$call();
		} catch (PassworkSyncException $exception) {
			return $exception;
		}

		self::fail('Expected a refusal');
	}

	public function testANonOwnerCannotListVaultMaps(): void {
		$this->owner(owner: false);
		$this->vaultMaps->expects(self::never())->method('findAllMaps');

		self::assertSame(403, $this->refusal(fn () => $this->maps()->vaultMaps(uid: 'eve'))->getStatus());
	}

	public function testAFirstSaveCreatesTheVaultMapForTheCaller(): void {
		$this->owner();
		$this->folder();
		$this->vaultMaps->method('findByPassworkVault')->willThrowException(new DoesNotExistException('none'));
		$this->vaultMaps->expects(self::once())->method('insert');

		$map = $this->maps()->saveVaultMap(uid: 'ruben', passworkVaultId: 'v1', map: ['teamFolderId' => 'tf1']);

		self::assertSame(['v1', 'tf1', 'ruben', true], [$map->getPassworkVaultId(), $map->getTeamFolderId(), $map->getSyncOwner(), $map->getEnabled()]);
		self::assertNotSame('', (string)$map->getId());
	}

	public function testASecondSaveUpdatesAndCanLeaveTheVaultOut(): void {
		$this->owner();
		$this->folder(ownerId: 'someone', grade: 'write');
		$existing = new PassworkVaultMap();
		$existing->setId('m1');
		$existing->setPassworkVaultId('v1');
		$this->vaultMaps->method('findByPassworkVault')->willReturn($existing);
		$this->vaultMaps->expects(self::never())->method('insert');

		$map = $this->maps()->saveVaultMap(uid: 'ruben', passworkVaultId: 'v1', map: ['teamFolderId' => 'tf2', 'enabled' => false]);

		self::assertSame(['m1', 'tf2', false], [$map->getId(), $map->getTeamFolderId(), $map->getEnabled()]);
	}

	public function testAReadOnlyMemberCannotMapAVaultIntoTheFolder(): void {
		$this->owner();
		$this->folder(ownerId: 'someone', grade: 'read');
		$this->vaultMaps->expects(self::never())->method('insert');

		$refusal = $this->refusal(fn () => $this->maps()->saveVaultMap(uid: 'ruben', passworkVaultId: 'v1', map: ['teamFolderId' => 'tf1']));

		self::assertSame([403, 'teamFolderId'], [$refusal->getStatus(), $refusal->getCheck()]);
	}

	public function testAnUnknownTeamFolderIs404(): void {
		$this->owner();
		$this->teamFolders->method('findById')->willThrowException(new DoesNotExistException('none'));

		self::assertSame(404, $this->refusal(fn () => $this->maps()->saveVaultMap(uid: 'ruben', passworkVaultId: 'v1', map: ['teamFolderId' => 'nope']))->getStatus());
	}

	public function testAfterStopTheMappingIsKeptAsItIsButStaysReadable(): void {
		$this->owner(stopped: true);
		$this->vaultMaps->expects(self::never())->method('insert');
		$this->vaultMaps->expects(self::never())->method('update');
		$this->itemMaps->expects(self::never())->method('insert');
		$this->vaultMaps->method('findAllMaps')->willReturn([]);

		self::assertSame(409, $this->refusal(fn () => $this->maps()->saveVaultMap(uid: 'ruben', passworkVaultId: 'v1', map: ['teamFolderId' => 'tf1']))->getStatus());
		self::assertSame(409, $this->refusal(fn () => $this->maps()->saveItemMap(uid: 'ruben', passworkItemId: 'i1', item: []))->getStatus());
		self::assertSame([], $this->maps()->vaultMaps(uid: 'ruben'));
	}

	public function testAnItemMapIsWrittenWithItsAttachmentPairs(): void {
		$this->owner();
		$this->vaultMaps->method('findById')->willReturn(new PassworkVaultMap());
		$this->itemMaps->method('findByPassworkItem')->willThrowException(new DoesNotExistException('none'));

		$map = $this->maps()->saveItemMap(uid: 'ruben', passworkItemId: 'i1', item: [
			'vaultMapId' => 'm1', 'secretId' => 's1', 'fingerprint' => str_repeat('a', 64),
			'attachments' => [['passwork' => 'pa1', 'keepiq' => 'ka1']],
		]);

		self::assertSame(['i1', 'm1', 's1'], [$map->getPassworkItemId(), $map->getVaultMapId(), $map->getSecretId()]);
		self::assertSame([['passwork' => 'pa1', 'keepiq' => 'ka1']], $map->attachmentPairs());
		self::assertNotNull($map->getLastRunAt());
	}

	public function testARewriteOfAKnownItemUpdatesIt(): void {
		$this->owner();
		$this->vaultMaps->method('findById')->willReturn(new PassworkVaultMap());
		$existing = new PassworkItemMap();
		$existing->setId('x1');
		$this->itemMaps->method('findByPassworkItem')->willReturn($existing);
		$this->itemMaps->expects(self::never())->method('insert');
		$this->itemMaps->expects(self::once())->method('update');

		$map = $this->maps()->saveItemMap(uid: 'ruben', passworkItemId: 'i1', item: ['vaultMapId' => 'm1', 'secretId' => 's2', 'fingerprint' => 'f2']);

		self::assertSame(['x1', 's2', 'f2', null], [$map->getId(), $map->getSecretId(), $map->getFingerprint(), $map->getAttachments()]);
	}

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function badItems(): array {
		return [
			'no secret' => [['vaultMapId' => 'm1', 'fingerprint' => 'f'], 'secretId'],
			'no fingerprint' => [['vaultMapId' => 'm1', 'secretId' => 's'], 'fingerprint'],
			'spaces in an id' => [['vaultMapId' => 'm1', 'secretId' => 'a b', 'fingerprint' => 'f'], 'secretId'],
			'attachments as map' => [['vaultMapId' => 'm1', 'secretId' => 's', 'fingerprint' => 'f', 'attachments' => ['pa1' => 'ka1']], 'attachments'],
			'half a pair' => [['vaultMapId' => 'm1', 'secretId' => 's', 'fingerprint' => 'f', 'attachments' => [['passwork' => 'pa1']]], 'attachments'],
			'a pair that is no pair' => [['vaultMapId' => 'm1', 'secretId' => 's', 'fingerprint' => 'f', 'attachments' => ['pa1']], 'attachments'],
		];
	}

	#[DataProvider('badItems')]
	public function testABadItemIsRefusedWith400(array $item, string $field): void {
		$this->owner();
		$this->vaultMaps->method('findById')->willReturn(new PassworkVaultMap());
		$this->itemMaps->expects(self::never())->method('insert');

		$refusal = $this->refusal(fn () => $this->maps()->saveItemMap(uid: 'ruben', passworkItemId: 'i1', item: $item));

		self::assertSame([400, $field], [$refusal->getStatus(), $refusal->getCheck()]);
	}

	public function testAnOwnerReadsTheItemMapsOfAKnownVaultMap(): void {
		$this->owner();
		$this->vaultMaps->method('findById')->willReturn(new PassworkVaultMap());
		$row = new PassworkItemMap();
		$row->setId('x1');
		$this->itemMaps->expects(self::once())->method('findByVaultMap')->with('m1')->willReturn([$row]);

		self::assertSame([$row], $this->maps()->itemMaps(uid: 'ruben', vaultMapId: 'm1'));
	}

	public function testAnItemOfAnUnknownVaultMapIs404(): void {
		$this->owner();
		$this->vaultMaps->method('findById')->willThrowException(new DoesNotExistException('none'));

		self::assertSame(404, $this->refusal(fn () => $this->maps()->itemMaps(uid: 'ruben', vaultMapId: 'gone'))->getStatus());
	}

	/**
	 * The origin lookup skips empty ids and asks the mapper once; with no ids it asks nothing.
	 *
	 * @spec openspec/changes/passwork-sync/tasks.md#4.2
	 */
	public function testSyncedAtAsksTheMapperOnceForThePage(): void {
		$this->itemMaps->expects($this->once())->method('syncedAtBySecret')->with(['s1', 's2'])
			->willReturn(['s2' => '2026-12-19T14:02:00+00:00']);

		self::assertSame(['s2' => '2026-12-19T14:02:00+00:00'], $this->maps()->syncedAtBySecret(secretIds: ['s1', '', 's2']));
	}

	/**
	 * A page without ids makes no query.
	 *
	 * @spec openspec/changes/passwork-sync/tasks.md#4.2
	 */
	public function testSyncedAtWithoutIdsMakesNoQuery(): void {
		$this->itemMaps->expects($this->never())->method('syncedAtBySecret');

		self::assertSame([], $this->maps()->syncedAtBySecret(secretIds: ['']));
	}

	/**
	 * Only the rows that came from Passwork get `passworkSyncedAt`.
	 *
	 * @spec openspec/changes/passwork-sync/tasks.md#4.2
	 */
	public function testWithOriginMarksOnlyTheSyncedRows(): void {
		$this->itemMaps->method('syncedAtBySecret')->willReturn(['s2' => '2026-12-19T14:02:00+00:00']);

		self::assertSame(
			[['id' => 's1'], ['id' => 's2', 'passworkSyncedAt' => '2026-12-19T14:02:00+00:00']],
			$this->maps()->withOrigin(items: [['id' => 's1'], ['id' => 's2']])
		);
	}
}
