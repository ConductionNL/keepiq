<?php

/**
 * Database-backed tests for the share quarantine scan's candidate reader.
 *
 * The candidate filter is SQL, so these run the reader against the real
 * database inside a transaction that is rolled back. The reader reads the
 * whole table, so each test asserts only on the rows it seeded.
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
use OCA\Keepiq\Db\AuditEntry;
use OCA\Keepiq\Db\AuditEntryMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\ShareQuarantineCandidateReader;
use OCA\Keepiq\Tests\Support\ShareTargetDatabase;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The reader returns the live, unjudged rows whose copy predates the row or
 * has a `secret.created` entry, and nothing else.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-planted-share-rows-are-quarantined
 */
#[UsesClass(ShareQuarantineCandidateReader::class)]
class ShareQuarantineCandidateReaderTest extends TestCase {
	use ShareTargetDatabase;

	/**
	 * Open the rolled-back transaction, or skip without a database.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->openDatabase();
	}//end setUp()

	/**
	 * Roll back what the test wrote.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$this->closeDatabase();
		parent::tearDown();
	}//end tearDown()

	/**
	 * The reader on the open connection.
	 *
	 * @param int $pageSize Rows per page
	 *
	 * @return ShareQuarantineCandidateReader
	 */
	private function reader(int $pageSize = 500): ShareQuarantineCandidateReader {
		return new ShareQuarantineCandidateReader(db: $this->db, pageSize: $pageSize);
	}//end reader()

	/**
	 * A row on a copy older than the row is a candidate, read with every field.
	 *
	 * @return void
	 */
	public function testARowOnAnOlderCopyIsReadWithItsFields(): void {
		$victim   = $this->user('victim');
		$attacker = $this->user('attacker');
		$copy     = $this->insertSecret(ownerId: $victim, createdAt: new DateTime('2026-09-01T09:00:00+00:00'));
		$source   = $this->insertSecret(ownerId: $attacker, createdAt: new DateTime('2026-09-01T08:00:00+00:00'));
		$row      = $this->insertShareTarget(
			sourceSecretId: $source->getId(),
			targetUserId: $victim,
			secretId: $copy->getId(),
			createdBy: $attacker,
			createdAt: new DateTime('2026-09-01T10:00:00+00:00'),
		);

		$read = $this->reader()->one(id: $row->getId());

		$this->assertNotNull($read);
		$this->assertSame($row->getId(), $read['id']);
		$this->assertSame($source->getId(), $read['sourceSecretId']);
		$this->assertSame($victim, $read['targetUserId']);
		$this->assertSame($copy->getId(), $read['secretId']);
		$this->assertSame($attacker, $read['createdBy']);
		$this->assertSame('0', $read['createdAsSecret']);
		$this->assertSame('0', $read['copyUseOnly']);
		$this->assertSame('', $read['copyAccessEndsAt']);
	}//end testARowOnAnOlderCopyIsReadWithItsFields()

	/**
	 * A row minted with its copy in the same second is no candidate.
	 *
	 * @return void
	 */
	public function testAServerMintedRowIsNoCandidate(): void {
		$owner     = $this->user('owner');
		$recipient = $this->user('recipient');
		$at        = new DateTime('2026-09-01T10:00:00+00:00');
		$row       = $this->insertShareTarget(
			sourceSecretId: $this->insertSecret(ownerId: $owner, createdAt: $at)->getId(),
			targetUserId: $recipient,
			secretId: $this->insertSecret(ownerId: $recipient, createdAt: $at)->getId(),
			createdBy: $owner,
			createdAt: $at,
		);

		$this->assertNull($this->reader()->one(id: $row->getId()));
	}//end testAServerMintedRowIsNoCandidate()

	/**
	 * A same-second copy with a `secret.created` entry is a candidate flagged as created as a secret.
	 *
	 * @return void
	 */
	public function testACopyCreatedAsASecretIsACandidate(): void {
		$victim   = $this->user('victim');
		$attacker = $this->user('attacker');
		$at       = new DateTime('2026-09-01T10:00:00+00:00');
		$copy     = $this->insertSecret(ownerId: $victim, createdAt: $at);
		$entry    = new AuditEntry();
		$entry->setOccurredAt($at);
		$entry->setActorType('user');
		$entry->setActorId($victim);
		$entry->setEventType(AuditEventTypes::SECRET_CREATED);
		$entry->setObjectType('secret');
		$entry->setObjectId($copy->getId());
		$entry->setObjectName('entry');
		(new AuditEntryMapper(db: $this->db))->insert($entry);
		$row = $this->insertShareTarget(
			sourceSecretId: $this->insertSecret(ownerId: $attacker, createdAt: $at)->getId(),
			targetUserId: $victim,
			secretId: $copy->getId(),
			createdBy: $attacker,
			createdAt: $at,
		);

		$read = $this->reader()->one(id: $row->getId());

		$this->assertNotNull($read);
		$this->assertSame('1', $read['createdAsSecret']);
	}//end testACopyCreatedAsASecretIsACandidate()

	/**
	 * A quarantined row is no candidate.
	 *
	 * @return void
	 */
	public function testAQuarantinedRowIsNoCandidate(): void {
		$victim   = $this->user('victim');
		$attacker = $this->user('attacker');
		$row      = $this->insertShareTarget(
			sourceSecretId: $this->insertSecret(ownerId: $attacker, createdAt: new DateTime('2026-09-01T08:00:00+00:00'))->getId(),
			targetUserId: $victim,
			secretId: $this->insertSecret(ownerId: $victim, createdAt: new DateTime('2026-09-01T09:00:00+00:00'))->getId(),
			createdBy: $attacker,
			createdAt: new DateTime('2026-09-01T10:00:00+00:00'),
			quarantined: true,
		);

		$this->assertNull($this->reader()->one(id: $row->getId()));
	}//end testAQuarantinedRowIsNoCandidate()

	/**
	 * Pages hold at most the page size, in row id order, and start after the given id.
	 *
	 * @return void
	 */
	public function testPagesAreOrderedAndBounded(): void {
		$victim   = $this->user('victim');
		$attacker = $this->user('attacker');
		for ($i = 0; $i < 3; $i++) {
			$this->insertShareTarget(
				sourceSecretId: $this->insertSecret(ownerId: $attacker, createdAt: new DateTime('2026-09-01T08:00:00+00:00'))->getId(),
				targetUserId: $victim,
				secretId: $this->insertSecret(ownerId: $victim, createdAt: new DateTime('2026-09-01T09:00:00+00:00'))->getId(),
				createdBy: $attacker,
				createdAt: new DateTime('2026-09-01T10:00:00+00:00'),
			);
		}

		$reader = $this->reader(pageSize: 2);
		$first  = $reader->page(after: '');
		$this->assertCount(2, $first);
		$this->assertLessThan(0, strcmp($first[0]['id'], $first[1]['id']));

		$next = $reader->page(after: $first[1]['id']);
		foreach ($next as $row) {
			$this->assertGreaterThan(0, strcmp($row['id'], $first[1]['id']));
		}
	}//end testPagesAreOrderedAndBounded()
}//end class
