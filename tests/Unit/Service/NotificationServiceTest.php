<?php

/**
 * Unit tests for NotificationService.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\NotificationService;
use OCP\IConfig;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Notification\InvalidValueException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for NotificationService.
 */
class NotificationServiceTest extends TestCase {

	/**
	 * Mock notification manager.
	 *
	 * @var IManager
	 */
	private IManager $manager;

	/**
	 * Mock config.
	 *
	 * @var IConfig
	 */
	private IConfig $config;

	/**
	 * Service under test.
	 *
	 * @var NotificationService
	 */
	private NotificationService $service;

	/**
	 * Set up fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->manager = $this->createMock(originalClassName: IManager::class);
		$this->config = $this->createMock(originalClassName: IConfig::class);
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$this->service = new NotificationService(
			notificationManager: $this->manager,
			config: $this->config,
			logger: $logger,
		);
	}//end setUp()

	/**
	 * notify(): unknown subject returns false without dispatching.
	 *
	 * @return void
	 */
	public function testNotifyUnknownSubjectReturnsFalse(): void {
		$this->manager->expects($this->never())->method('createNotification');

		$result = $this->service->notify(subject: 'mystery_subject', recipientId: 'alice');

		$this->assertFalse(condition: $result);
	}//end testNotifyUnknownSubjectReturnsFalse()

	/**
	 * notify(): empty recipient short-circuits.
	 *
	 * @return void
	 */
	public function testNotifyEmptyRecipientReturnsFalse(): void {
		$this->manager->expects($this->never())->method('createNotification');

		$this->assertFalse(condition: $this->service->notify(subject: 'secret_shared', recipientId: ''));
	}//end testNotifyEmptyRecipientReturnsFalse()

	/**
	 * notify(): user opt-out suppresses dispatch.
	 *
	 * @return void
	 */
	public function testNotifyOptedOutReturnsFalse(): void {
		$this->config
			->method('getUserValue')
			->with('alice', 'keepiq', 'notify_shares', '1')
			->willReturn('0');

		$this->manager->expects($this->never())->method('createNotification');

		$this->assertFalse(condition: $this->service->notify(subject: 'secret_shared', recipientId: 'alice'));
	}//end testNotifyOptedOutReturnsFalse()

