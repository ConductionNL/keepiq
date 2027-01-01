<?php

/**
 * Unit tests for the short-cuts of OrgOwnershipGuard.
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
use OCA\Keepiq\Db\SecretTypeMapper;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Service\OrgOwnershipGuard;
use OCA\Keepiq\Service\ShareRowJudge;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCA\Keepiq\Service\VaultPolicyService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * An edit that keeps folder and type is not re-checked, and an unknown type is never a covered type.
 */
#[CoversClass(OrgOwnershipGuard::class)]
#[UsesClass(Secret::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
class OrgOwnershipGuardTest extends TestCase {

	/** @var VaultPolicyService&MockObject */
	private VaultPolicyService $policies;

	/** @var SecretTypeMapper&MockObject */
	private SecretTypeMapper $types;

	/** @var TeamFolderQueryService&MockObject */
	private TeamFolderQueryService $teamFolders;

	/**
	 * Fresh doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->policies = $this->createMock(VaultPolicyService::class);
		$this->types = $this->createMock(SecretTypeMapper::class);
		$this->teamFolders = $this->createMock(TeamFolderQueryService::class);
	}//end setUp()

	/**
	 * The guard under test.
	 *
	 * @return OrgOwnershipGuard
	 */
	private function guard(): OrgOwnershipGuard {
		return new OrgOwnershipGuard(
			policies: $this->policies,
			teamFolders: $this->teamFolders,
			typeMapper: $this->types,
			rowJudge: $this->createStub(ShareRowJudge::class),
		);
	}//end guard()

	/**
	 * A secret in the given folder, of the given type.
	 *
	 * @param string|null $folderId The folder
	 * @param string $typeId The type
	 *
	 * @return Secret
	 */
	private function secret(?string $folderId, string $typeId): Secret {
		$secret = new Secret();
		$secret->setFolderId($folderId);
		$secret->setTypeId($typeId);
		return $secret;
	}//end secret()

	/**
	 * An edit that keeps the folder and the type consults no policy.
	 *
	 * @return void
	 */
	public function testAnEditThatKeepsFolderAndTypeIsNotRechecked(): void {
		$this->policies->expects($this->never())->method('appliesTo');
		$this->types->expects($this->never())->method('findById');

		$this->guard()->assertKept(
			secret: $this->secret(folderId: null, typeId: 'type-login'),
			before: $this->secret(folderId: null, typeId: 'type-login'),
			userId: 'gina'
		);
	}//end testAnEditThatKeepsFolderAndTypeIsNotRechecked()

	/**
	 * A type that no longer exists has no name, so it is never a covered type: a personal secret of it is allowed.
	 *
	 * @return void
	 */
	public function testAnUnknownTypeIsNotCovered(): void {
		$this->policies->method('appliesTo')->willReturnMap([[VaultPolicyService::ORG_OWNERSHIP, 'gina', true]]);
		$this->policies->method('ownershipTypes')->willReturn(['login']);
		$this->types->expects($this->once())->method('findById')->with('type-gone')
			->willThrowException(new DoesNotExistException('gone'));
		$this->teamFolders->expects($this->never())->method('ancestorTeamFolders');

		$this->guard()->assertKept(
			secret: $this->secret(folderId: null, typeId: 'type-gone'),
			before: $this->secret(folderId: 'old', typeId: 'type-gone'),
			userId: 'gina'
		);
	}//end testAnUnknownTypeIsNotCovered()
}//end class
