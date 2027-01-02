<?php

/**
 * The children summary the folder-deletion dialog shows.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Service\FolderCascadeService;
use OCA\Keepiq\Service\FolderDeletionService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A folder's direct secrets and each direct subfolder with its whole subtree's counts.
 */
class FolderDeletionChildrenTest extends TestCase {

	/**
	 * Each subfolder counts the secrets of its subtree and the folders below it.
	 *
	 * @return void
	 */
	public function testEachSubfolderCarriesItsSubtreeCounts(): void {
		$first = new Folder();
		$first->setId('child-a');
		$first->setName('Work');
		$second = new Folder();
		$second->setId('child-b');
		$second->setName('Home');

		$folders = $this->createMock(FolderMapper::class);
		$folders->method('findChildren')->with('parent')->willReturn([$first, $second]);
		$folders->method('getSubtreeIds')->willReturnMap([
			['child-a', ['child-a', 'grandchild-1', 'grandchild-2']],
			['child-b', ['child-b']],
		]);

		$secrets = $this->createMock(SecretMapper::class);
		$secrets->method('countByFolder')->with('parent')->willReturn(4);
		$secrets->method('countByFolderIds')->willReturnCallback(
			static fn (array $ids): int => (count($ids) * 10)
		);

		$service = new FolderDeletionService(
			mapper: $folders,
			secretMapper: $secrets,
			cascade: $this->createMock(FolderCascadeService::class),
			db: $this->createMock(IDBConnection::class),
			logger: $this->createMock(LoggerInterface::class),
		);

		$this->assertSame(
			[
				'directSecretCount' => 4,
				'subfolders' => [
					['id' => 'child-a', 'name' => 'Work', 'secretCount' => 30, 'subfolderCount' => 2],
					['id' => 'child-b', 'name' => 'Home', 'secretCount' => 10, 'subfolderCount' => 0],
				],
			],
			$service->describeChildren(id: 'parent')
		);
	}//end testEachSubfolderCarriesItsSubtreeCounts()
}//end class
