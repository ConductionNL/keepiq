<?php

/**
 * Unit tests for the per-area admin settings read and write
 * (admin-scoped-roles D2, decision of 2 Oct: one route per area).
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
use OCA\Keepiq\Service\AdminSettingsService;
use OCA\Keepiq\Service\TrustedExtensionOrigins;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Each area reads and writes only its own keys.
 */
class AdminSettingsAreaTest extends TestCase {
	/** @var IAppConfig&MockObject */
	private IAppConfig $appConfig;

	/** @var array<string,mixed> Every key written, by key. */
	private array $written = [];

	private AdminSettingsService $service;

	/**
	 * Build the real service over an app config that records writes.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getValueInt')->willReturnArgument(2);
		$this->appConfig->method('getValueString')->willReturnArgument(2);
		$this->appConfig->method('getValueBool')->willReturnArgument(2);
		$record = function (string $app, string $key, mixed $value): bool {
			$this->written[$key] = $value;
			return true;
		};
		$this->appConfig->method('setValueInt')->willReturnCallback($record);
		$this->appConfig->method('setValueString')->willReturnCallback($record);
		$this->appConfig->method('setValueBool')->willReturnCallback($record);

		$this->service = new AdminSettingsService(
			appConfig: $this->appConfig,
			container: $this->createMock(ContainerInterface::class),
			userSession: $this->createMock(IUserSession::class),
			logger: $this->createMock(LoggerInterface::class),
		);
	}//end setUp()

	/**
	 * The four settings areas split the admin payload: no key in two areas,
	 * and no key in none (the CA status is General's read-only extra).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-04-admin-scoped-roles/tasks.md#2.1
	 */
	public function testTheAreasPartitionTheAdminSettings(): void {
		$seen = [];
		foreach (AdminSettingsService::SETTINGS_AREAS as $area) {
			foreach (array_keys($this->service->getAreaSettings(area: $area)) as $key) {
				$this->assertArrayNotHasKey($key, $seen, $key . ' is in both ' . ($seen[$key] ?? '') . ' and ' . $area);
				$seen[$key] = $area;
			}
		}

		$all = array_keys($this->service->getAdminSettings());
		sort($all);
		$covered = array_keys($seen);
		sort($covered);
		$this->assertSame($all, $covered);
	}//end testTheAreasPartitionTheAdminSettings()

	/**
	 * Version and trash retention are Policies, attachment limits General
	 * (decision of 2 Oct).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-04-admin-scoped-roles/tasks.md#2.1
	 */
	public function testRetentionIsPoliciesAndAttachmentLimitsAreGeneral(): void {
		$policies = $this->service->getAreaSettings(area: 'policies');
		$general = $this->service->getAreaSettings(area: 'general');

		foreach (['version_retention_count', 'version_retention_days', 'trash_retention_days', 'min_password_length', 'policy_enabled', 'team_folder_auto_confirm'] as $key) {
			$this->assertArrayHasKey($key, $policies);
		}

		foreach (['attachment_max_bytes', 'breach_check_enabled', 'ca_status'] as $key) {
			$this->assertArrayHasKey($key, $general);
		}

		$this->assertSame(['audit_retention_days', 'flow_trigger_groups'], array_keys($this->service->getAreaSettings(area: 'audit')));
	}//end testRetentionIsPoliciesAndAttachmentLimitsAreGeneral()

	/**
	 * An area write refuses a key of another area and writes nothing: a
	 * policy key through the Audit route never lands (red before: the one
	 * combined write stored it for anyone holding the whole section).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-04-admin-scoped-roles/tasks.md#2.1
	 */
	public function testAnAreaWriteRefusesAKeyOfAnotherArea(): void {
		try {
			$this->service->updateAreaSettings(area: 'audit', data: ['audit_retention_days' => 400, 'min_password_length' => 14]);
			$this->fail('a policy key through the audit area must be refused');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('min_password_length belongs to the policies area', $e->getMessage());
		}

		$this->assertSame([], $this->written);
	}//end testAnAreaWriteRefusesAKeyOfAnotherArea()

