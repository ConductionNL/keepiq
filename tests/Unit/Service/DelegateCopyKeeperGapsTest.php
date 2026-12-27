<?php

/**
 * DelegateCopyKeeper does not keep the delegate's row when the copy it links
 * no longer exists.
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

use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Service\DelegateCopyKeeper;
use OCA\Keepiq\Service\ShareGrantReader;
use OCA\Keepiq\Service\ShareRowJudge;
use OCA\Keepiq\Service\ShareRowVerdict;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DelegateCopyKeeper::class)]
#[UsesClass(ShareRowVerdict::class)]
#[UsesClass(ShareTarget::class)]
#[UsesClass(StringPrimaryKey::class)]
class DelegateCopyKeeperGapsTest extends TestCase {
	/**
	 * A trusted row of bob whose copy has vanished is not kept, and nothing
	 * is written.
	 *
	 * @return void
	 */
	public function testARowWhoseCopyIsGoneIsNotKept(): void {
		$row = new ShareTarget();
		$row->setId('st-1');
		$row->setSecretId('copy-gone');
		$judge = $this->createMock(originalClassName: ShareRowJudge::class);
		$judge->method('forPair')->with(sourceId: 'src-1', targetUserId: 'bob')
			->willReturn(new ShareRowVerdict(state: ShareRowVerdict::TRUSTED, row: $row));
		$secrets = $this->createMock(originalClassName: SecretMapper::class);
		$secrets->expects($this->once())->method('findById')->with('copy-gone')->willThrowException(new DoesNotExistException('gone'));
		$shares = $this->createMock(originalClassName: ShareTargetMapper::class);
		$shares->expects($this->never())->method('update');
		$grants = $this->createMock(originalClassName: ShareGrantReader::class);
		$grants->expects($this->never())->method('grantsFor');

		$keeper = new DelegateCopyKeeper(rowJudge: $judge, grants: $grants, secretMapper: $secrets, shareMapper: $shares);

		$this->assertNull($keeper->keptRow(secretId: 'src-1', fromUserId: 'alice', newOwnerId: 'bob'));
	}//end testARowWhoseCopyIsGoneIsNotKept()
}//end class
