<?php

/**
 * Tests for SecretChildDataCleaner.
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

use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretTagMapper;
use OCA\Keepiq\Db\SecretUrlMapper;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Service\SecretChildDataCleaner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Each secret of a folder or of a departing owner has its child data purged.
 */
#[CoversClass(SecretChildDataCleaner::class)]
#[UsesClass(Secret::class)]
#[UsesClass(StringPrimaryKey::class)]
final class SecretChildDataCleanerTest extends TestCase {
	/**
	 * Every direct secret of a folder loses its tags and addresses.
	 *
	 * @return void
	 */
	public function testAFoldersSecretsArePurged(): void {
		$secrets = $this->createMock(originalClassName: SecretMapper::class);
		$secrets->expects($this->once())->method('findByFolderId')->with('fol-1')
			->willReturn([$this->secret('s-1'), $this->secret('s-2')]);
		$tags = $this->createMock(originalClassName: SecretTagMapper::class);
		$purged = [];
		$tags->expects($this->exactly(2))->method('deleteBySecret')->willReturnCallback(
			static function (string $id) use (&$purged): int {
				$purged[] = $id;
				return 1;
			}
		);
		$urls = $this->createMock(originalClassName: SecretUrlMapper::class);
		$urls->expects($this->exactly(2))->method('deleteBySecret');

		(new SecretChildDataCleaner(secretMapper: $secrets, tagMapper: $tags, urlMapper: $urls))->purgeForFolder(folderId: 'fol-1');

		$this->assertSame(['s-1', 's-2'], $purged);
	}//end testAFoldersSecretsArePurged()

	/**
	 * Without any cascade the folder's secrets are not even listed.
	 *
	 * @return void
	 */
	public function testNoCascadeListsNothing(): void {
		$secrets = $this->createMock(originalClassName: SecretMapper::class);
		$secrets->expects($this->never())->method('findByFolderId');
		$secrets->expects($this->never())->method('findAllByOwner');

		$cleaner = new SecretChildDataCleaner(secretMapper: $secrets);
		$cleaner->purgeForFolder(folderId: 'fol-1');
		$cleaner->purgeForOwnerUser(userId: 'alice');

		$this->assertFalse($cleaner->hasCascades());
	}//end testNoCascadeListsNothing()

	/**
	 * A departing owner's tags go, and then each secret they own is purged.
	 *
	 * @return void
	 */
	public function testADepartingOwnersSecretsArePurged(): void {
		$secrets = $this->createMock(originalClassName: SecretMapper::class);
		$secrets->expects($this->once())->method('findAllByOwner')
			->with('user', 'alice')
			->willReturn([$this->secret('s-9')]);
		$tags = $this->createMock(originalClassName: SecretTagMapper::class);
		$tags->expects($this->once())->method('deleteByOwner')->with('alice');
		$tags->expects($this->once())->method('deleteBySecret')->with('s-9');

		(new SecretChildDataCleaner(secretMapper: $secrets, tagMapper: $tags))->purgeForOwnerUser(userId: 'alice');
	}//end testADepartingOwnersSecretsArePurged()

	/**
	 * A secret with an id.
	 *
	 * @param string $id The id
	 *
	 * @return Secret
	 */
	private function secret(string $id): Secret {
		$secret = new Secret();
		$secret->setId($id);
		return $secret;
	}//end secret()
}//end class
