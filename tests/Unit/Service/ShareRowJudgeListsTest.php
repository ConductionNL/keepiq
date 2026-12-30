<?php

/**

/**
 * ShareRowJudge: the judged lists of a source and of a target, the refusal of a received copy as a
 * share source, and the wording of a scan that is still pending.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCA\Keepiq\Service\ShareQuarantineScanner;
use OCA\Keepiq\Service\ShareRowJudge;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Bob holds V; a row `{S_a, bob, V}` names it.
 */
#[AllowMockObjectsWithoutExpectations]
class ShareRowJudgeListsTest extends TestCase {

	/**
	 * The row `{S_a, bob, V}`.
	 *
	 * @var ShareTarget
	 */
	private ShareTarget $row;

	/**
	 * Bob's secret V.
	 *
	 * @var Secret
	 */
	private Secret $copy;

	/**
	 * The share rows.
	 *
	 * @var ShareTargetMapper&MockObject
	 */
	private ShareTargetMapper&MockObject $targets;

	/**
	 * The pending scan.
	 *
	 * @var ShareQuarantineScanner&MockObject
	 */
	private ShareQuarantineScanner&MockObject $scanner;

	/**
	 * Seed the row, the copy and the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->row = new ShareTarget();
		$this->row->setId('row-V');
		$this->row->setSourceSecretId('S_a');
		$this->row->setTargetUserId('bob');
		$this->row->setSecretId('V');

		$this->copy = new Secret();
		$this->copy->setId('V');
		$this->copy->setOwnerType('user');
		$this->copy->setOwnerId('bob');

		$this->targets = $this->createMock(ShareTargetMapper::class);
		$this->scanner = $this->createMock(ShareQuarantineScanner::class);
	}//end setUp()

	/**
	 * The judge over the mocks, with V as the only secret.
	 *
	 * @return ShareRowJudge
	 */
	private function judge(): ShareRowJudge {
		$secrets = $this->createMock(SecretMapper::class);
		$secrets->method('findById')->willReturn($this->copy);

		return new ShareRowJudge(targets: $this->targets, secrets: $secrets, scanner: $this->scanner);
	}//end judge()

	/**
	 * The rows of a target are the mapper's rows, and each is judged only when asked about.
	 *
	 * @return void
	 */
	public function testTheRowsOfATargetAreJudgedWhenAsked(): void {
		$this->targets->method('findByTargetUser')->with('bob')->willReturn([$this->row]);
		$this->scanner->expects($this->once())->method('heldBack')->willReturn(ShareQuarantineScanner::HELD_UNJUDGED);

		$rows = $this->judge()->rowsOfTarget(targetUserId: 'bob');

		$this->assertSame([$this->row], $rows->all());
		$this->assertSame(ShareQuarantineScanner::HELD_UNJUDGED, $rows->verdict(row: $this->row));
	}//end testTheRowsOfATargetAreJudgedWhenAsked()

	/**
	 * A re-read of a source keeps the verdict already made for a row that is still there,
	 * so the scan is not asked again, and takes the rows as the mapper gives them now.
	 *
	 * @return void
	 */
	public function testAReReadOfASourceKeepsTheVerdictsAlreadyMade(): void {
		$later = new ShareTarget();
		$later->setId('row-later');
		$this->targets->method('findBySourceSecret')->with('S_a')->willReturnOnConsecutiveCalls([$this->row], [$this->row, $later]);
		$this->scanner->expects($this->exactly(2))->method('heldBack')->willReturn(null);
		$judge = $this->judge();

		$first = $judge->rowsOfSource(sourceId: 'S_a');
		$this->assertNull($first->verdict(row: $this->row));

		$again = $judge->rowsOfSource(sourceId: 'S_a', before: $first);
		$this->assertSame([$this->row, $later], $again->all());
		$this->assertNull($again->verdict(row: $this->row));
		$this->assertNull($again->verdict(row: $later));
	}//end testAReReadOfASourceKeepsTheVerdictsAlreadyMade()

	/**
	 * The pending-scan refusal says what waits and tells the user to check the background jobs.
	 *
	 * @return void
	 */
	public function testThePendingScanRefusalNamesTheBackgroundJobs(): void {
		$refusal = $this->judge()->scanPending(refusal: 'V waits for the scan');

		$this->assertInstanceOf(ShareScanPendingException::class, $refusal);
		$this->assertSame('V waits for the scan; ask an administrator to check that background jobs run', $refusal->getMessage());
	}//end testThePendingScanRefusalNamesTheBackgroundJobs()

	/**
	 * A trusted received copy is refused as a share source with the caller's message.
	 *
	 * @return void
	 */
	public function testAReceivedCopyIsRefusedAsAShareSource(): void {
		$this->targets->method('findByRecipientSecret')->willReturn($this->row);
		$this->scanner->method('heldBack')->willReturn(null);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('A received copy cannot be shared onward');

		$this->judge()->assertNotReceivedCopy(secret: $this->copy, pending: 'V waits', refusal: 'A received copy cannot be shared onward');
	}//end testAReceivedCopyIsRefusedAsAShareSource()

	/**
	 * A secret no row names is an original and may be shared.
	 *
	 * @return void
	 */
	public function testAnOriginalPassesTheReceivedCopyCheck(): void {
		$this->targets->method('findByRecipientSecret')->willThrowException(new DoesNotExistException('none'));

		$judge = $this->judge();
		$judge->assertNotReceivedCopy(secret: $this->copy, pending: 'V waits', refusal: 'never used');

		$this->assertFalse($judge->isReceivedCopy(secret: $this->copy, pending: 'V waits'));
	}//end testAnOriginalPassesTheReceivedCopyCheck()

	/**
	 * A row the scan cannot judge refuses with the pending message instead of guessing.
	 *
	 * @return void
	 */
	public function testARowTheScanCannotJudgeMakesTheCheckWait(): void {
		$this->targets->method('findByRecipientSecret')->willReturn($this->row);
		$this->scanner->method('heldBack')->willReturn(ShareQuarantineScanner::HELD_UNJUDGED);

		$this->expectException(ShareScanPendingException::class);
		$this->expectExceptionMessage('V waits; ask an administrator to check that background jobs run');

		$this->judge()->isReceivedCopy(secret: $this->copy, pending: 'V waits');
	}//end testARowTheScanCannotJudgeMakesTheCheckWait()
}//end class
