<?php

/**
 * Unit tests for the resolution plan a folder with subfolders needs before it is deleted.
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

use InvalidArgumentException;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Service\FolderDeletionService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The plan must be present, an array, and name every direct subfolder.
 */
#[AllowMockObjectsWithoutExpectations]
class FolderDeletionRequiredPlanTest extends TestCase {

	/**
	 * A subfolder with an id.
	 *
	 * @param string $id The folder id.
	 *
	 * @return Folder
	 */
	private function child(string $id): Folder {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn($id);

		return $folder;
	}//end child()

	/**
	 * The plan the service accepts for a resolution body.
	 *
	 * @param array<string,mixed>|null $resolution The resolution body.
	 * @param Folder[]                 $children   The direct subfolders.
	 *
	 * @return array<mixed>
	 */
	private function requiredPlan(?array $resolution, array $children): array {
		$service = (new \ReflectionClass(FolderDeletionService::class))->newInstanceWithoutConstructor();
		$method = new ReflectionMethod(FolderDeletionService::class, 'requiredPlan');

		return $method->invoke($service, $resolution, $children);
	}//end requiredPlan()

	/**
	 * A plan that names every subfolder is returned as it is.
	 *
	 * @return void
	 */
	public function testAPlanNamingEverySubfolderIsReturned(): void {
		$plan = ['a' => 'move', 'b' => 'delete', 'c' => 'move'];

		$this->assertSame($plan, $this->requiredPlan(resolution: ['subfolders' => $plan], children: [$this->child(id: 'a'), $this->child(id: 'b')]));
	}//end testAPlanNamingEverySubfolderIsReturned()

	/**
	 * A plan that leaves one subfolder out is refused.
	 *
	 * @return void
	 */
	public function testAPlanMissingASubfolderIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Resolution body is missing one or more subfolders');

		$this->requiredPlan(resolution: ['subfolders' => ['a' => 'move']], children: [$this->child(id: 'a'), $this->child(id: 'b')]);
	}//end testAPlanMissingASubfolderIsRefused()

	/**
	 * A plan that is not an array is refused.
	 *
	 * @return void
	 */
	public function testAPlanThatIsNotAnArrayIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid resolution body');

		$this->requiredPlan(resolution: ['subfolders' => 'move'], children: [$this->child(id: 'a')]);
	}//end testAPlanThatIsNotAnArrayIsRefused()
}//end class
