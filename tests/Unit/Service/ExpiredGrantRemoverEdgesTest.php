<?php

/**
 * ExpiredGrantRemover: rows it leaves to another path, a grant whose source
 * secret is gone, and a removal that fails without stopping the sweep.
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

use DateTime;
use OCA\Keepiq\Db\GroupShare;
use OCA\Keepiq\Db\GroupShareMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Db\TeamFolderMemberMapper;
use OCA\Keepiq\Service\ExpiredGrantRemover;
use OCA\Keepiq\Service\GroupShareService;
use OCA\Keepiq\Service\ShareRestrictionResolver;
use OCA\Keepiq\Service\ShareRevocationService;
use OCA\Keepiq\Service\TeamFolderService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The edges of the expired-grant sweep.
 *
 * @spec openspec/specs/user-sharing/spec.md
 */
#[CoversClass(ExpiredGrantRemover::class)]
#[UsesClass(ShareTarget::class)]
#[UsesClass(GroupShare::class)]
#[UsesClass(TeamFolder::class)]
#[UsesClass(TeamFolderMember::class)]
#[UsesClass(Secret::class)]
#[AllowMockObjectsWithoutExpectations]
class ExpiredGrantRemoverEdgesTest extends TestCase {

	/**
	 * The mapper and service doubles.
	 *
	 * @var array<string,MockObject>
	 */
	private array $doubles = [];

	/**
	 * The errors logged.
	 *
	 * @var string[]
	 */
	private array $errors = [];

	/**
	 * Set up doubles with nothing expiring.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$classes = [
			'secrets' => SecretMapper::class,
			'targets' => ShareTargetMapper::class,
			'groupShares' => GroupShareMapper::class,
			'members' => TeamFolderMemberMapper::class,
			'teamFolders' => TeamFolderMapper::class,
			'restrictions' => ShareRestrictionResolver::class,
			'revocation' => ShareRevocationService::class,
			'groupShareService' => GroupShareService::class,
			'teamFolderService' => TeamFolderService::class,
		];
		foreach ($classes as $name => $class) {
			$this->doubles[$name] = \in_array($name, ['restrictions', 'revocation', 'groupShareService', 'teamFolderService'], true)
				? $this->createMock($class)
				: $this->createStub($class);
		}

		foreach (['targets', 'groupShares', 'members'] as $name) {
			$this->doubles[$name]->method('findEndingBetween')->willReturnCallback(fn (): array => $this->ending[$name] ?? []);
		}
	}//end setUp()

	/**
	 * The rows each mapper reports as ending.
	 *
	 * @var array<string,array<int,object>>
	 */
	private array $ending = [];

	/**
	 * The remover under test.
	 *
	 * @return ExpiredGrantRemover
	 */
	private function remover(): ExpiredGrantRemover {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('error')->willReturnCallback(function (string $message): void {
			$this->errors[] = $message;
		});

		return new ExpiredGrantRemover(
			secretMapper: $this->doubles['secrets'],
			targetMapper: $this->doubles['targets'],
			groupShareMapper: $this->doubles['groupShares'],
			memberMapper: $this->doubles['members'],
			teamFolderMapper: $this->doubles['teamFolders'],
			restrictions: $this->doubles['restrictions'],
			revocation: $this->doubles['revocation'],
			groupShares: $this->doubles['groupShareService'],
			teamFolders: $this->doubles['teamFolderService'],
			logger: $logger,
		);
	}//end remover()

	/**
	 * A direct-share row that belongs to a group share or a team folder is left
	 * to that grant: no restriction is read and nothing is revoked.
	 *
	 * @return void
	 */
	public function testRowsOfAGroupShareOrTeamFolderAreLeftAlone(): void {
		$viaGroup = new ShareTarget();
		$viaGroup->setId('t1');
		$viaGroup->setGroupShareId('gs-1');
		$viaTeam = new ShareTarget();
		$viaTeam->setId('t2');
		$viaTeam->setTeamFolderId('tf-1');
		$this->ending['targets'] = [$viaGroup, $viaTeam];
		$this->doubles['restrictions']->expects($this->never())->method('effectiveFor');
		$this->doubles['revocation']->expects($this->never())->method('revokeShare');

		$this->assertSame(0, $this->remover()->removeExpired(now: new DateTime()));
	}//end testRowsOfAGroupShareOrTeamFolderAreLeftAlone()

	/**
	 * A group share whose source secret no longer exists is not counted and not revoked.
	 *
	 * @return void
	 */
	public function testAGrantWhoseSourceIsGoneIsNotCounted(): void {
		$groupShare = new GroupShare();
		$groupShare->setId('gs-1');
		$groupShare->setSecretId('gone');
		$this->ending['groupShares'] = [$groupShare];
		$this->doubles['secrets']->method('findById')->willThrowException(new DoesNotExistException('none'));
		$this->doubles['groupShareService']->expects($this->never())->method('revokeGroupShare');

		$this->assertSame(0, $this->remover()->removeExpired(now: new DateTime()));
		$this->assertSame([], $this->errors);
	}//end testAGrantWhoseSourceIsGoneIsNotCounted()

	/**
	 * A removal that throws is logged and the sweep goes on to the next grant.
	 *
	 * @return void
	 */
	public function testAFailingRemovalIsLoggedAndTheSweepContinues(): void {
		$broken = new TeamFolderMember();
		$broken->setId('m-broken');
		$broken->setTeamFolderId('tf-gone');
		$fine = new TeamFolderMember();
		$fine->setId('m-fine');
		$fine->setTeamFolderId('tf-ops');
		$this->ending['members'] = [$broken, $fine];

		$this->doubles['teamFolders']->method('findById')->willReturnCallback(static function (string $id): TeamFolder {
			if ($id === 'tf-gone') {
				throw new RuntimeException('team folder store offline');
			}

			$teamFolder = new TeamFolder();
			$teamFolder->setId($id);
			$teamFolder->setOwnerId('iris');
			return $teamFolder;
		});
		$this->doubles['teamFolderService']->expects($this->once())->method('expireMember')->with('tf-ops', 'm-fine', 'iris');

		$this->assertSame(1, $this->remover()->removeExpired(now: new DateTime()));
		$this->assertSame(['Keepiq: could not remove an expired grant: team folder store offline'], $this->errors);
	}//end testAFailingRemovalIsLoggedAndTheSweepContinues()
}//end class
