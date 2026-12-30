<?php

/**
 * HoneyTripwireService::raiseAlert, pinned: lookup, alert row, pages and audit.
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

use DateTime;
use OCA\Keepiq\Db\HoneyAlert;
use OCA\Keepiq\Db\HoneyAlertMapper;
use OCA\Keepiq\Db\HoneyFlag;
use OCA\Keepiq\Db\HoneyFlagMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Service\HoneyAccess;
use OCA\Keepiq\Service\HoneyAlertRecorder;
use OCA\Keepiq\Service\HoneyTripwireService;
use OCA\Keepiq\Service\NotificationService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Every call one honey access makes, new and collapsed.
 */
#[AllowMockObjectsWithoutExpectations]
class HoneyTripwireAlertTest extends TestCase {

	/**
	 * Run one access against a flagged secret and answer the calls.
	 *
	 * @param HoneyAlert|null $latest The accessor's latest alert
	 * @param string|null $accessorId The accessor id
	 *
	 * @return array<int,array<int,mixed>>
	 */
	private function access(?HoneyAlert $latest, ?string $accessorId): array {
		$calls = [];
		$flag = new HoneyFlag();
		$flag->setId('flag-1');
		$flag->setSecretId('secret-1');
		$flag->setOwnerId('alice');
		$flags = $this->createStub(HoneyFlagMapper::class);
		$flags->method('findBySecretId')->willReturnCallback(static function (string $secretId) use (&$calls, $flag): HoneyFlag {
			$calls[] = ['findFlag', $secretId];
			return $flag;
		});

		$alerts = $this->createStub(HoneyAlertMapper::class);
		$alerts->method('findLatestForAccessor')->willReturnCallback(static function (...$args) use (&$calls, $latest): ?HoneyAlert {
			$calls[] = array_merge(['findLatest'], $args);
			return $latest;
		});
		foreach (['insert', 'update'] as $method) {
			$alerts->method($method)->willReturnCallback(static function (HoneyAlert $alert) use (&$calls, $method): HoneyAlert {
				$calls[] = [$method, strlen((string)$alert->getId()), $alert->getHoneyFlagId(), $alert->getSecretId(), $alert->getAccessorType(), $alert->getAccessorId(), $alert->getChannel(), $alert->getIp(), $alert->getUserAgent(), $alert->getAccessCount(), $alert->getAccessedAt() !== null];
				return $alert;
			});
		}

		$config = $this->createStub(IAppConfig::class);
		$config->method('getValueInt')->willReturnCallback(static function (string $app, string $key, int $default) use (&$calls): int {
			$calls[] = ['config', $key, $default];
			return $default;
		});

		$admin = $this->createStub(IUser::class);
		$admin->method('getUID')->willReturn('root');
		$owner = $this->createStub(IUser::class);
		$owner->method('getUID')->willReturn('alice');
		$group = $this->createStub(IGroup::class);
		$group->method('getUsers')->willReturn([$admin, $owner]);
		$groups = $this->createStub(IGroupManager::class);
		$groups->method('get')->willReturnMap([['admin', $group]]);

		$notifications = $this->createStub(NotificationService::class);
		$notifications->method('notify')->willReturnCallback(static function (...$args) use (&$calls): bool {
			$calls[] = array_merge(['notify'], $args);
			return true;
		});

		$events = $this->createStub(IEventDispatcher::class);
		$events->method('dispatchTyped')->willReturnCallback(static function (AuditEvent $event) use (&$calls): void {
			$calls[] = ['audit', $event->getActorType(), $event->getEventType(), $event->getObjectType(), $event->getObjectId(), $event->getMetadata()];
		});

		$service = new HoneyTripwireService(
			flagMapper: $flags,
			alertRecorder: new HoneyAlertRecorder(alertMapper: $alerts, appConfig: $config),
			groupManager: $groups,
			notificationService: $notifications,
			logger: new NullLogger(),
			eventDispatcher: $events,
		);
		$calls[] = ['returned', $service->raiseAlert(new HoneyAccess('secret-1', 'link_visitor', $accessorId, 'link', '198.51.100.4', 'Agent/2'))];

		return $calls;
	}//end access()

	/**
	 * A first access raises a new alert, pages the owner and each admin once, and audits.
	 *
	 * @return void
	 */
	public function testANewAccessRaisesPagesAndAudits(): void {
		$calls = $this->access(latest: null, accessorId: null);

		$this->assertSame(
			[
				['findFlag', 'secret-1'],
				['config', 'honey_dedup_window_seconds', $calls[1][2]],
				['findLatest', 'flag-1', 'link_visitor', null, 'link'],
				['insert', 36, 'flag-1', 'secret-1', 'link_visitor', null, 'link', '198.51.100.4', 'Agent/2', 1, true],
				['notify', 'honey_access', 'alice', ['channel' => 'link', 'accessor' => 'anonymous'], 'secret', 'secret-1'],
				['notify', 'honey_access', 'root', ['channel' => 'link', 'accessor' => 'anonymous'], 'secret', 'secret-1'],
				['audit', AuditEvent::ACTOR_SYSTEM, 'honey.accessed', 'secret', 'secret-1', ['channel' => 'link']],
				['returned', true],
			],
			$calls
		);
	}//end testANewAccessRaisesPagesAndAudits()

