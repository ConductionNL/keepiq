<?php

/**
 * A script approves a pending application through the admin API.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/admin-api/spec.md#requirement-admin-api-covers-the-administration-jobs
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\Application;
use OCA\Keepiq\Db\ApplicationMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\ApplicationAuditTrail;
use OCA\Keepiq\Service\ApplicationLifecycleService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IGroupManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The approval of `ci-runner` by the service account `svc-apps` (whose group
 * holds the applications area, so AdminApplicationController passes it on as
 * an administrator) records that account as approver and in the audit trail.
 */
class ApplicationApproveByScriptTest extends TestCase {

	/**
	 * Scenario "Script approves a pending application".
	 *
	 * @return void
	 *
	 * @spec openspec/specs/admin-api/spec.md#scenario-script-approves-a-pending-application
	 */
	public function testTheServiceAccountIsTheRecordedAndAuditedApprover(): void {
		$pending = new Application();
		$pending->setId('app-ci');
		$pending->setName('ci-runner');
		$pending->setStatus(Application::STATUS_PENDING);

		$mapper = $this->createMock(ApplicationMapper::class);
		$mapper->method('findById')->willReturnMap([['app-ci', $pending]]);
		$mapper->expects($this->once())->method('update')->willReturnArgument(0);

		$events = [];
		$dispatcher = $this->createStub(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			static function (object $event) use (&$events): void {
				$events[] = $event;
			}
		);

		$lifecycle = new ApplicationLifecycleService(
			mapper: $mapper,
			groupManager: $this->createStub(IGroupManager::class),
			logger: new NullLogger(),
			auditTrail: new ApplicationAuditTrail($dispatcher),
		);

		$approved = $lifecycle->approve(applicationId: 'app-ci', adminUserId: 'svc-apps', isAdmin: true);

		$this->assertSame(Application::STATUS_ACTIVE, $approved->getStatus());
		$this->assertSame('svc-apps', $approved->getApprovedBy());
		$audits = array_values(array_filter($events, static fn (object $e): bool => $e instanceof AuditEvent));
		$this->assertCount(1, $audits);
		$this->assertSame(AuditEventTypes::APPLICATION_APPROVED, $audits[0]->getEventType());
		$this->assertSame('svc-apps', $audits[0]->getActorId());
		$this->assertSame('app-ci', $audits[0]->getObjectId());
		$this->assertSame('ci-runner', $audits[0]->getObjectName());
	}//end testTheServiceAccountIsTheRecordedAndAuditedApprover()
}//end class
