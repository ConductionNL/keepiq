<?php

/**
 * Tests for HandoverPermission.
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use InvalidArgumentException;
use OCA\Keepiq\Service\Handover\HandoverPermission;
use OCA\Keepiq\Service\ShareAuthorizationService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Handover staff: the link share rule plus the handover groups (REQ-COS-006).
 *
 * @covers \OCA\Keepiq\Service\Handover\HandoverPermission
 */
class HandoverPermissionTest extends TestCase {

	/**
	 * Who may re-share.
	 *
	 * @var ShareAuthorizationService&MockObject
	 */
	private ShareAuthorizationService&MockObject $shareAuth;

	/**
	 * The stored setting.
	 *
	 * @var string
	 */
	private string $setting = '["handover-staff"]';

	/**
	 * Group memberships by user.
	 *
	 * @var array<string, string[]>
	 */
	private array $members = [
		'noor'  => ['handover-staff', 'vault-users'],
		'bram'  => ['vault-users'],
	];

	/**
	 * Build the permission over the mocks.
	 *
	 * @return HandoverPermission
	 */
	private function permission(): HandoverPermission {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $key === HandoverPermission::CONFIG_KEY ? $this->setting : $default);

		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid): ?IUser {
			if (isset($this->members[$uid]) === false) {
				return null;
			}

			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			return $user;
		});

		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->willReturnCallback(fn (string $uid, string $group): bool => in_array($group, $this->members[$uid] ?? [], true));

		return new HandoverPermission(shareAuth: $this->shareAuth, appConfig: $config, userManager: $users, groupManager: $groups);
	}//end permission()

	/**
	 * A share rule that lets everyone re-share by default.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->shareAuth = $this->createMock(ShareAuthorizationService::class);
	}//end setUp()

	/**
	 * Noor owns the secret and is in the handover group: she may hand it over.
	 *
	 * @return void
	 */
	public function testStaffWhoMayShareMayHandOver(): void {
		$this->shareAuth->expects($this->once())->method('assertMayReshare')->with('secret-1', 'noor');

		$this->assertTrue($this->permission()->canHandOver(uid: 'noor', secretId: 'secret-1'));
	}//end testStaffWhoMayShareMayHandOver()

	/**
	 * A vault user outside the group is refused before the secret is read.
	 *
	 * @return void
	 */
	public function testAUserOutsideTheGroupIsRefusedWithoutReadingTheSecret(): void {
		$this->shareAuth->expects($this->never())->method('assertMayReshare');

		$this->assertFalse($this->permission()->canHandOver(uid: 'bram', secretId: 'secret-1'));
	}//end testAUserOutsideTheGroupIsRefusedWithoutReadingTheSecret()

	/**
	 * In the group but not allowed to share the secret: refused, whatever the reason.
	 *
	 * @return void
	 */
	public function testStaffWhoMayNotShareAreRefused(): void {
		$this->shareAuth->method('assertMayReshare')->willReturnOnConsecutiveCalls(
			$this->throwException(new DoesNotExistException('not found')),
			$this->throwException(new InvalidArgumentException('use-only copy'))
		);

		$permission = $this->permission();
		$this->assertFalse($permission->canHandOver(uid: 'noor', secretId: 'someone-elses'));
		$this->assertFalse($permission->canHandOver(uid: 'noor', secretId: 'use-only-copy'));
	}//end testStaffWhoMayNotShareAreRefused()

	/**
	 * An empty, malformed or blank setting means nobody may hand over.
	 *
	 * @return void
	 */
	public function testAnEmptyOrMalformedSettingMeansNobody(): void {
		$this->shareAuth->expects($this->never())->method('assertMayReshare');
		foreach (['[]', '', 'not json', '{"a":"handover-staff"}', '[""," "]', '"handover-staff"'] as $stored) {
			$this->setting = $stored;
			$this->assertFalse($this->permission()->canHandOver(uid: 'noor', secretId: 'secret-1'), 'setting ' . $stored);
		}
	}//end testAnEmptyOrMalformedSettingMeansNobody()

	/**
	 * Unknown users and empty ids are refused.
	 *
	 * @return void
	 */
	public function testUnknownUserAndEmptyIdsAreRefused(): void {
		$this->shareAuth->expects($this->never())->method('assertMayReshare');
		$permission = $this->permission();

		$this->assertFalse($permission->canHandOver(uid: 'ghost', secretId: 'secret-1'));
		$this->assertFalse($permission->canHandOver(uid: '', secretId: 'secret-1'));
		$this->assertFalse($permission->canHandOver(uid: 'noor', secretId: ''));
	}//end testUnknownUserAndEmptyIdsAreRefused()

	/**
	 * The groups are trimmed and deduplicated.
	 *
	 * @return void
	 */
	public function testTheGroupsAreTrimmedAndDeduplicated(): void {
		$this->setting = '[" handover-staff ", "handover-staff", 7, "beheer"]';

		$this->assertSame(['handover-staff', 'beheer'], $this->permission()->staffGroups());
	}//end testTheGroupsAreTrimmedAndDeduplicated()
}//end class