	/**
	 * General cannot carry a lease key, and Policies cannot carry a General one.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-04-admin-scoped-roles/tasks.md#2.1
	 */
	public function testEveryAreaRefusesForeignKeys(): void {
		foreach ([['general', 'lease_renewable'], ['policies', 'breach_check_enabled'], ['applications', 'trash_retention_days']] as [$area, $key]) {
			try {
				$this->service->updateAreaSettings(area: $area, data: [$key => true]);
				$this->fail($key . ' must be refused by ' . $area);
			} catch (InvalidArgumentException $e) {
				$this->assertStringContainsString($key . ' belongs to', $e->getMessage());
			}
		}

		$this->assertSame([], $this->written);
	}//end testEveryAreaRefusesForeignKeys()

	/**
	 * An own-area write stores the area's keys and returns only that area.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-04-admin-scoped-roles/tasks.md#2.1
	 */
	public function testAnAreaWriteStoresItsOwnKeys(): void {
		$result = $this->service->updateAreaSettings(area: 'policies', data: ['trash_retention_days' => 60, 'version_retention_count' => 5]);

		$this->assertSame(60, $this->written['trash_retention_days']);
		$this->assertSame(5, $this->written['version_retention_count']);
		$this->assertArrayNotHasKey('lease_renewable', $result);
		$this->assertArrayNotHasKey('audit_retention_days', $result);
	}//end testAnAreaWriteStoresItsOwnKeys()

	/**
	 * A key an area accepts is also written by that area's save: device
	 * approval and offline edits are General, and their writer is General's,
	 * so a save there is never accepted and dropped.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-04-admin-scoped-roles/tasks.md#2.1
	 */
	public function testGeneralWritesTheDeviceApprovalAndOfflineEditSwitches(): void {
		$this->service->updateAreaSettings(area: 'general', data: ['device_approval_enabled' => false, 'offline_edits_enabled' => true]);

		$this->assertFalse($this->written['device_approval_enabled']);
		$this->assertTrue($this->written['offline_edits_enabled']);
	}//end testGeneralWritesTheDeviceApprovalAndOfflineEditSwitches()

	/**
	 * Policies stores the extension passkey switch and exact extension
	 * origins, and shows the pinned store origins next to them.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/extension-passkey-enrolment/specs/extension-passkey-trust/spec.md#requirement-extension-ceremonies-pass-only-for-trusted-extension-origins
	 */
	public function testPoliciesStoresTheExtensionPasskeySettings(): void {
		$origin = 'chrome-extension://abcdefghijklmnopabcdefghijklmnop';
		$result = $this->service->updateAreaSettings(
			area: 'policies',
			data: ['extension_passkeys_enabled' => false, 'extension_passkey_origins' => [$origin, $origin]],
		);

		$this->assertFalse($this->written['extension_passkeys_enabled']);
		$this->assertSame('["' . str_replace('/', '\\/', $origin) . '"]', $this->written['extension_passkey_origins']);
		$this->assertSame(TrustedExtensionOrigins::PINNED_STORE_ORIGINS, $result['extension_passkey_pinned_origins']);
		$this->assertArrayHasKey('extension_passkey_origins', $result);
	}//end testPoliciesStoresTheExtensionPasskeySettings()

	/**
	 * A wildcard or an origin with a path is refused, named, and not saved.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/extension-passkey-enrolment/specs/extension-passkey-trust/spec.md#requirement-extension-ceremonies-pass-only-for-trusted-extension-origins
	 */
	public function testPoliciesRefusesAnInexactExtensionOrigin(): void {
		foreach (['chrome-extension://*', 'chrome-extension://abcdefghijklmnopabcdefghijklmnop/popup.html'] as $entry) {
			try {
				$this->service->updateAreaSettings(area: 'policies', data: ['extension_passkey_origins' => [$entry]]);
				$this->fail('saved ' . $entry);
			} catch (InvalidArgumentException $exception) {
				$this->assertSame('Not an exact extension origin: ' . $entry, $exception->getMessage());
			}
		}

		$this->assertArrayNotHasKey('extension_passkey_origins', $this->written);
	}//end testPoliciesRefusesAnInexactExtensionOrigin()