	/**
	 * notify(): subjects with a null setting key bypass opt-out.
	 *
	 * @return void
	 */
	public function testNotifyAppPendingBypassesOptOut(): void {
		$this->config->expects($this->never())->method('getUserValue');

		$notification = $this->createMock(originalClassName: INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setUser')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->method('setObject')->willReturnSelf();
		$notification->method('setSubject')->willReturnSelf();

		$this->manager->method('createNotification')->willReturn($notification);
		$this->manager->expects($this->once())->method('notify')->with($notification);

		$this->assertTrue(
			condition: $this->service->notify(
				subject: 'app_pending',
				recipientId: 'admin',
				params: ['app_name' => 'Foo', 'registered_by' => 'bar'],
			)
		);
	}//end testNotifyAppPendingBypassesOptOut()

	/**
	 * notify(): a honey tripwire still pages a user who muted security notifications.
	 *
	 * @spec openspec/specs/honey-credentials/spec.md#scenario-alert-delivery-ignores-the-security-notification-opt-out
	 *
	 * @return void
	 */
	public function testNotifyHoneyAccessIgnoresTheSecurityOptOut(): void {
		$this->config->method('getUserValue')->willReturn('0');

		$notification = $this->createMock(originalClassName: INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setUser')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->method('setObject')->willReturnSelf();
		$notification->method('setSubject')->willReturnSelf();

		$this->manager->method('createNotification')->willReturn($notification);
		$this->manager->expects($this->once())->method('notify')->with($notification);

		$this->assertTrue(
			condition: $this->service->notify(
				subject: 'honey_access',
				recipientId: 'alice',
				params: ['channel' => 'ui', 'accessor' => 'bob'],
				objectType: 'secret',
				objectId: 'secret-1',
			)
		);
	}//end testNotifyHoneyAccessIgnoresTheSecurityOptOut()

	/**
	 * notify(): default opt-in (no stored value) delivers.
	 *
	 * @return void
	 */
	public function testNotifyDefaultOptInDelivers(): void {
		$this->config
			->method('getUserValue')
			->with('alice', 'keepiq', 'notify_shares', '1')
			->willReturn('1');

		$notification = $this->createMock(originalClassName: INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setUser')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->method('setObject')->willReturnSelf();
		$notification->method('setSubject')->willReturnSelf();

		$this->manager->method('createNotification')->willReturn($notification);
		$this->manager->expects($this->once())->method('notify')->with($notification);

		$this->assertTrue(
			condition: $this->service->notify(
				subject: 'secret_shared',
				recipientId: 'alice',
				params: ['secret_name' => 'GitHub', 'shared_by' => 'bob', 'secret_id' => 's-1'],
				objectType: 'secret',
				objectId: 's-1',
			)
		);
	}//end testNotifyDefaultOptInDelivers()

	/**
	 * §11.6 — request_fulfilled honours the notify_requests user pref.
	 * Each subject in SUBJECT_SETTING_MAP must consult its mapped pref
	 * key for opt-out; the matrix here locks the request_fulfilled row
	 * specifically (opt-out suppresses, default-opt-in delivers).
	 *
	 * @return void
	 */
	public function testNotifyRequestFulfilledRespectsUserPreference(): void {
		// Opt-out path: notify_requests=0 -> dispatch suppressed.
		$this->config
			->method('getUserValue')
			->with('alice', 'keepiq', 'notify_requests', '1')
			->willReturn('0');

		$this->manager->expects($this->never())->method('createNotification');

		$this->assertFalse(
			condition: $this->service->notify(
				subject: 'request_fulfilled',
				recipientId: 'alice',
				params: ['secretName' => 'GitHub'],
				objectType: 'secret_request',
				objectId: 'req-1',
			)
		);
	}//end testNotifyRequestFulfilledRespectsUserPreference()

	/**
	 * §11.6 — request_fulfilled delivers when the pref is opted-in
	 * (default '1' returned when the user has not set the value).
	 *
	 * @return void
	 */
	public function testNotifyRequestFulfilledDeliversWhenOptedIn(): void {
		$this->config
			->method('getUserValue')
			->with('alice', 'keepiq', 'notify_requests', '1')
			->willReturn('1');

		$notification = $this->createMock(originalClassName: INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setUser')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->method('setObject')->willReturnSelf();
		$notification->method('setSubject')->willReturnSelf();

		$this->manager->method('createNotification')->willReturn($notification);
		$this->manager->expects($this->once())->method('notify')->with($notification);

		$this->assertTrue(
			condition: $this->service->notify(
				subject: 'request_fulfilled',
				recipientId: 'alice',
				params: ['secretName' => 'GitHub'],
				objectType: 'secret_request',
				objectId: 'req-1',
			)
		);
	}//end testNotifyRequestFulfilledDeliversWhenOptedIn()

	/**
	 * notify(): a group member who can now change the owner's secret is a
	 * security event, so it follows notify_security, not notify_group_shares.
	 *
	 * @return void
	 */
	public function testGroupMemberGainedWriteFollowsTheSecurityToggle(): void {
		$this->config->expects($this->once())
			->method('getUserValue')
			->with('alice', 'keepiq', 'notify_security', '1')
			->willReturn('1');

		$notification = $this->createMock(originalClassName: INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setUser')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->method('setObject')->willReturnSelf();
		$notification->method('setSubject')->willReturnSelf();
		$this->manager->method('createNotification')->willReturn($notification);
		$this->manager->expects($this->once())->method('notify')->with($notification);

		$this->assertTrue(
			condition: $this->service->notify(subject: 'group_member_gained_write', recipientId: 'alice', objectType: 'secret', objectId: 'src')
		);
	}//end testGroupMemberGainedWriteFollowsTheSecurityToggle()

	/**
	 * notify(): with notify_shares on and notify_group_shares off, a direct
	 * share is delivered and a group share addition is not.
	 *
	 * @spec openspec/specs/user-settings/spec.md#requirement-notification-toggles-mvp
	 *
	 * @return void
	 */
	public function testADirectShareNotifiesWhileGroupShareAdditionsAreOff(): void {
		$prefs = ['notify_shares' => '1', 'notify_group_shares' => '0'];
		$this->config
			->method('getUserValue')
			->willReturnCallback(
				static fn (string $uid, string $app, string $key, string $default): string => $prefs[$key] ?? $default
			);

		$notification = $this->createMock(originalClassName: INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setUser')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->method('setObject')->willReturnSelf();
		$notification->method('setSubject')->willReturnSelf();
		$this->manager->method('createNotification')->willReturn($notification);
		$this->manager->expects($this->once())->method('notify')->with($notification);

		$this->assertTrue(
			condition: $this->service->notify(subject: 'secret_shared', recipientId: 'alice', objectType: 'secret', objectId: 's-1')
		);
		$this->assertFalse(
			condition: $this->service->notify(subject: 'group_member_added', recipientId: 'alice', objectType: 'secret', objectId: 's-2')
		);
	}//end testADirectShareNotifiesWhileGroupShareAdditionsAreOff()

	/**
	 * SUBJECT_SETTING_MAP covers every spec'd subject.
	 *
	 * @return void
	 */
	public function testSubjectSettingMapCoverage(): void {
		$expected = [
			'secret_shared',
			'share_request',
			'share_request_result',
			'group_member_added',
			'secret_compromised',
			'request_fulfilled',
			'app_pending',
			'shared_secret_compromised',
			'emergency_grantee_compromised',
			'emergency_access_cleared',
		];

		foreach ($expected as $subject) {
			$this->assertArrayHasKey(key: $subject, array: NotificationService::SUBJECT_SETTING_MAP);
		}
	}//end testSubjectSettingMapCoverage()
	/**
	 * notify() without an object id still gives Nextcloud a valid one.
	 *
	 * Nextcloud's `Notification::setObject()` refuses an empty id with an
	 * InvalidValueException (an InvalidArgumentException). Found live on
	 * Nextcloud 35 (keepiq#788): naming recovery officers saved the settings
	 * and then answered 400, because `recovery_officer_named` is sent without
	 * an object id. The double below applies Nextcloud's own rule.
	 *
	 * @return void
	 */
	public function testNotifyWithoutAnObjectIdSetsAValidOne(): void {
		$this->config->method('getUserValue')->willReturn('1');

		$objectIds = [];
		$notification = $this->createMock(originalClassName: INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setUser')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->method('setSubject')->willReturnSelf();
		$notification->method('setObject')->willReturnCallback(
			function (string $type, string $id) use ($notification, &$objectIds): INotification {
				// lib/private/Notification/Notification.php, Nextcloud 35.
				if ($type === '' || isset($type[64]) === true || $id === '' || isset($id[64]) === true) {
					throw new InvalidValueException('objectId');
				}

				$objectIds[] = $id;
				return $notification;
			}
		);
		$this->manager->method('createNotification')->willReturn($notification);
		$this->manager->expects($this->exactly(3))->method('notify');

		foreach (['recovery_officer_named', 'recovery_declined', 'recovery_ready'] as $subject) {
			$this->assertTrue(condition: $this->service->notify(subject: $subject, recipientId: 'olga'));
		}

		$this->assertCount(expectedCount: 3, haystack: $objectIds);
	}//end testNotifyWithoutAnObjectIdSetsAValidOne()

	/**
	 * The object a notification names is the one given, or its subject when none is given.
	 *
	 * @return void
	 */
	public function testTheObjectIdIsTheGivenOneOrTheSubject(): void {
		$this->config->method('getUserValue')->willReturn('1');

		$objects = [];
		$notification = $this->createMock(originalClassName: INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setUser')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->method('setSubject')->willReturnSelf();
		$notification->method('setObject')->willReturnCallback(
			function (string $type, string $id) use ($notification, &$objects): INotification {
				$objects[] = [$type, $id];
				return $notification;
			}
		);
		$this->manager->method('createNotification')->willReturn($notification);

		$this->service->notify(subject: 'recovery_ready', recipientId: 'olga');
		$this->service->notify(subject: 'recovery_ready', recipientId: 'olga', objectType: 'secret', objectId: '');
		$this->service->notify(subject: 'recovery_ready', recipientId: 'olga', objectType: 'secret', objectId: 's-1');

		$this->assertSame(
			expected: [['recovery_ready', 'recovery_ready'], ['secret', 'recovery_ready'], ['secret', 's-1']],
			actual: $objects
		);
	}//end testTheObjectIdIsTheGivenOneOrTheSubject()

	/**
	 * Dismissing removes every recipient's Keepiq notifications about that one object, and nothing else: no user or
	 * subject narrows it.
	 *
	 * @return void
	 */
	public function testDismissMarksTheObjectsNotificationsProcessed(): void {
		$notification = $this->createMock(INotification::class);
		$notification->expects($this->once())->method('setApp')->with('keepiq')->willReturnSelf();
		$notification->expects($this->once())->method('setObject')->with('federation_partner', 'p-1')->willReturnSelf();
		$notification->expects($this->never())->method('setUser');
		$notification->expects($this->never())->method('setSubject');
		$this->manager->method('createNotification')->willReturn($notification);
		$this->manager->expects($this->once())->method('markProcessed')->with($notification);

		$this->service->dismiss('federation_partner', 'p-1');
	}//end testDismissMarksTheObjectsNotificationsProcessed()
}//end class
