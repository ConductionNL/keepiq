<?php

/**
 * Unit tests for RotationRequestMapper queries.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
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

namespace OCA\Keepiq\Tests\Unit\Db;

use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Tests\Support\RecordingDatabase;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The rotation request lookups, the reference counter and the delete.
 */
#[CoversClass(RotationRequestMapper::class)]
#[UsesClass(RotationRequest::class)]
#[AllowMockObjectsWithoutExpectations]
class RotationRequestMapperQueriesTest extends TestCase {
	use RecordingDatabase;

	/**
	 * The mapper over a recording connection.
	 *
	 * @return RotationRequestMapper
	 */
	private function mapper(): RotationRequestMapper {
		return new RotationRequestMapper($this->recordingConnection());
	}//end mapper()

	/**
	 * A row of a request.
	 *
	 * @param string $id The request id
	 *
	 * @return array<string, string>
	 */
	private function row(string $id): array {
		return ['id' => $id, 'item_id' => 'i-1', 'state' => 'open'];
	}//end row()

	/**
	 * A request is found by id, and a missing one throws.
	 *
	 * @return void
	 */
	public function testFindByIdHydratesOrThrows(): void {
		$mapper = $this->mapper();
		$this->queueRows([$this->row('r-1')]);

		$this->assertSame('r-1', $mapper->findById('r-1')->getId());

		$this->expectException(DoesNotExistException::class);
		$mapper->findById('gone');
	}//end testFindByIdHydratesOrThrows()

	/**
	 * The item lookups skip the query for no items, and the open one filters on the open states.
	 *
	 * @return void
	 */
	public function testItemLookups(): void {
		$mapper = $this->mapper();
		$this->assertSame([], $mapper->findOpenByItemIds([]));
		$this->assertSame([], $mapper->findByItemIds([]));
		$this->assertSame(0, $mapper->deleteByItemIds([]));

		$this->queueRows([$this->row('r-1')]);
		$this->queueRows([$this->row('r-2')]);
		$this->assertSame('r-1', $mapper->findOpenByItemIds(['i-1', 'i-1'])[0]->getId());
		$this->assertSame('r-2', $mapper->findByItemIds(['i-1'])[0]->getId());

		$this->assertSame(['i-1'], array_values($this->paramsOf(0)[':p0']));
		$this->assertSame(RotationRequestMapper::OPEN_STATES, $this->paramsOf(0)[':p1']);
		$this->assertContains('orderBy(created_at, DESC)', $this->opsOf(1));
	}//end testItemLookups()

	/**
	 * The follow-up lookup answers the request, or null.
	 *
	 * @return void
	 */
	public function testFindHandedOverByFollowUp(): void {
		$mapper = $this->mapper();
		$this->queueRows([$this->row('r-1')]);

		$this->assertSame('r-1', $mapper->findHandedOverByFollowUp('h-2')->getId());
		$this->assertSame(['h-2', 'handed_over'], array_values($this->paramsOf(0)));
		$this->assertNull($mapper->findHandedOverByFollowUp('h-3'));
	}//end testFindHandedOverByFollowUp()

	/**
	 * Requests by state come newest first.
	 *
	 * @return void
	 */
	public function testFindByStates(): void {
		$mapper = $this->mapper();
		$this->queueRows([$this->row('r-1')]);

		$this->assertCount(1, $mapper->findByStates(['open']));
		$this->assertContains('orderBy(created_at, DESC)', $this->opsOf(0));
	}//end testFindByStates()

	/**
	 * The reference counter counts the references under a prefix.
	 *
	 * @return void
	 */
	public function testCountWithPrefix(): void {
		$mapper = $this->mapper();
		$this->queueRows([['n' => '4']]);

		$this->assertSame(4, $mapper->countWithPrefix('RV-2026-'));
		$this->assertSame('RV-2026-%', array_values($this->paramsOf(0))[0]);
	}//end testCountWithPrefix()

	/**
	 * Deleting by items runs one statement, and the subject lookup matches requester or notified.
	 *
	 * @return void
	 */
	public function testDeleteAndFindNamingSubject(): void {
		$mapper = $this->mapper();
		$this->affected = [2];
		$this->queueRows([$this->row('r-1')]);

		$this->assertSame(2, $mapper->deleteByItemIds(['i-1']));
		$this->assertSame('r-1', $mapper->findNamingSubject('portal:a')[0]->getId());
		$this->assertSame(['portal:a', '%portal:a%'], array_values($this->paramsOf(1)));
	}//end testDeleteAndFindNamingSubject()
}//end class