	/**
	 * A repeat inside the window collapses onto the latest alert: no page, still audited.
	 *
	 * @return void
	 */
	public function testARepeatCollapsesWithoutPaging(): void {
		$latest = new HoneyAlert();
		$latest->setId('alert-1');
		$latest->setHoneyFlagId('flag-1');
		$latest->setAccessCount(2);
		$latest->setAccessedAt(new DateTime('-5 seconds'));

		$calls = $this->access(latest: $latest, accessorId: 'visitor-7');

		$this->assertSame(['findLatest', 'flag-1', 'link_visitor', 'visitor-7', 'link'], $calls[2]);
		$this->assertSame(['update', 7, 'flag-1', '', '', null, '', null, null, 3, true], $calls[3]);
		$this->assertSame('audit', $calls[4][0]);
		$this->assertSame(['returned', true], $calls[5]);
		$this->assertCount(6, $calls);
	}//end testARepeatCollapsesWithoutPaging()
	/**
	 * A tripwire over a fresh flag and no prior alert, with the given pager.
	 *
	 * @param NotificationService|null $notifications The pager, or none
	 * @param LoggerInterface          $logger        The logger
	 * @param IEventDispatcher         $events        The audit dispatcher
	 *
	 * @return HoneyTripwireService
	 */
	private function tripwire(?NotificationService $notifications, LoggerInterface $logger, IEventDispatcher $events): HoneyTripwireService {
		$flag = new HoneyFlag();
		$flag->setId('flag-1');
		$flag->setSecretId('secret-1');
		$flag->setOwnerId('alice');
		$flags = $this->createMock(HoneyFlagMapper::class);
		$flags->method('findBySecretId')->willReturn($flag);
		$alerts = $this->createMock(HoneyAlertMapper::class);
		$alerts->method('findLatestForAccessor')->willReturn(null);
		$alerts->method('insert')->willReturnArgument(0);
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')->willReturnArgument(2);
		$admin = $this->createStub(IUser::class);
		$admin->method('getUID')->willReturn('root');
		$group = $this->createStub(IGroup::class);
		$group->method('getUsers')->willReturn([$admin]);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturnMap([['admin', $group]]);

		return new HoneyTripwireService(
			flagMapper: $flags,
			alertRecorder: new HoneyAlertRecorder(alertMapper: $alerts, appConfig: $config),
			groupManager: $groups,
			notificationService: $notifications,
			logger: $logger,
			eventDispatcher: $events,
		);
	}//end tripwire()

	/**
	 * Without a notification service nobody is paged, yet the access is still audited.
	 *
	 * @return void
	 */
	public function testWithoutANotificationServiceTheAccessIsOnlyAudited(): void {
		$events = $this->createMock(IEventDispatcher::class);
		$events->expects($this->once())->method('dispatchTyped');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');
		$logger->expects($this->never())->method('error');

		$raised = $this->tripwire(notifications: null, logger: $logger, events: $events)
			->raiseAlert(new HoneyAccess('secret-1', 'link_visitor', null, 'link', '198.51.100.4', 'Agent/2'));

		$this->assertTrue($raised);
	}//end testWithoutANotificationServiceTheAccessIsOnlyAudited()

	/**
	 * A page that fails for the owner is logged, and the admin is still paged.
	 *
	 * @return void
	 */
	public function testAFailedPageIsLoggedAndTheNextRecipientIsStillPaged(): void {
		$paged = [];
		$notifications = $this->createStub(NotificationService::class);
		$notifications->method('notify')->willReturnCallback(
			static function (string $subject, string $recipientId) use (&$paged): bool {
				if ($recipientId === 'alice') {
					throw new RuntimeException('push down');
				}

				$paged[] = $recipientId;
				return true;
			}
		);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'Keepiq: honey page failed for alice: push down',
			['app' => 'keepiq']
		);
		$logger->expects($this->never())->method('error');

		$raised = $this->tripwire(notifications: $notifications, logger: $logger, events: $this->createStub(IEventDispatcher::class))
			->raiseAlert(new HoneyAccess('secret-1', 'link_visitor', null, 'link', '198.51.100.4', 'Agent/2'));

		$this->assertTrue($raised);
		$this->assertSame(['root'], $paged);
	}//end testAFailedPageIsLoggedAndTheNextRecipientIsStillPaged()

	/**
	 * A failing alert write never blocks the observed access, and the failure is logged.
	 *
	 * @spec openspec/specs/honey-credentials/spec.md#scenario-tripwire-never-blocks-the-access-it-observes
	 *
	 * @return void
	 */
	public function testAFailedAlertWriteIsLoggedAndTheAccessStillSucceeds(): void {
		$flag = new HoneyFlag();
		$flag->setId('flag-1');
		$flag->setSecretId('secret-1');
		$flag->setOwnerId('alice');
		$flags = $this->createStub(HoneyFlagMapper::class);
		$flags->method('findBySecretId')->willReturn($flag);
		$alerts = $this->createStub(HoneyAlertMapper::class);
		$alerts->method('findLatestForAccessor')->willThrowException(new RuntimeException('db down'));
		$config = $this->createStub(IAppConfig::class);
		$config->method('getValueInt')->willReturnArgument(2);
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->never())->method('notify');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'Keepiq: honey alert failed for secret secret-1: db down',
			['app' => 'keepiq']
		);

		$tripwire = new HoneyTripwireService(
			flagMapper: $flags,
			alertRecorder: new HoneyAlertRecorder(alertMapper: $alerts, appConfig: $config),
			groupManager: $this->createStub(IGroupManager::class),
			notificationService: $notifications,
			logger: $logger,
			eventDispatcher: $this->createStub(IEventDispatcher::class),
		);

		$this->assertTrue($tripwire->raiseAlert(new HoneyAccess('secret-1', 'user', 'bob', 'ui')));
	}//end testAFailedAlertWriteIsLoggedAndTheAccessStillSucceeds()
}//end class
