<?php

/**
 * ShareService: the calls it hands to its collaborators, and the rollback of
 * a restriction change that fails.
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

use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Service\DirectShareRegistrar;
use OCA\Keepiq\Service\ShareAuthorizationService;
use OCA\Keepiq\Service\ShareQuarantineScanner;
use OCA\Keepiq\Service\ShareRestriction;
use OCA\Keepiq\Service\ShareRevocationService;
use OCA\Keepiq\Service\ShareService;
use OCA\Keepiq\Service\ShareSyncService;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pass-throughs reach the right collaborator with the caller's arguments and
 * return its answer; a failed restriction write is rolled back and rethrown.
 */
#[AllowMockObjectsWithoutExpectations]
class ShareServiceDelegationTest extends TestCase {

	/** @var ShareTargetMapper&MockObject */
	private ShareTargetMapper&MockObject $mapper;

	/** @var DirectShareRegistrar&MockObject */
	private DirectShareRegistrar&MockObject $registrar;

	/** @var ShareSyncService&MockObject */
	private ShareSyncService&MockObject $sync;

	/** @var ShareRevocationService&MockObject */
	private ShareRevocationService&MockObject $revocation;

	/** @var IDBConnection&MockObject */
	private IDBConnection&MockObject $db;

	/** @var ShareService */
	private ShareService $service;

	/**
	 * Build the service over mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(ShareTargetMapper::class);
		$this->registrar = $this->createMock(DirectShareRegistrar::class);
		$this->sync = $this->createMock(ShareSyncService::class);
		$this->revocation = $this->createMock(ShareRevocationService::class);
		$this->db = $this->createMock(IDBConnection::class);
		$auth = $this->createStub(ShareAuthorizationService::class);
		$auth->method('loadSecret')->willReturn(new Secret());

		$this->service = new ShareService(
			mapper: $this->mapper,
			auth: $auth,
			directRegistrar: $this->registrar,
			syncService: $this->sync,
			revocationService: $this->revocation,
			quarantineScan: $this->createStub(ShareQuarantineScanner::class),
			db: $this->db,
		);
	}//end setUp()

	/**
	 * Recipient certificates, the write context, judge-all and revoke-all are delegated.
	 *
	 * @return void
	 */
	public function testPassThroughs(): void {
		$this->registrar->expects($this->once())->method('recipientCertificates')
			->with(['bob', 'carol'])->willReturn(['bob' => 'PEM']);
		$context = ['sourceSecretId' => 's1', 'effectiveGrade' => 'edit', 'ownerCertificate' => null, 'sourceUpdatedAt' => null];
		$this->sync->expects($this->once())->method('writeContext')->with('s1', 'alice')->willReturn($context);
		$this->revocation->expects($this->once())->method('judgeAllForSecret')->with('s1');
		$this->revocation->expects($this->once())->method('revokeAllForSecret')->with('s1');

		$this->assertSame(['bob' => 'PEM'], $this->service->recipientCertificates(targetUserIds: ['bob', 'carol']));
		$this->assertSame($context, $this->service->writeContext(secretId: 's1', userId: 'alice'));
		$this->service->judgeAllForSecret(sourceSecretId: 's1');
		$this->service->revokeAllForSecret(sourceSecretId: 's1');
	}//end testPassThroughs()

	/**
	 * A restriction write that fails is rolled back and its error rethrown.
	 *
	 * @return void
	 */
	public function testAFailedRestrictionChangeIsRolledBack(): void {
		$row = new ShareTarget();
		$row->setId('row-bob');
		$row->setSourceSecretId('s1');
		$row->setTargetUserId('bob');
		$this->mapper->method('findById')->willReturnMap([['row-bob', $row]]);
		$failure = new RuntimeException('write failed');
		$this->mapper->method('update')->willThrowException($failure);
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		try {
			$this->service->updateRestriction(shareId: 'row-bob', restriction: new ShareRestriction(useOnly: true), userId: 'alice');
			$this->fail('The failure must surface');
		} catch (RuntimeException $exception) {
			$this->assertSame($failure, $exception);
		}
	}//end testAFailedRestrictionChangeIsRolledBack()
}//end class
