<?php

/**
 * Unit tests for the HandoverMapper queries.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\FindsByStringId;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Tests\Support\RecordingDatabase;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;

/**
 * The SQL each HandoverMapper query builds, and what it hands back.
 */
#[CoversClass(HandoverMapper::class)]
#[UsesClass(Handover::class)]
#[UsesTrait(FindsByStringId::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
class HandoverMapperQueriesTest extends TestCase {
	use RecordingDatabase;

	/**
	 * The mapper over the recording connection.
	 *
	 * @return HandoverMapper
	 */
	private function mapper(): HandoverMapper {
		return new HandoverMapper($this->recordingConnection());
	}//end mapper()

	/**
	 * findById selects the handover by id and hydrates it.
	 *
	 * @return void
	 */
	public function testFindByIdHydratesTheRow(): void {
		$this->queueRows([['id' => 'h1', 'client_organisation_id' => 'c1']]);

		$handover = $this->mapper()->findById(id: 'h1');

		$this->assertInstanceOf(Handover::class, $handover);
		$this->assertSame('c1', $handover->getClientOrganisationId());
		$this->assertSame(['select(*)', 'from(keepiq_handovers)', 'where(eq(id, :p0))'], $this->opsOf(0));
		$this->assertSame([':p0' => 'h1'], $this->paramsOf(0));
	}//end testFindByIdHydratesTheRow()

	/**
	 * A missing id throws DoesNotExistException.
	 *
	 * @return void
	 */
	public function testFindByIdThrowsWhenMissing(): void {
		$this->expectException(DoesNotExistException::class);

		$this->mapper()->findById(id: 'missing');
	}//end testFindByIdThrowsWhenMissing()

	/**
	 * No ids means no query and an empty map.
	 *
	 * @return void
	 */
	public function testFindByIdsWithoutIdsRunsNoQuery(): void {
		$this->assertSame([], $this->mapper()->findByIds(ids: []));
		$this->assertSame([], $this->queries);
	}//end testFindByIdsWithoutIdsRunsNoQuery()

	/**
	 * Handovers come back keyed by id, and a repeated id is asked for once.
	 *
	 * @return void
	 */
	public function testFindByIdsKeysTheRowsById(): void {
		$this->queueRows([['id' => 'h2'], ['id' => 'h1']]);

		$byId = $this->mapper()->findByIds(ids: ['h1', 'h2', 'h1']);

		$this->assertSame(['h2', 'h1'], array_keys($byId));
		$this->assertSame('h1', $byId['h1']->getId());
		$this->assertSame('where(in(id, :p0))', $this->opsOf(0)[2]);
		$this->assertSame([':p0' => ['h1', 'h2']], $this->paramsOf(0));
	}//end testFindByIdsKeysTheRowsById()

	/**
	 * The client listing filters on the client organisation, newest first.
	 *
	 * @return void
	 */
	public function testFindByClientFiltersOnTheClientNewestFirst(): void {
		$this->queueRows([['id' => 'h3', 'client_organisation_id' => 'c9']]);

		$rows = $this->mapper()->findByClient(clientOrganisationId: 'c9');

		$this->assertCount(1, $rows);
		$this->assertSame('h3', $rows[0]->getId());
		$this->assertSame(
			['select(*)', 'from(keepiq_handovers)', 'where(eq(client_organisation_id, :p0))', 'orderBy(created_at, DESC)'],
			$this->opsOf(0)
		);
		$this->assertSame([':p0' => 'c9'], $this->paramsOf(0));
	}//end testFindByClientFiltersOnTheClientNewestFirst()

	/**
	 * Created-since keeps handovers on or after the moment, newest first.
	 *
	 * @return void
	 */
	public function testFindCreatedSinceIsInclusiveAndNewestFirst(): void {
		$since = new DateTime('2026-12-01T00:00:00+00:00');

		$this->mapper()->findCreatedSince(since: $since);

		$this->assertSame(
			['select(*)', 'from(keepiq_handovers)', 'where(gte(created_at, :p0))', 'orderBy(created_at, DESC)'],
			$this->opsOf(0)
		);
		$this->assertSame($since, $this->paramsOf(0)[':p0']);
	}//end testFindCreatedSinceIsInclusiveAndNewestFirst()

	/**
	 * Created-before keeps strictly older handovers, oldest first, capped at the batch size.
	 *
	 * @return void
	 */
	public function testFindCreatedBeforeIsStrictOldestFirstAndLimited(): void {
		$before = new DateTime('2026-06-01T00:00:00+00:00');

		$this->mapper()->findCreatedBefore(before: $before, limit: 50);

		$this->assertSame(
			['select(*)', 'from(keepiq_handovers)', 'where(lt(created_at, :p0))', 'orderBy(created_at, ASC)', 'setMaxResults(50)'],
			$this->opsOf(0)
		);
		$this->assertSame($before, $this->paramsOf(0)[':p0']);
	}//end testFindCreatedBeforeIsStrictOldestFirstAndLimited()

	/**
	 * Naming-a-subject searches the recipients column with a LIKE.
	 *
	 * @return void
	 */
	public function testFindNamingSubjectSearchesTheRecipients(): void {
		$this->queueRows([['id' => 'h4', 'recipients' => '["subj-1"]']]);

		$rows = $this->mapper()->findNamingSubject(subjectRef: 'subj-1');

		$this->assertSame('h4', $rows[0]->getId());
		$this->assertSame(['select(*)', 'from(keepiq_handovers)', 'where(like(recipients, :p0))'], $this->opsOf(0));
		$this->assertSame([':p0' => '%subj-1%'], $this->paramsOf(0));
	}//end testFindNamingSubjectSearchesTheRecipients()
}//end class
