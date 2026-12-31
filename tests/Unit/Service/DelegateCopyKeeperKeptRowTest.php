<?php

/**
 * Unit tests for the rows DelegateCopyKeeper keeps, and the ones it leaves.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Service\DelegateCopyKeeper;
use OCA\Keepiq\Service\ShareGrantReader;
use OCA\Keepiq\Service\ShareRestriction;
use OCA\Keepiq\Service\ShareRowJudge;
use OCA\Keepiq\Service\ShareRowVerdict;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A delegate's row is kept as a direct share only when nothing limits the copy.
 */
#[AllowMockObjectsWithoutExpectations]
class DelegateCopyKeeperKeptRowTest extends TestCase {

	/** @var ShareRowJudge&MockObject */
	private ShareRowJudge $judge;

	/** @var SecretMapper&MockObject */
	private SecretMapper $secrets;

	/** @var ShareTargetMapper&MockObject */
	private ShareTargetMapper $shares;

	/** @var ShareGrantReader&MockObject */
	private ShareGrantReader $grants;

	/**
	 * Fresh doubles; the copy is unlimited and no grant restricts it.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->judge = $this->createMock(ShareRowJudge::class);
		$this->secrets = $this->createMock(SecretMapper::class);
		$this->secrets->method('findById')->willReturn(new Secret());
		$this->shares = $this->createMock(ShareTargetMapper::class);
		$this->grants = $this->createMock(ShareGrantReader::class);
		$this->grants->method('grantsFor')->willReturn([new ShareRestriction()]);
	}//end setUp()

	/**
	 * The keeper under test, whose judge trusts the given row for bob.
	 *
	 * @param ShareTarget|null $row The row the judge trusts, null for none
	 *
	 * @return DelegateCopyKeeper
	 */
	private function keeperTrusting(?ShareTarget $row): DelegateCopyKeeper {
		$this->judge->method('forPair')->willReturn(
			new ShareRowVerdict(state: ($row === null ? ShareRowVerdict::NONE : ShareRowVerdict::TRUSTED), row: $row)
		);

		return new DelegateCopyKeeper(
			rowJudge: $this->judge,
			grants: $this->grants,
			secretMapper: $this->secrets,
			shareMapper: $this->shares,
		);
	}//end keeperTrusting()

	/**
	 * A trusted row that came through a group share and a team folder.
	 *
	 * @param string $createdBy Who made it
	 *
	 * @return ShareTarget
	 */
	private function row(string $createdBy): ShareTarget {
		$row = new ShareTarget();
		$row->setId('st-1');
		$row->setSecretId('copy-1');
		$row->setGroupShareId('gs-1');
		$row->setTeamFolderId('tf-1');
		$row->setCreatedBy($createdBy);
		return $row;
	}//end row()

	/**
	 * Nothing is kept when no delegate took the secret, and nothing is read.
	 *
	 * @return void
	 */
	public function testNoDelegateKeepsNothing(): void {
		$this->judge->expects($this->never())->method('forPair');
		$this->shares->expects($this->never())->method('update');

		$keeper = $this->keeperTrusting(row: null);

		$this->assertNull($keeper->keptRow(secretId: 'src-1', fromUserId: 'alice', newOwnerId: null));
	}//end testNoDelegateKeepsNothing()

	/**
	 * Without a trusted row for the delegate nothing is kept or written.
	 *
	 * @return void
	 */
	public function testNoTrustedRowKeepsNothing(): void {
		$this->shares->expects($this->never())->method('update');

		$keeper = $this->keeperTrusting(row: null);

		$this->assertNull($keeper->keptRow(secretId: 'src-1', fromUserId: 'alice', newOwnerId: 'bob'));
	}//end testNoTrustedRowKeepsNothing()

	/**
	 * Each way the copy can be limited leaves the row alone.
	 *
	 * @return void
	 */
	public function testAnyLimitOnTheCopyLeavesTheRowAlone(): void {
		$useOnlyRow = $this->row(createdBy: 'alice');
		$useOnlyRow->setUseOnly(true);
		$expiringRow = $this->row(createdBy: 'alice');
		$expiringRow->setExpiresAt(new DateTime('+1 day'));
		$restrictedCopy = new Secret();
		$restrictedCopy->setUseOnly(true);

		$this->shares->expects($this->never())->method('update');

		$this->assertNull($this->keeperTrusting(row: $useOnlyRow)->keptRow(secretId: 'src-1', fromUserId: 'alice', newOwnerId: 'bob'));

		$this->setUp();
		$this->shares->expects($this->never())->method('update');
		$this->assertNull($this->keeperTrusting(row: $expiringRow)->keptRow(secretId: 'src-1', fromUserId: 'alice', newOwnerId: 'bob'));

		$this->setUp();
		$this->secrets = $this->createMock(SecretMapper::class);
		$this->secrets->method('findById')->willReturn($restrictedCopy);
		$this->shares->expects($this->never())->method('update');
		$this->assertNull($this->keeperTrusting(row: $this->row(createdBy: 'alice'))->keptRow(secretId: 'src-1', fromUserId: 'alice', newOwnerId: 'bob'));
	}//end testAnyLimitOnTheCopyLeavesTheRowAlone()

	/**
	 * One restricted grant among unlimited ones is enough to leave the row alone.
	 *
	 * @return void
	 */
	public function testOneRestrictedGrantLeavesTheRowAlone(): void {
		$this->grants = $this->createMock(ShareGrantReader::class);
		$this->grants->method('grantsFor')->willReturn([new ShareRestriction(), new ShareRestriction(useOnly: true)]);
		$this->shares->expects($this->never())->method('update');

		$keeper = $this->keeperTrusting(row: $this->row(createdBy: 'alice'));

		$this->assertNull($keeper->keptRow(secretId: 'src-1', fromUserId: 'alice', newOwnerId: 'bob'));
	}//end testOneRestrictedGrantLeavesTheRowAlone()

	/**
	 * An unlimited row stands as a direct share, and names the deleted-account marker as its maker.
	 *
	 * @return void
	 */
	public function testAnUnlimitedRowIsDetachedAndLosesItsDeletedMaker(): void {
		$row = $this->row(createdBy: 'alice');
		$this->shares->expects($this->once())->method('update')->with($this->identicalTo($row));

		$kept = $this->keeperTrusting(row: $row)->keptRow(secretId: 'src-1', fromUserId: 'alice', newOwnerId: 'bob');

		$this->assertSame($row, $kept);
		$this->assertNull($row->getGroupShareId());
		$this->assertNull($row->getTeamFolderId());
		$this->assertSame(LinkShareMapper::DELETED_ACCOUNT_MARKER, $row->getCreatedBy());
	}//end testAnUnlimitedRowIsDetachedAndLosesItsDeletedMaker()

	/**
	 * A row someone else made keeps its maker.
	 *
	 * @return void
	 */
	public function testARowMadeBySomeoneElseKeepsItsMaker(): void {
		$row = $this->row(createdBy: 'carol');

		$this->keeperTrusting(row: $row)->keptRow(secretId: 'src-1', fromUserId: 'alice', newOwnerId: 'bob');

		$this->assertSame('carol', $row->getCreatedBy());
		$this->assertNull($row->getGroupShareId());
	}//end testARowMadeBySomeoneElseKeepsItsMaker()
}//end class
