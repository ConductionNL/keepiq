<?php

/**
 * Tests for PassworkSyncWriteScope and the nameless audit entry it gives.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Passwork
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

namespace OCA\Keepiq\Tests\Unit\Service\Passwork;

use OCA\Keepiq\Db\AuditEntry;
use OCA\Keepiq\Db\AuditEntryMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\AuditService;
use OCA\Keepiq\Service\Passwork\PassworkSyncSettings;
use OCA\Keepiq\Service\Passwork\PassworkSyncWriteScope;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A sync owner's marked write is a sync write and its audit entry holds no
 * name; an unmarked write, or a marked one by anyone else, keeps its name.
 */
#[CoversClass(PassworkSyncWriteScope::class)]
#[CoversClass(AuditService::class)]
#[UsesClass(AuditEntry::class)]
#[UsesClass(AuditEvent::class)]
#[AllowMockObjectsWithoutExpectations]
class PassworkSyncWriteScopeTest extends TestCase {
	/**
	 * A scope for a request with this header value, signed in as this user.
	 *
	 * @param string $header The X-Keepiq-Sync value
	 * @param string|null $uid The signed-in user, null for nobody
	 *
	 * @return PassworkSyncWriteScope
	 */
	private function scope(string $header, ?string $uid): PassworkSyncWriteScope {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => ($name === 'X-Keepiq-Sync' ? $header : ''));
		$session = $this->createMock(IUserSession::class);
		$user = null;
		if ($uid !== null) {
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}

		$session->method('getUser')->willReturn($user);
		$settings = $this->createMock(PassworkSyncSettings::class);
		$settings->method('isSyncOwner')->willReturnCallback(static fn (string $who): bool => $who === 'alice');

		return new PassworkSyncWriteScope(request: $request, session: $session, settings: $settings);
	}//end scope()

	/**
	 * Only a sync owner's marked request is a sync write.
	 *
	 * @return void
	 */
	public function testOnlyAnOwnersMarkedRequestIsASyncWrite(): void {
		$this->assertTrue($this->scope(header: 'passwork', uid: 'alice')->isSyncWrite());
		$this->assertTrue($this->scope(header: ' Passwork ', uid: 'alice')->isSyncWrite());
		$this->assertFalse($this->scope(header: '', uid: 'alice')->isSyncWrite());
		$this->assertFalse($this->scope(header: 'other', uid: 'alice')->isSyncWrite());
		$this->assertFalse($this->scope(header: 'passwork', uid: 'bob')->isSyncWrite());
		$this->assertFalse($this->scope(header: 'passwork', uid: null)->isSyncWrite());
	}//end testOnlyAnOwnersMarkedRequestIsASyncWrite()

	/**
	 * The audit entry of a sync write holds no name; the rest of it stays.
	 *
	 * @return void
	 */
	public function testASyncWriteIsAuditedWithoutItsName(): void {
		$this->assertNull($this->recordedName(scope: $this->scope(header: 'passwork', uid: 'alice')));
	}//end testASyncWriteIsAuditedWithoutItsName()

	/**
	 * Any other write keeps its name in the audit entry.
	 *
	 * @return void
	 */
	public function testOtherWritesKeepTheirName(): void {
		$this->assertSame('pw-canary-7f3a', $this->recordedName(scope: $this->scope(header: 'passwork', uid: 'bob')));
		$this->assertSame('pw-canary-7f3a', $this->recordedName(scope: $this->scope(header: '', uid: 'alice')));
		$this->assertSame('pw-canary-7f3a', $this->recordedName(scope: null));
	}//end testOtherWritesKeepTheirName()

	/**
	 * Record a secret.created for a secret named pw-canary-7f3a and return
	 * the name the entry holds.
	 *
	 * @param PassworkSyncWriteScope|null $scope The sync write scope
	 *
	 * @return string|null
	 */
	private function recordedName(?PassworkSyncWriteScope $scope): ?string {
		$mapper = $this->createStub(AuditEntryMapper::class);
		$mapper->method('insert')->willReturnArgument(0);
		$service = new AuditService(mapper: $mapper, syncWrites: $scope);

		$entry = $service->record(
			AuditEvent::forUser(
				actorId: 'alice',
				eventType: AuditEventTypes::SECRET_CREATED,
				objectType: 'secret',
				objectId: 'sec-1',
				objectName: 'pw-canary-7f3a',
			)
		);

		$this->assertInstanceOf(AuditEntry::class, $entry);
		$this->assertSame('sec-1', $entry->getObjectId());

		return $entry->getObjectName();
	}//end recordedName()
}//end class
