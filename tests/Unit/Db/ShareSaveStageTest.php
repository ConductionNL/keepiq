<?php

/**
 * Unit tests for the ShareSaveStage entity.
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
use OCA\Keepiq\Db\ShareSaveStage;
use PHPUnit\Framework\TestCase;

/**
 * A staged share-save chunk keeps its counts as integers and its dates as dates.
 *
 * @covers \OCA\Keepiq\Db\ShareSaveStage
 * @uses   \OCA\Keepiq\Db\StringPrimaryKey
 */
class ShareSaveStageTest extends TestCase {
	/**
	 * A new chunk has empty text, zero counts and no dates.
	 *
	 * @return void
	 */
	public function testANewChunkIsEmpty(): void {
		$stage = new ShareSaveStage();

		$this->assertSame(expected: '', actual: $stage->getStageId());
		$this->assertSame(expected: '', actual: $stage->getEntries());
		$this->assertSame(expected: 0, actual: $stage->getCopyCount());
		$this->assertSame(expected: 0, actual: $stage->getFederatedCount());
		$this->assertNull(actual: $stage->getExpiresAt());
		$this->assertNull(actual: $stage->getBaseUpdatedAt());
	}//end testANewChunkIsEmpty()

	/**
	 * Values set on a chunk read back unchanged.
	 *
	 * @return void
	 */
	public function testSetValuesReadBack(): void {
		$expires = new DateTime('2026-12-30T10:00:00+00:00');
		$stage = new ShareSaveStage();
		$stage->setStageId('stage-1');
		$stage->setUserId('alice');
		$stage->setSecretId('secret-1');
		$stage->setEntries('{"copies":[]}');
		$stage->setCopyCount(3);
		$stage->setFederatedCount(1);
		$stage->setExpiresAt($expires);

		$this->assertSame(expected: 'stage-1', actual: $stage->getStageId());
		$this->assertSame(expected: 'alice', actual: $stage->getUserId());
		$this->assertSame(expected: 'secret-1', actual: $stage->getSecretId());
		$this->assertSame(expected: '{"copies":[]}', actual: $stage->getEntries());
		$this->assertSame(expected: 3, actual: $stage->getCopyCount());
		$this->assertSame(expected: 1, actual: $stage->getFederatedCount());
		$this->assertSame(expected: $expires, actual: $stage->getExpiresAt());
	}//end testSetValuesReadBack()

	/**
	 * The column types are the ones the mapper hydrates with.
	 *
	 * @return void
	 */
	public function testFieldTypes(): void {
		$types = (new ShareSaveStage())->getFieldTypes();

		$this->assertSame(expected: 'integer', actual: $types['copyCount']);
		$this->assertSame(expected: 'integer', actual: $types['federatedCount']);
		$this->assertSame(expected: 'datetime', actual: $types['expiresAt']);
		$this->assertSame(expected: 'datetime', actual: $types['baseUpdatedAt']);
		$this->assertSame(expected: 'string', actual: $types['stageId']);
	}//end testFieldTypes()
}//end class
