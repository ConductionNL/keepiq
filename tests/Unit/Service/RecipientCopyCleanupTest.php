<?php

/**
 * Unit tests for RecipientCopyCleanup: a deleted copy ends its partner shares and loses its
 * attachment grants.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-revoke-share
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\AttachmentService;
use OCA\Keepiq\Service\PartnerShareRevoker;
use OCA\Keepiq\Service\RecipientCopyCleanup;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Keepiq\Service\RecipientCopyCleanup
 */
#[AllowMockObjectsWithoutExpectations]
class RecipientCopyCleanupTest extends TestCase {

	private AttachmentService&MockObject $attachments;

	private PartnerShareRevoker&MockObject $partnerShares;

	private RecipientCopyCleanup $cleanup;

	protected function setUp(): void {
		$this->attachments   = $this->createMock(AttachmentService::class);
		$this->partnerShares = $this->createMock(PartnerShareRevoker::class);
		$this->cleanup       = new RecipientCopyCleanup(attachments: $this->attachments, partnerShares: $this->partnerShares);
	}//end setUp()

	/**
	 * The partner shares of the deleted copy are queued for ending, for that copy only.
	 *
	 * @return void
	 */
	public function testDeletingACopyQueuesItsPartnerSharesForRevocation(): void {
		$this->partnerShares->expects($this->once())->method('queueForDeletedCopy')->with('copy-1');
		$this->attachments->expects($this->never())->method('deleteGrantsForSecretCopy');

		$this->cleanup->endPartnerShares(copyId: 'copy-1');
	}//end testDeletingACopyQueuesItsPartnerSharesForRevocation()

	/**
	 * The attachment grants of the deleted copy are removed, for that copy only.
	 *
	 * @return void
	 */
	public function testDeletingACopyRemovesItsAttachmentGrants(): void {
		$this->attachments->expects($this->once())->method('deleteGrantsForSecretCopy')->with('copy-2')->willReturn(3);
		$this->partnerShares->expects($this->never())->method('queueForDeletedCopy');

		$this->cleanup->deleteAttachmentGrants(copyId: 'copy-2');
	}//end testDeletingACopyRemovesItsAttachmentGrants()

	/**
	 * A failure while ending partner shares is not swallowed, so the delete is not reported as clean.
	 *
	 * @return void
	 */
	public function testAFailureEndingPartnerSharesReachesTheCaller(): void {
		$this->partnerShares->method('queueForDeletedCopy')->willThrowException(new \RuntimeException('queue down'));

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('queue down');

		$this->cleanup->endPartnerShares(copyId: 'copy-3');
	}//end testAFailureEndingPartnerSharesReachesTheCaller()
}//end class
