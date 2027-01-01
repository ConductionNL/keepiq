<?php

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use OCA\Keepiq\Db\AuditEntry;
use OCA\Keepiq\Db\AuditEntryMapper;
use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\LinkShareStatusReader;
use OCA\Keepiq\Service\ShareAuthorizationService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * keepiq-share-sender REQ-KSS-003: the status chain of an item's link shares.
 */
#[AllowMockObjectsWithoutExpectations]
class LinkShareStatusReaderTest extends TestCase {
	private $auth;
	private $mapper;
	private $audit;

	protected function setUp(): void {
		$this->auth = $this->createMock(ShareAuthorizationService::class);
		$this->mapper = $this->createMock(LinkShareMapper::class);
		$this->audit = $this->createMock(AuditEntryMapper::class);
	}

	private function reader(): LinkShareStatusReader {
		return new LinkShareStatusReader($this->auth, $this->mapper, $this->audit);
	}

	private function entry(string $type, string $id, string $at, ?array $metadata = null): AuditEntry {
		$entry = new AuditEntry();
		$entry->setEventType($type);
		$entry->setObjectType('link_share');
		$entry->setObjectId($id);
		$entry->setActorId('mila');
		$entry->setOccurredAt(new DateTime($at));
		$entry->setMetadata($metadata === null ? null : json_encode($metadata));
		return $entry;
	}

	private function row(string $id, ?DateTime $expiresAt = null): LinkShare {
		$share = new LinkShare();
		$share->setId($id);
		$share->setSecretId('s1');
		$share->setEncryptedSecretSnapshot('blob');
		$share->setCreatedBy('mila');
		$share->setCreatedAt(new DateTime('2026-12-14T10:00:00Z'));
		$share->setExpiresAt($expiresAt);
		$share->setRecipientName('Fatima');
		return $share;
	}

	/**
	 * @param array<string, AuditEntry[]> $trails
	 */
	private function trails(array $trails): void {
		$this->audit->method('findByObject')
			->willReturnCallback(static fn (string $type, string $id) => ($trails[$id] ?? []));
	}

	public function testAShareThatWasOpenedButNotShown(): void {
		$this->mapper->method('findBySecretId')->willReturn([$this->row('l1', new DateTime('+7 days'))]);
		$this->audit->method('findFiltered')->willReturnMap([[['eventType' => AuditEventTypes::LINK_SHARE_CREATED, 'objectType' => 'link_share', 'metadataContains' => '"secretId":"s1"'], 100, [$this->entry(AuditEventTypes::LINK_SHARE_CREATED, 'l1', '2026-12-14T10:00:00Z', ['secretId' => 's1'])]]]);
		$this->trails(['l1' => [
			$this->entry(AuditEventTypes::LINK_SHARE_OPENED, 'l1', '2026-12-14T11:00:00Z'),
			$this->entry(AuditEventTypes::LINK_SHARE_CREATED, 'l1', '2026-12-14T10:00:00Z'),
		]]);

		[$share] = $this->reader()->forSecret('s1', 'mila');

		$this->assertSame('Fatima', $share['recipientName']);
		$this->assertNotNull($share['steps']['verstuurd']);
		$this->assertNotNull($share['steps']['geopend']);
		$this->assertNull($share['steps']['getoond']);
		$this->assertNull($share['steps']['bevestigd']);
		$this->assertSame('open', $share['state']);
	}

	public function testARevokedShareIsStillListedAsIngetrokken(): void {
		// The row is deleted on revoke; the audit trail still names it.
		$this->mapper->method('findBySecretId')->willReturn([]);
		$this->audit->method('findFiltered')
			->willReturn([$this->entry(AuditEventTypes::LINK_SHARE_CREATED, 'l2', '2026-12-13T10:00:00Z', ['secretId' => 's1'])]);
		$this->trails(['l2' => [$this->entry(AuditEventTypes::LINK_SHARE_REVOKED, 'l2', '2026-12-13T12:00:00Z')]]);

		[$share] = $this->reader()->forSecret('s1', 'mila');

		$this->assertFalse($share['live']);
		$this->assertSame('ingetrokken', $share['state']);
		$this->assertSame('mila', $share['createdBy']);
	}

	public function testAShareShownAndConfirmedIsAfgerond(): void {
		$this->mapper->method('findBySecretId')->willReturn([]);
		$this->audit->method('findFiltered')
			->willReturn([$this->entry(AuditEventTypes::LINK_SHARE_CREATED, 'l3', '2026-12-13T10:00:00Z', ['secretId' => 's1'])]);
		$this->trails(['l3' => [
			$this->entry(AuditEventTypes::LINK_SHARE_CONFIRMED, 'l3', '2026-12-13T11:02:00Z'),
			$this->entry(AuditEventTypes::LINK_SHARE_ACCESSED, 'l3', '2026-12-13T11:01:00Z'),
			$this->entry(AuditEventTypes::LINK_SHARE_OPENED, 'l3', '2026-12-13T11:00:00Z'),
		]]);

		[$share] = $this->reader()->forSecret('s1', 'mila');

		$this->assertSame('afgerond', $share['state']);
		$this->assertStringStartsWith('2026-12-13T11:02', $share['steps']['bevestigd']);
	}

