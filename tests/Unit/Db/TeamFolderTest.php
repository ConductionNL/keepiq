<?php

/**
 * Unit tests for the TeamFolder entity.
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

use DateTime;
use OCA\Keepiq\Db\TeamFolder;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Keepiq\Db\TeamFolder
 */
class TeamFolderTest extends TestCase {

	/**
	 * A new team folder serializes with empty identifiers and no dates.
	 *
	 * @return void
	 */
	public function testANewTeamFolderSerializesEmpty(): void {
		$json = (new TeamFolder())->jsonSerialize();

		$this->assertSame('', $json['folderId']);
		$this->assertSame('', $json['ownerId']);
		$this->assertNull($json['createdAt']);
		$this->assertNull($json['updatedAt']);
	}//end testANewTeamFolderSerializesEmpty()

	/**
	 * What is set on the entity is serialized, with dates in ISO 8601 form.
	 *
	 * @return void
	 */
	public function testSetValuesAreSerialized(): void {
		$folder = new TeamFolder();
		$folder->setId('team-1');
		$folder->setFolderId('folder-9');
		$folder->setOwnerId('alice');
		$folder->setCreatedAt(new DateTime('2026-12-01T09:00:00+00:00'));
		$folder->setUpdatedAt(new DateTime('2026-12-02T10:30:00+00:00'));

		$this->assertSame(
			[
				'id' => 'team-1',
				'folderId' => 'folder-9',
				'ownerId' => 'alice',
				'createdAt' => '2026-12-01T09:00:00+00:00',
				'updatedAt' => '2026-12-02T10:30:00+00:00',
			],
			$folder->jsonSerialize()
		);
	}//end testSetValuesAreSerialized()
}//end class
