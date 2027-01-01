<?php

/**
 * ApplicationLifecycleService: the refusals of register, approve and reject,
 * and a pending registration without an admin group or with a failing notifier.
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
use OCA\Keepiq\Db\Application;
use OCA\Keepiq\Db\ApplicationMapper;
use OCA\Keepiq\Service\ApplicationAuditTrail;
use OCA\Keepiq\Service\ApplicationLifecycleService;
use OCA\Keepiq\Service\ApplicationSuiteProvisioner;
use OCA\Keepiq\Service\NewApplication;
use OCA\Keepiq\Service\NotificationService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Refusals of the application lifecycle.
 *
 * @spec openspec/specs/application-mgmt/spec.md
 */
#[CoversClass(ApplicationLifecycleService::class)]
#[UsesClass(Application::class)]
#[UsesClass(NewApplication::class)]
#[AllowMockObjectsWithoutExpectations]
class ApplicationLifecycleRefusalsTest extends TestCase {

	/**
	 * The application mapper double.
	 *
	 * @var ApplicationMapper&MockObject
	 */
	private ApplicationMapper&MockObject $mapper;

	/**
	 * The group manager double.
	 *
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager&MockObject $groups;

	/**
	 * The notifier double.
	 *
	 * @var NotificationService&MockObject
	 */
	private NotificationService&MockObject $notifications;

	/**
	 * The warnings logged.
	 *
	 * @var string[]
	 */
	private array $warnings = [];

	/**
	 * The applications on record, by id.
	 *
	 * @var array<string,Application>
	 */
	private array $rows = [];

	/**
	 * Set up the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(ApplicationMapper::class);
		$this->mapper->method('findById')->willReturnCallback(
			fn (string $id): Application => $this->rows[$id] ?? throw new DoesNotExistException('none')
		);
		$this->mapper->method('insert')->willReturnArgument(0);
		$this->groups = $this->createMock(IGroupManager::class);
		$this->notifications = $this->createMock(NotificationService::class);
	}//end setUp()

	/**
	 * The service under test.
	 *
	 * @return ApplicationLifecycleService
	 */
	private function service(): ApplicationLifecycleService {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message): void {
			$this->warnings[] = $message;
		});

		return new ApplicationLifecycleService(
			mapper: $this->mapper,
			groupManager: $this->groups,
			logger: $logger,
			notificationService: $this->notifications,
			suiteProvisioner: $this->createStub(ApplicationSuiteProvisioner::class),
			auditTrail: $this->createStub(ApplicationAuditTrail::class),
		);
	}//end service()

	/**
	 * Store an application in the given status.
	 *
	 * @param string $id     The id
	 * @param string $status The status
	 *
	 * @return Application
	 */
	private function application(string $id, string $status): Application {
		$row = new Application();
		$row->setId($id);
		$row->setName('Backup robot');
		$row->setType(Application::TYPE_INTERNAL);
		$row->setStatus($status);
		$this->rows[$id] = $row;
		return $row;
	}//end application()

	/**
	 * Run a call and return the message of the InvalidArgumentException it threw.
	 *
	 * @param callable $call The call
	 *
	 * @return string
	 */
	private static function refusal(callable $call): string {
		try {
			$call();
		} catch (InvalidArgumentException $exception) {
			return $exception->getMessage();
		}

		self::fail('Expected a refusal');
	}//end refusal()

	/**
	 * A registration without a name or with an unknown type is refused before anything is stored.
	 *
	 * @return void
	 */
	public function testARegistrationNeedsANameAndAKnownType(): void {
		$this->mapper->expects($this->never())->method('insert');

		$this->assertSame('name is required', self::refusal(fn () => $this->service()->register(application: new NewApplication(name: '', description: null, type: Application::TYPE_INTERNAL, csr: null), userId: 'alice', isAdmin: false)));
		$this->assertSame('type must be internal or external', self::refusal(fn () => $this->service()->register(application: new NewApplication(name: 'Robot', description: null, type: 'partner', csr: null), userId: 'alice', isAdmin: false)));
	}//end testARegistrationNeedsANameAndAKnownType()

	/**
	 * Only an admin approves, only an existing and pending application.
	 *
	 * @return void
	 */
	public function testApprovalRefusals(): void {
		$this->application(id: 'active', status: Application::STATUS_ACTIVE);
		$this->mapper->expects($this->never())->method('update');

		$this->assertSame('Only an administrator may approve applications', self::refusal(fn () => $this->service()->approve(applicationId: 'active', adminUserId: 'bob', isAdmin: false)));
		$this->assertSame('Application not found', self::refusal(fn () => $this->service()->approve(applicationId: 'nope', adminUserId: 'admin', isAdmin: true)));
		$this->assertSame('Application is not pending', self::refusal(fn () => $this->service()->approve(applicationId: 'active', adminUserId: 'admin', isAdmin: true)));
	}//end testApprovalRefusals()

	/**
	 * Only a pending application can be rejected; an active one is kept.
	 *
	 * @return void
	 */
	public function testAnActiveApplicationIsNotRejected(): void {
		$this->application(id: 'active', status: Application::STATUS_ACTIVE);
		$this->mapper->expects($this->never())->method('delete');

		$this->application(id: 'pending', status: Application::STATUS_PENDING);
		$this->assertSame('Only an administrator may reject applications', self::refusal(fn () => $this->service()->reject(applicationId: 'pending', adminUserId: 'bob', isAdmin: false)));
		$this->assertSame('Only pending applications may be rejected', self::refusal(fn () => $this->service()->reject(applicationId: 'active', adminUserId: 'admin', isAdmin: true)));
	}//end testAnActiveApplicationIsNotRejected()

	/**
	 * Without an admin group a pending registration still succeeds and notifies nobody.
	 *
	 * @return void
	 */
	public function testAPendingRegistrationWithoutAnAdminGroupNotifiesNobody(): void {
		$this->groups->method('get')->willReturnMap([['admin', null]]);
		$this->notifications->expects($this->never())->method('notify');

		$row = $this->service()->register(application: new NewApplication(name: 'Robot', description: null, type: Application::TYPE_EXTERNAL, csr: null), userId: 'alice', isAdmin: false);

		$this->assertTrue($row->isPending());
		$this->assertSame([], $this->warnings);
	}//end testAPendingRegistrationWithoutAnAdminGroupNotifiesNobody()

	/**
	 * A failing notifier is logged as a warning and the registration still succeeds.
	 *
	 * @return void
	 */
	public function testAFailingNotifierDoesNotBlockTheRegistration(): void {
		$admin = $this->createStub(IUser::class);
		$admin->method('getUID')->willReturn('admin');
		$group = $this->createStub(IGroup::class);
		$group->method('getUsers')->willReturn([$admin]);
		$this->groups->method('get')->willReturn($group);
		$this->notifications->method('notify')->willThrowException(new RuntimeException('notifier down'));

		$row = $this->service()->register(application: new NewApplication(name: 'Robot', description: null, type: Application::TYPE_EXTERNAL, csr: null), userId: null, isAdmin: false);

		$this->assertSame('Robot', $row->getName());
		$this->assertSame(['Failed to dispatch app_pending notifications: notifier down'], $this->warnings);
	}//end testAFailingNotifierDoesNotBlockTheRegistration()
}//end class