	public function testABurntShareWaitingForItsConfirmIsAfgerond(): void {
		// The serve that used up the link burnt the row (REQ-KSR-006): it
		// still exists for the confirm, but its views are used up.
		$burnt = $this->row('l5', new DateTime('+1 day'));
		$burnt->setUsageLimit(1);
		$burnt->setUsageCount(1);
		$burnt->setEncryptedSecretSnapshot('');
		$this->mapper->method('findBySecretId')->willReturn([$burnt]);
		$this->audit->method('findFiltered')
			->willReturn([$this->entry(AuditEventTypes::LINK_SHARE_CREATED, 'l5', '2026-12-13T10:00:00Z', ['secretId' => 's1', 'expiresAt' => '2026-12-20T10:00:00Z'])]);
		$this->trails(['l5' => [$this->entry(AuditEventTypes::LINK_SHARE_ACCESSED, 'l5', '2026-12-13T11:01:00Z')]]);

		[$share] = $this->reader()->forSecret('s1', 'mila');

		$this->assertFalse($share['live']);
		$this->assertSame('afgerond', $share['state']);
		$this->assertStringStartsWith('2026-12-20T10:00', $share['expiresAt']);
	}

	public function testAnExpiryThatCannotBeReadIsReportedAsNone(): void {
		$cases = [
			'none recorded' => json_encode(['secretId' => 's1']),
			'blank' => json_encode(['secretId' => 's1', 'expiresAt' => '']),
			'not a string' => json_encode(['secretId' => 's1', 'expiresAt' => 123]),
			'not a date' => json_encode(['secretId' => 's1', 'expiresAt' => 'not a date at all']),
			'metadata is not an object' => json_encode('2026-12-20T10:00:00Z'),
		];

		foreach ($cases as $label => $metadata) {
			$created = $this->entry(AuditEventTypes::LINK_SHARE_CREATED, 'l5', '2026-12-13T10:00:00Z');
			$created->setMetadata($metadata);
			$burnt = $this->row('l5');
			$burnt->setUsageLimit(1);
			$burnt->setUsageCount(1);
			$burnt->setEncryptedSecretSnapshot('');

			$this->mapper = $this->createMock(LinkShareMapper::class);
			$this->audit = $this->createMock(AuditEntryMapper::class);
			$this->mapper->method('findBySecretId')->willReturn([$burnt]);
			$this->audit->method('findFiltered')->willReturn([$created]);
			$this->trails(['l5' => [$this->entry(AuditEventTypes::LINK_SHARE_ACCESSED, 'l5', '2026-12-13T11:01:00Z')]]);

			[$share] = $this->reader()->forSecret('s1', 'mila');

			$this->assertNull($share['expiresAt'], $label);
		}
	}

	public function testAnExpiredLiveShareIsVerlopen(): void {
		$this->mapper->method('findBySecretId')->willReturn([$this->row('l4', new DateTime('-1 hour'))]);
		$this->audit->method('findFiltered')->willReturn([]);
		$this->trails([]);

		[$share] = $this->reader()->forSecret('s1', 'mila');

		// A live share with no creation entry (made before it named its item) is still listed.
		$this->assertSame('l4', $share['id']);
		$this->assertSame('verlopen', $share['state']);
	}

	public function testTheEarliestMomentOfAStepWins(): void {
		$this->mapper->method('findBySecretId')->willReturn([$this->row('l5', new DateTime('+1 day'))]);
		$this->audit->method('findFiltered')->willReturn([]);
		$this->trails(['l5' => [
			$this->entry(AuditEventTypes::LINK_SHARE_OPENED, 'l5', '2026-12-14T13:00:00Z'),
			$this->entry(AuditEventTypes::LINK_SHARE_OPENED, 'l5', '2026-12-14T12:00:00Z'),
		]]);

		[$share] = $this->reader()->forSecret('s1', 'mila');

		$this->assertStringStartsWith('2026-12-14T12:00', $share['steps']['geopend']);
	}

	public function testAUserWhoMayNotShareTheItemGetsNotFound(): void {
		$this->auth->method('assertMayReshare')->willThrowException(new \InvalidArgumentException('use-only copy'));
		$this->mapper->expects($this->never())->method('findBySecretId');
		$this->audit->expects($this->never())->method('findFiltered');

		$this->expectException(DoesNotExistException::class);
		$this->reader()->forSecret('s1', 'eve');
	}
}
