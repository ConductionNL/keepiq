<?php

/**
 * SecretService with favourites, tags and last used (vault-favourites-tags-and-last-used).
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

use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretTagMapper;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Service\LinkShareService;
use OCA\Keepiq\Service\MigrationService;
use OCA\Keepiq\Service\SecretDeleteCascade;
use OCA\Keepiq\Service\SecretListFilters;
use OCA\Keepiq\Service\SecretListQuery;
use OCA\Keepiq\Service\SecretListWindow;
use OCA\Keepiq\Service\SecretService;
use OCA\Keepiq\Service\SecretTypeService;
use OCA\Keepiq\Service\ShareSaveRequiredGuard;
use OCA\Keepiq\Service\ViewOnlyCopyGuard;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Opening a value stamps last used; the list carries tags and filters; a delete drops the tags.
 */
#[AllowMockObjectsWithoutExpectations]
class SecretServiceOrganisationTest extends TestCase {
	/** @var SecretMapper&MockObject */
	private SecretMapper $mapper;

	/** @var SecretTagMapper&MockObject */
	private SecretTagMapper $tags;

	private SecretService $service;

	/**
	 * Wire the real service; s-1 is alice's.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(SecretMapper::class);
		$this->tags   = $this->createMock(SecretTagMapper::class);

		$this->service = new SecretService(
			mapper: $this->mapper,
			typeService: $this->createStub(SecretTypeService::class),
			suiteMapper: $this->createStub(EncryptionSuiteMapper::class),
			migrationService: $this->createStub(MigrationService::class),
			linkShareService: $this->createStub(LinkShareService::class),
			logger: $this->createStub(LoggerInterface::class),
			db: $this->createStub(\OCP\IDBConnection::class),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
			shareSaveRequired: $this->createStub(ShareSaveRequiredGuard::class),
			tagMapper: $this->tags,
			deleteCascade: $this->createStub(SecretDeleteCascade::class),
		);

		$secret = new Secret();
		$secret->setId('s-1');
		$secret->setName('Router');
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');
		$this->mapper->method('findById')->willReturn($secret);
	}//end setUp()

	/**
	 * Opening the value stamps last used on the holder's row.
	 *
	 * @return void
	 */
	public function testGetStampsLastUsed(): void {
		$this->mapper->expects($this->once())->method('markUsed')->with('s-1', 'alice', $this->anything());

		$this->service->get('s-1', 'alice');
	}//end testGetStampsLastUsed()

	/**
	 * Another user opening it is refused and stamps nothing.
	 *
	 * @return void
	 */
	public function testAnotherUserStampsNothing(): void {
		$this->mapper->expects($this->never())->method('markUsed');

		$this->expectException(ForbiddenException::class);
		$this->service->get('s-1', 'bob');
	}//end testAnotherUserStampsNothing()

	/**
	 * Listing passes the favourite and tag filters, stamps nothing, and
	 * carries each row's tags.
	 *
	 * @return void
	 */
	public function testListFiltersCarriesTagsAndStampsNothing(): void {
		$row = new Secret();
		$row->setId('s-1');
		$row->setOwnerType('user');
		$row->setOwnerId('alice');
		$args = [];
		$this->mapper->method('findByOwner')->willReturnCallback(
			function (...$given) use (&$args, $row): array {
				$args = $given;
				return [$row];
			}
		);
		$this->mapper->method('countByOwner')->willReturn(1);
		$this->mapper->expects($this->never())->method('markUsed');
		$this->tags->method('findTagsBySecretIds')->willReturnMap([['alice', ['s-1'], ['s-1' => ['finance']]]]);

		$result = $this->service->list(userId: 'alice', query: new SecretListQuery(filters: new SecretListFilters(favourite: true, tag: 'finance'), window: new SecretListWindow(sort: 'last_used_at', direction: 'desc', page: 1, limit: 50), state: SecretMapper::STATE_LIVE));

		$this->assertSame(['user', 'alice'], [$args[0]->ownerType, $args[0]->ownerId]);
		$this->assertTrue($args[0]->favourite);
		$this->assertSame('finance', $args[0]->tag);
		$this->assertSame(['last_used_at', 'desc'], [$args[1]->sort, $args[1]->direction]);
		$this->assertSame(['finance'], $result['items'][0]['tags']);
	}//end testListFiltersCarriesTagsAndStampsNothing()

	/**
	 * A secret deleted for good leaves no tag rows behind.
	 *
	 * @return void
	 */
	public function testDeleteDropsTheTags(): void {
		$this->tags->expects($this->once())->method('deleteBySecret')->with('s-1');

		$this->service->delete('s-1', 'alice');
	}//end testDeleteDropsTheTags()
}//end class
