<?php

/**
 * Unit tests for the findings list of OrgOwnershipGuard.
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
use OCA\Keepiq\Db\SecretType;
use OCA\Keepiq\Db\SecretTypeMapper;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Service\OrgOwnershipGuard;
use OCA\Keepiq\Service\ShareRowJudge;
use OCA\Keepiq\Service\ShareRowVerdict;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCA\Keepiq\Service\VaultPolicyService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The personal secrets that break the ownership policy: covered type, outside an owned team folder, not a received copy.
 */
#[AllowMockObjectsWithoutExpectations]
class OrgOwnershipGuardFindingsTest extends TestCase {

	/** @var VaultPolicyService&MockObject */
	private VaultPolicyService $policies;

	/** @var SecretTypeMapper&MockObject */
	private SecretTypeMapper $types;

	/** @var TeamFolderQueryService&MockObject */
	private TeamFolderQueryService $teamFolders;

	/** @var ShareRowJudge&MockObject */
	private ShareRowJudge $judge;

	/** @var SecretMapper&MockObject */
	private SecretMapper $secrets;

	/**
	 * Fresh doubles; the policy applies and covers the `login` type.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->policies = $this->createMock(VaultPolicyService::class);
		$this->policies->method('appliesTo')->willReturn(true);
		$this->policies->method('ownershipTypes')->willReturn(['login']);
		$this->types = $this->createMock(SecretTypeMapper::class);
		$this->types->method('findById')->willReturnCallback(
			static function (string $id): SecretType {
				$type = new SecretType();
				$type->setName($id === 'type-login' ? 'login' : 'note');
				return $type;
			}
		);
		$this->teamFolders = $this->createMock(TeamFolderQueryService::class);
		$this->judge = $this->createMock(ShareRowJudge::class);
		$this->judge->method('forCopy')->willReturn(new ShareRowVerdict(state: ShareRowVerdict::NONE));
		$this->secrets = $this->createMock(SecretMapper::class);
	}//end setUp()

	/**
	 * The guard under test, reading the given secrets as the user's own.
	 *
	 * @param Secret[] $secrets The user's live secrets
	 *
	 * @return OrgOwnershipGuard
	 */
	private function guardOver(array $secrets): OrgOwnershipGuard {
		$this->secrets->method('findByOwner')->willReturn($secrets);

		return new OrgOwnershipGuard(
			policies: $this->policies,
			teamFolders: $this->teamFolders,
			typeMapper: $this->types,
			rowJudge: $this->judge,
			secretMapper: $this->secrets,
		);
	}//end guardOver()

	/**
	 * One of gina's secrets, with the given id, folder and type.
	 *
	 * @param string      $id       The id
	 * @param string|null $folderId The folder
	 * @param string      $typeId   The type
	 *
	 * @return Secret
	 */
	private function secret(string $id, ?string $folderId, string $typeId): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setName('Name ' . $id);
		$secret->setFolderId($folderId);
		$secret->setTypeId($typeId);
		$secret->setOwnerId('gina');
		return $secret;
	}//end secret()

	/**
	 * A covered secret at the vault root is a finding, with its metadata only.
	 *
	 * @return void
	 */
	public function testACoveredSecretOutsideATeamFolderIsAFinding(): void {
		$guard = $this->guardOver([$this->secret(id: 's1', folderId: null, typeId: 'type-login')]);

		$this->assertSame(
			[['id' => 's1', 'name' => 'Name s1', 'typeId' => 'type-login', 'folderId' => null]],
			$guard->findings(userId: 'gina')
		);
	}//end testACoveredSecretOutsideATeamFolderIsAFinding()

	/**
	 * An uncovered type, a secret in an owned team folder and a received copy are not findings.
	 *
	 * @return void
	 */
	public function testOnlyTheSecretThatBreaksThePolicyIsReported(): void {
		$owned = new TeamFolder();
		$owned->setOwnerId('gina');
		$this->teamFolders->method('ancestorTeamFolders')->willReturnCallback(
			static fn (string $folderId): array => ($folderId === 'mine' ? [$owned] : [])
		);
		$this->judge = $this->createMock(ShareRowJudge::class);
		$this->judge->method('forCopy')->willReturnCallback(
			static fn (Secret $copy): ShareRowVerdict => new ShareRowVerdict(
				state: ($copy->getId() === 'received' ? ShareRowVerdict::TRUSTED : ShareRowVerdict::NONE)
			)
		);

		$guard = $this->guardOver(
			[
				$this->secret(id: 'note', folderId: null, typeId: 'type-note'),
				$this->secret(id: 'kept', folderId: 'mine', typeId: 'type-login'),
				$this->secret(id: 'received', folderId: null, typeId: 'type-login'),
				$this->secret(id: 'loose', folderId: 'elsewhere', typeId: 'type-login'),
			]
		);

		$this->assertSame(['loose'], array_column($guard->findings(userId: 'gina'), 'id'));
	}//end testOnlyTheSecretThatBreaksThePolicyIsReported()

	/**
	 * Without the policy for this user there are no findings, and the vault is not read.
	 *
	 * @return void
	 */
	public function testNoPolicyMeansNoFindingsAndNoRead(): void {
		$this->policies = $this->createMock(VaultPolicyService::class);
		$this->policies->method('appliesTo')->willReturn(false);
		$this->secrets->expects($this->never())->method('findByOwner');

		$guard = new OrgOwnershipGuard(
			policies: $this->policies,
			teamFolders: $this->teamFolders,
			typeMapper: $this->types,
			rowJudge: $this->judge,
			secretMapper: $this->secrets,
		);

		$this->assertSame([], $guard->findings(userId: 'gina'));
	}//end testNoPolicyMeansNoFindingsAndNoRead()

	/**
	 * Without a secret mapper there are no findings.
	 *
	 * @return void
	 */
	public function testWithoutASecretMapperThereAreNoFindings(): void {
		$guard = new OrgOwnershipGuard(
			policies: $this->policies,
			teamFolders: $this->teamFolders,
			typeMapper: $this->types,
			rowJudge: $this->judge,
		);

		$this->assertSame([], $guard->findings(userId: 'gina'));
	}//end testWithoutASecretMapperThereAreNoFindings()
}//end class