	/**
	 * People stores the handover staff groups as a list of existing groups, and refuses anything else.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
	 */
	public function testPeopleStoresTheHandoverStaffGroups(): void {
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('groupExists')->willReturnCallback(static fn (string $gid): bool => in_array($gid, ['handover-staff', 'beheer'], true));
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(IGroupManager::class)->willReturn($groups);
		$service = new AdminSettingsService(
			appConfig: $this->appConfig,
			container: $container,
			userSession: $this->createMock(IUserSession::class),
			logger: $this->createMock(LoggerInterface::class),
		);

		$service->updateAreaSettings(area: 'people', data: ['handover_staff_groups' => [' handover-staff', 'beheer', 'handover-staff']]);
		$this->assertSame('["handover-staff","beheer"]', $this->written['handover_staff_groups']);

		$service->updateAreaSettings(area: 'people', data: ['handover_staff_groups' => []]);
		$this->assertSame('[]', $this->written['handover_staff_groups'], 'an empty list lets nobody hand over');

		foreach ([['ghost-group'], 'handover-staff', ['a' => 'beheer'], [7]] as $bad) {
			try {
				$service->updateAreaSettings(area: 'people', data: ['handover_staff_groups' => $bad]);
				$this->fail('accepted ' . json_encode($bad));
			} catch (InvalidArgumentException) {
				$this->assertSame('[]', $this->written['handover_staff_groups']);
			}
		}
	}//end testPeopleStoresTheHandoverStaffGroups()

	/**
	 * An unknown area is refused.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-04-admin-scoped-roles/tasks.md#2.1
	 */
	public function testAnUnknownAreaIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->service->updateAreaSettings(area: 'nobody', data: []);
	}//end testAnUnknownAreaIsRefused()
	/**
	 * General stores the site-directory switch.
	 *
	 * @return void
	 */
	public function testGeneralWritesTheSiteDirectorySwitch(): void {
		$this->service->updateAreaSettings(area: 'general', data: ['site_directory_enabled' => true]);

		$this->assertTrue($this->written['site_directory_enabled']);
	}//end testGeneralWritesTheSiteDirectorySwitch()

	/**
	 * Policies stores an offered extension idle maximum and refuses any other.
	 *
	 * @return void
	 */
	public function testPoliciesStoresOnlyAnOfferedExtensionIdleMaximum(): void {
		$this->service->updateAreaSettings(area: 'policies', data: ['extension_max_idle_minutes' => '15']);
		$this->assertSame(15, $this->written['extension_max_idle_minutes']);

		$this->written = [];
		try {
			$this->service->updateAreaSettings(area: 'policies', data: ['extension_max_idle_minutes' => 7]);
			$this->fail('saved an idle maximum that is not offered');
		} catch (InvalidArgumentException $exception) {
			$this->assertSame('extension_max_idle_minutes must be one of 1, 5, 15, 30, 60 or 240', $exception->getMessage());
		}

		$this->assertArrayNotHasKey('extension_max_idle_minutes', $this->written);
	}//end testPoliciesStoresOnlyAnOfferedExtensionIdleMaximum()

	/**
	 * The extension passkey switch must be a real boolean.
	 *
	 * @return void
	 */
	public function testPoliciesRefusesANonBooleanPasskeySwitch(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('extension_passkeys_enabled must be true or false');

		$this->service->updateAreaSettings(area: 'policies', data: ['extension_passkeys_enabled' => 'yes']);
	}//end testPoliciesRefusesANonBooleanPasskeySwitch()
	/**
	 * Policies stores the strength floor and the exempt types, dropping
	 * blank type entries.
	 *
	 * @return void
	 */
	public function testPoliciesStoresTheStrengthFloorAndExemptTypes(): void {
		$this->service->updateAreaSettings(
			area: 'policies',
			data: ['min_zxcvbn_score' => '3', 'policy_exempt_types' => ['type-a', '', 'type-b']],
		);

		$this->assertSame(3, $this->written['min_zxcvbn_score']);
		$this->assertSame('["type-a","type-b"]', $this->written['policy_exempt_types']);
	}//end testPoliciesStoresTheStrengthFloorAndExemptTypes()
}//end class
