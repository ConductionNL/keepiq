<?php

/**
 * Unit tests for the refusals of TeamFolderMembershipResolver.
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
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMemberMapper;
use OCA\Keepiq\Service\TeamFolderMembershipResolver;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A membership the folder cannot accept is refused with a message naming why,
 * and an unknown group expands to nobody.
 */
#[CoversClass(TeamFolderMembershipResolver::class)]
#[UsesClass(TeamFolder::class)]
#[AllowMockObjectsWithoutExpectations]
final class TeamFolderMembershipResolverRefusalsTest extends TestCase {

	/**
	 * Group manager mock.
	 *
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager&MockObject $groupManager;

	/**
	 * User manager mock.
	 *
	 * @var IUserManager&MockObject
	 */
	private IUserManager&MockObject $userManager;

	/**
	 * Resolver under test.
	 *
	 * @var TeamFolderMembershipResolver
	 */
	private TeamFolderMembershipResolver $resolver;

	/**
	 * Build the resolver with mocked managers.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->resolver = new TeamFolderMembershipResolver(
			memberMapper: $this->createStub(TeamFolderMemberMapper::class),
			folderMapper: $this->createStub(FolderMapper::class),
			secretMapper: $this->createStub(SecretMapper::class),
			suiteMapper: $this->createStub(EncryptionSuiteMapper::class),
			groupManager: $this->groupManager,
			userManager: $this->userManager,
		);
	}//end setUp()

	/**
	 * A team folder owned by alice.
	 *
	 * @return TeamFolder
	 */
	private function folder(): TeamFolder {
		$folder = new TeamFolder();
		$folder->setOwnerId('alice');
		return $folder;
	}//end folder()

	/**
	 * Assert the call is refused with the given message.
	 *
	 * @param string $type The member type
	 * @param string $id The member id
	 * @param string $message The expected message
	 *
	 * @return void
	 */
	private function assertRefused(string $type, string $id, string $message): void {
		try {
			$this->resolver->assertMemberAddable(teamFolder: $this->folder(), memberType: $type, memberId: $id);
			$this->fail('Expected a refusal: ' . $message);
		} catch (InvalidArgumentException $e) {
			$this->assertSame(expected: $message, actual: $e->getMessage());
		}
	}//end assertRefused()

	/**
	 * An unknown member type is refused.
	 *
	 * @return void
	 */
	public function testUnknownMemberTypeIsRefused(): void {
		$this->assertRefused(type: 'circle', id: 'x', message: 'memberType must be user or group');
	}//end testUnknownMemberTypeIsRefused()

	/**
	 * A blank member id is refused.
	 *
	 * @return void
	 */
	public function testBlankMemberIdIsRefused(): void {
		$this->assertRefused(type: 'user', id: '', message: 'memberId is required');
	}//end testBlankMemberIdIsRefused()

	/**
	 * A group that does not exist is refused.
	 *
	 * @return void
	 */
	public function testUnknownGroupIsRefused(): void {
		$this->groupManager->expects($this->once())->method('get')->with('ghosts')->willReturn(null);
		$this->assertRefused(type: 'group', id: 'ghosts', message: 'Group not found');
	}//end testUnknownGroupIsRefused()

	/**
	 * An existing group is accepted without consulting users.
	 *
	 * @return void
	 */
	public function testExistingGroupIsAccepted(): void {
		$this->groupManager->method('get')->willReturnMap([['staff', $this->createStub(IGroup::class)]]);
		$this->userManager->expects($this->never())->method('get');

		$this->resolver->assertMemberAddable(teamFolder: $this->folder(), memberType: 'group', memberId: 'staff');
		$this->addToAssertionCount(1);
	}//end testExistingGroupIsAccepted()

	/**
	 * The folder owner cannot be added as a member.
	 *
	 * @return void
	 */
	public function testOwnerIsRefused(): void {
		$this->userManager->expects($this->never())->method('get');
		$this->assertRefused(type: 'user', id: 'alice', message: 'Cannot add the folder owner as a member');
	}//end testOwnerIsRefused()

	/**
	 * A user that does not exist is refused.
	 *
	 * @return void
	 */
	public function testUnknownUserIsRefused(): void {
		$this->userManager->expects($this->once())->method('get')->with('bob')->willReturn(null);
		$this->assertRefused(type: 'user', id: 'bob', message: 'User not found');
	}//end testUnknownUserIsRefused()

	/**
	 * An existing user is accepted.
	 *
	 * @return void
	 */
	public function testExistingUserIsAccepted(): void {
		$this->userManager->expects($this->once())->method('get')->with('bob')->willReturn($this->createStub(IUser::class));
		$this->resolver->assertMemberAddable(teamFolder: $this->folder(), memberType: 'user', memberId: 'bob');
	}//end testExistingUserIsAccepted()

	/**
	 * An unknown group expands to no users.
	 *
	 * @return void
	 */
	public function testUnknownGroupExpandsToNobody(): void {
		$this->groupManager->expects($this->once())->method('get')->with('ghosts')->willReturn(null);
		$this->assertSame(expected: [], actual: $this->resolver->expandMember(memberType: 'group', memberId: 'ghosts'));
	}//end testUnknownGroupExpandsToNobody()
}//end class
