<?php

/**
 * Unit tests for HandoverPermission.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use OCA\Keepiq\Service\Handover\HandoverPermission;
use OCA\Keepiq\Service\Handover\HandoverSettings;
use OCA\Keepiq\Service\ShareAuthorizationService;
use OCP\IGroupManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Who may hand secrets over: staff of the configured groups, and only secrets they may reshare.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverPermissionTest extends TestCase {
	/**
	 * @var ShareAuthorizationService&MockObject
	 */
	private $shareAuth;

	/**
	 * Build the permission with staff groups "ops" and "support".
	 *
	 * @return HandoverPermission
	 */
	private function permission(): HandoverPermission {
		$settings = $this->createMock(HandoverSettings::class);
		$settings->method('staffGroups')->willReturn(['ops', 'support']);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->willReturnCallback(fn (string $uid, string $group): bool => $uid === 'alice' && $group === 'support');
		$this->shareAuth = $this->createMock(ShareAuthorizationService::class);
		return new HandoverPermission($settings, $groups, $this->shareAuth);
	}//end permission()

	/**
	 * Only a member of a staff group is staff, and an empty uid never is.
	 *
	 * @return void
	 */
	public function testStaffIsMembershipOfAStaffGroup(): void {
		$permission = $this->permission();

		$this->assertTrue($permission->isHandoverStaff('alice'));
		$this->assertFalse($permission->isHandoverStaff('bob'));
		$this->assertFalse($permission->isHandoverStaff(''));
	}//end testStaffIsMembershipOfAStaffGroup()

	/**
	 * Staff may hand over what they may reshare; a refusal and a non-staff user answer false.
	 *
	 * @return void
	 */
	public function testHandOverNeedsStaffAndReshareRights(): void {
		$permission = $this->permission();
		$this->shareAuth->method('assertMayReshare')->willReturnCallback(
			function (string $secretId): void {
				if ($secretId === 'forbidden') {
					throw new RuntimeException('no');
				}
			}
		);

		$this->assertTrue($permission->canHandOver('alice', 's-1'));
		$this->assertFalse($permission->canHandOver('alice', 'forbidden'));
		$this->assertFalse($permission->canHandOver('bob', 's-1'));
	}//end testHandOverNeedsStaffAndReshareRights()
}//end class
