<?php

/**
 * TeamFolderConfirmationService: which folders a confirmer is asked about
 * (owned once, membership rows of vanished folders skipped) and the refusal
 * for an unknown team folder.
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
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Service\ConfirmerCopyResolver;
use OCA\Keepiq\Service\NotificationService;
use OCA\Keepiq\Service\TeamFolderAuditor;
use OCA\Keepiq\Service\TeamFolderConfirmationService;
use OCA\Keepiq\Service\TeamFolderMembershipResolver;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCA\Keepiq\Service\TeamFolderService;
use OCA\Keepiq\Service\TeamFolderShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(TeamFolderConfirmationService::class)]
#[UsesClass(StringPrimaryKey::class)]
#[UsesClass(TeamFolder::class)]
#[UsesClass(TeamFolderMember::class)]
class TeamFolderConfirmationGapsTest extends TestCase {
	/**
	 * The team folder rows.
	 *
	 * @var TeamFolderMapper&MockObject
	 */
	private TeamFolderMapper&MockObject $mapper;

	/**
	 * The membership resolver.
	 *
	 * @var TeamFolderMembershipResolver&MockObject
	 */
	private TeamFolderMembershipResolver&MockObject $memberships;

	/**
	 * The service under test, with the switch on.
	 *
	 * @return TeamFolderConfirmationService
	 */
	private function service(): TeamFolderConfirmationService {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn(true);
		$this->mapper = $this->createMock(originalClassName: TeamFolderMapper::class);
		$this->memberships = $this->createMock(originalClassName: TeamFolderMembershipResolver::class);
		$shares = $this->createMock(originalClassName: TeamFolderShareService::class);
		$shares->method('missingPairs')->willReturn([]);

		return new TeamFolderConfirmationService(
			appConfig: $appConfig,
			mapper: $this->mapper,
			teamFolders: $this->createMock(originalClassName: TeamFolderService::class),
			memberships: $this->memberships,
			shares: $shares,
			copies: $this->createMock(originalClassName: ConfirmerCopyResolver::class),
			notificationService: $this->createMock(originalClassName: NotificationService::class),
			audit: $this->createMock(originalClassName: TeamFolderAuditor::class),
			queries: $this->createMock(originalClassName: TeamFolderQueryService::class),
		);
	}//end service()

	/**
	 * A team folder row.
	 *
	 * @param string $id The folder id
	 * @param string $owner Its owner
	 *
	 * @return TeamFolder
	 */
	private function folder(string $id, string $owner): TeamFolder {
		$folder = new TeamFolder();
		$folder->setId($id);
		$folder->setOwnerId($owner);

		return $folder;
	}//end folder()

	/**
	 * A membership row for a folder.
	 *
	 * @param string $teamFolderId The folder id
	 *
	 * @return TeamFolderMember
	 */
	private function member(string $teamFolderId): TeamFolderMember {
		$row = new TeamFolderMember();
		$row->setTeamFolderId($teamFolderId);

		return $row;
	}//end member()

	/**
	 * An owned folder is not loaded again for a membership row, and a row of a
	 * folder that is gone is skipped; each remaining folder is evaluated once.
	 *
	 * @return void
	 */
	public function testCandidateFoldersSkipOwnedAndVanishedFolders(): void {
		$service = $this->service();
		$this->mapper->method('findByOwner')->with(ownerId: 'alice')->willReturn([$this->folder(id: 'tf-own', owner: 'alice')]);
		$this->memberships->method('membershipRowsForUser')->willReturn(
			[$this->member(teamFolderId: 'tf-own'), $this->member(teamFolderId: 'tf-gone'), $this->member(teamFolderId: 'tf-team')]
		);
		$loaded = [];
		$this->mapper->method('findById')->willReturnCallback(
			callback: function (string $id) use (&$loaded): TeamFolder {
				$loaded[] = $id;
				if ($id === 'tf-gone') {
					throw new DoesNotExistException('gone');
				}
				return $this->folder(id: $id, owner: 'bob');
			}
		);
		$evaluated = [];
		$this->memberships->method('subtreeSecretRefs')->willReturnCallback(
			callback: static function (TeamFolder $teamFolder) use (&$evaluated): array {
				$evaluated[] = $teamFolder->getId();
				return [];
			}
		);
		$this->memberships->method('effectiveUsers')->willReturn([]);
		$this->memberships->method('eligibleRecipients')->willReturn([]);

		$this->assertSame(expected: [], actual: $service->pendingConfirmations(userId: 'alice'));
		$this->assertSame(expected: ['tf-gone', 'tf-team'], actual: $loaded);
		$this->assertSame(expected: ['tf-own', 'tf-team'], actual: $evaluated);
	}//end testCandidateFoldersSkipOwnedAndVanishedFolders()

	/**
	 * Registering shares for an unknown team folder is refused.
	 *
	 * @return void
	 */
	public function testRegisterSharesRefusesAnUnknownTeamFolder(): void {
		$service = $this->service();
		$this->mapper->method('findById')->with(id: 'tf-404')->willThrowException(new DoesNotExistException('gone'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Team folder not found');
		$service->registerShares(teamFolderId: 'tf-404', rows: [], userId: 'alice');
	}//end testRegisterSharesRefusesAnUnknownTeamFolder()
}//end class
