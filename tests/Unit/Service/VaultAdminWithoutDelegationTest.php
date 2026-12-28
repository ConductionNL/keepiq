<?php

/**
 * A member of the former vault_admin group, with no area delegated to any of
 * their groups, is refused the admin handover and the offboarding action, and
 * the handover capability reads false.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/admin-scoped-roles/spec.md#requirement-in-app-admin-actions-follow-the-people-and-offboarding-area
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\TeamFolderMemberMapper;
use OCA\Keepiq\Service\DelegationAuthorizer;
use OCA\Keepiq\Service\ShareRowJudge;
use OCA\Keepiq\Service\TeamFolderAuditor;
use OCA\Keepiq\Service\TeamFolderMembershipResolver;
use OCA\Keepiq\Service\TeamFolderOffboardingService;
use OCA\Keepiq\Service\TeamFolderShareService;
use OCA\Keepiq\Service\TeamSecretTransferService;
use OCA\Keepiq\Tests\Support\AdminAreaFixture;
use OCP\IGroupManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Scenario "A vault_admin member without a delegation is refused".
 */
class VaultAdminWithoutDelegationTest extends TestCase {
	use AdminAreaFixture;

	/**
	 * Handover refused, capability false, offboarding refused before any work.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/admin-scoped-roles/spec.md#scenario-a-vaultadmin-member-without-a-delegation-is-refused
	 */
	public function testHandoverAndOffboardingAreRefusedAndCanHandoverIsFalse(): void {
		$groups = $this->createStub(IGroupManager::class);
		$groups->method('isAdmin')->willReturn(false);
		$groups->method('isInGroup')->willReturnCallback(
			static fn (string $uid, string $group): bool => $uid === 'legacy' && $group === 'vault_admin'
		);
		$areas = $this->areaAuthorizer(groupManager: $groups, delegated: []);

		$delegation = new DelegationAuthorizer(
			secretMapper: $this->createMock(SecretMapper::class),
			rowJudge: $this->createMock(ShareRowJudge::class),
			areas: $areas,
		);
		$this->assertFalse($delegation->canHandover(userId: 'legacy'));
		try {
			$delegation->requireHandoverAdmin(userId: 'legacy');
			$this->fail('the admin handover was not refused');
		} catch (InvalidArgumentException $refusal) {
			$this->assertSame('Admin handover requires the People and offboarding admin area', $refusal->getMessage());
		}

		$shares = $this->createMock(TeamFolderShareService::class);
		$shares->expects($this->never())->method('revokeTeamSharesForUser');
		$transfers = $this->createMock(TeamSecretTransferService::class);
		$transfers->expects($this->never())->method('transfer');
		$offboarding = new TeamFolderOffboardingService(
			shares: $shares,
			transfers: $transfers,
			areas: $areas,
			logger: new NullLogger(),
			audit: $this->createMock(TeamFolderAuditor::class),
			memberMapper: $this->createMock(TeamFolderMemberMapper::class),
			memberships: $this->createMock(TeamFolderMembershipResolver::class),
		);
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Offboarding requires the People and offboarding admin area');
		$offboarding->offboard(leavingUserId: 'leaver', successorUserId: 'successor', adminId: 'legacy');
	}//end testHandoverAndOffboardingAreRefusedAndCanHandoverIsFalse()
}//end class
