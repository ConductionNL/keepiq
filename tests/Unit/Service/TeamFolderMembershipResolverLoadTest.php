<?php

/**
 * Unit tests for loading a membership through TeamFolderMembershipResolver.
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
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Db\TeamFolderMemberMapper;
use OCA\Keepiq\Service\TeamFolderMembershipResolver;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A membership loads only for the team folder it belongs to.
 *
 * @covers \OCA\Keepiq\Service\TeamFolderMembershipResolver
 */
#[AllowMockObjectsWithoutExpectations]
final class TeamFolderMembershipResolverLoadTest extends TestCase {

	/**
	 * Membership mapper mock.
	 *
	 * @var TeamFolderMemberMapper&MockObject
	 */
	private TeamFolderMemberMapper&MockObject $memberMapper;

	/**
	 * Resolver under test.
	 *
	 * @var TeamFolderMembershipResolver
	 */
	private TeamFolderMembershipResolver $resolver;

	/**
	 * Build the resolver with a mocked membership mapper.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->memberMapper = $this->createMock(TeamFolderMemberMapper::class);
		$this->resolver     = new TeamFolderMembershipResolver(
			memberMapper: $this->memberMapper,
			folderMapper: $this->createStub(FolderMapper::class),
			secretMapper: $this->createStub(SecretMapper::class),
			suiteMapper: $this->createStub(EncryptionSuiteMapper::class),
			groupManager: $this->createStub(IGroupManager::class),
			userManager: $this->createStub(IUserManager::class),
		);
	}//end setUp()

	/**
	 * A membership of the named team folder is returned.
	 *
	 * @return void
	 */
	public function testAMembershipOfTheFolderIsReturned(): void {
		$member = new TeamFolderMember();
		$member->setTeamFolderId('tf-1');
		$this->memberMapper->method('findById')->willReturnMap([['m-1', $member]]);

		$this->assertSame($member, $this->resolver->loadMembership(teamFolderId: 'tf-1', memberId: 'm-1'));
	}//end testAMembershipOfTheFolderIsReturned()

	/**
	 * An unknown membership is refused as not found.
	 *
	 * @return void
	 */
	public function testAnUnknownMembershipIsRefused(): void {
		$this->memberMapper->method('findById')->willThrowException(new DoesNotExistException('none'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Membership not found');
		$this->resolver->loadMembership(teamFolderId: 'tf-1', memberId: 'm-9');
	}//end testAnUnknownMembershipIsRefused()

	/**
	 * A membership of another team folder is refused as not found.
	 *
	 * @return void
	 */
	public function testAMembershipOfAnotherFolderIsRefused(): void {
		$member = new TeamFolderMember();
		$member->setTeamFolderId('tf-2');
		$this->memberMapper->method('findById')->willReturn($member);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Membership not found');
		$this->resolver->loadMembership(teamFolderId: 'tf-1', memberId: 'm-1');
	}//end testAMembershipOfAnotherFolderIsRefused()
}//end class
