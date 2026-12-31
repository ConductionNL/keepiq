<?php

/**
 * Unit tests for ShareRowJudge on a copy id that names no copy, and for RecoveryEnrolmentService::isSuiteEnrolled.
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
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Service\ShareQuarantineScanner;
use OCA\Keepiq\Service\ShareRowJudge;
use OCA\Keepiq\Service\ShareRowVerdict;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A copy id naming no copy is judged to have no row, without a row lookup.
 */
#[CoversClass(ShareRowJudge::class)]
#[UsesClass(ShareRowVerdict::class)]
final class ShareRowJudgeMissingCopyTest extends TestCase {
	/**
	 * A missing copy has no row.
	 *
	 * @return void
	 */
	public function testAMissingCopyIdHasNoRow(): void {
		$secrets = $this->createMock(SecretMapper::class);
		$secrets->expects($this->once())->method('findById')->with('copy-gone')->willThrowException(new DoesNotExistException('gone'));
		$targets = $this->createMock(ShareTargetMapper::class);
		$targets->expects($this->never())->method('findByRecipientSecret');

		$judge = new ShareRowJudge(targets: $targets, secrets: $secrets, scanner: $this->createStub(ShareQuarantineScanner::class));

		$verdict = $judge->forCopyId(copyId: 'copy-gone');
		$this->assertSame(expected: ShareRowVerdict::NONE, actual: $verdict->state);
		$this->assertNull($verdict->row);
	}//end testAMissingCopyIdHasNoRow()
}//end class
