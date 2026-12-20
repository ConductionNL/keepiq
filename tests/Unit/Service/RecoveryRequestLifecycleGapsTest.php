<?php

/**
 * RecoveryRequestService: a new request ends the user's open ones, and the
 * user's own view reports a lapsed open request as expired.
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
use OCA\Keepiq\Db\RecoveryApprovalMapper;
use OCA\Keepiq\Db\RecoveryEnrolment;
use OCA\Keepiq\Db\RecoveryEnrolmentMapper;
use OCA\Keepiq\Db\RecoveryRequest;
use OCA\Keepiq\Db\RecoveryRequestMapper;
use OCA\Keepiq\Service\NotificationService;
use OCA\Keepiq\Service\RecoveryAudit;
use OCA\Keepiq\Service\RecoveryEnrolmentService;
use OCA\Keepiq\Service\RecoveryKeyService;
use OCA\Keepiq\Service\RecoveryPolicyService;
use OCA\Keepiq\Service\RecoveryRequestService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(RecoveryRequestService::class)]
#[UsesClass(RecoveryRequest::class)]
#[UsesClass(RecoveryEnrolment::class)]
class RecoveryRequestLifecycleGapsTest extends TestCase {
	/**
	 * The request rows.
	 *
	 * @var RecoveryRequestMapper&MockObject
	 */
	private RecoveryRequestMapper&MockObject $requests;

	/**
	 * The current enrolment lookup.
	 *
	 * @var RecoveryEnrolmentService&MockObject
	 */
	private RecoveryEnrolmentService&MockObject $enrolment;

	/**
	 * The service under test.
	 *
	 * @return RecoveryRequestService
	 */
	private function service(): RecoveryRequestService {
		$this->requests  = $this->createMock(originalClassName: RecoveryRequestMapper::class);
		$this->enrolment = $this->createMock(originalClassName: RecoveryEnrolmentService::class);
		$policy          = $this->createMock(originalClassName: RecoveryPolicyService::class);
		$policy->method('policy')->willReturn('optional');
		$policy->method('officers')->willReturn([]);

		return new RecoveryRequestService(
			requests: $this->requests,
			approvals: $this->createMock(originalClassName: RecoveryApprovalMapper::class),
			enrolments: $this->createMock(originalClassName: RecoveryEnrolmentMapper::class),
			enrolment: $this->enrolment,
			keys: $this->createMock(originalClassName: RecoveryKeyService::class),
			policy: $policy,
			notifications: $this->createMock(originalClassName: NotificationService::class),
			audit: $this->createMock(originalClassName: RecoveryAudit::class),
		);
	}//end service()

	/**
	 * A request row.
	 *
	 * @param string        $id      The request id
	 * @param string        $status  Its status
	 * @param DateTime|null $expires When it lapses
	 *
	 * @return RecoveryRequest
	 */
	private function request(string $id, string $status, ?DateTime $expires): RecoveryRequest {
		$request = new RecoveryRequest();
		$request->setId($id);
		$request->setUserId('alice');
		$request->setStatus($status);
		$request->setPurpose('password');
		$request->setExpiresAt($expires);
		$request->setSealedResult('sealed-' . $id);

		return $request;
	}//end request()

	/**
	 * A new request expires the user's open ones and drops their sealed
	 * result; closed ones are left alone.
	 *
	 * @return void
	 */
	public function testCreateEndsTheUsersOpenRequests(): void {
		$service = $this->service();
		$enrolment = new RecoveryEnrolment();
		$enrolment->setSuiteId('suite-1');
		$this->enrolment->method('current')->with(userId: 'alice')->willReturn($enrolment);
		$open   = $this->request(id: 'r-open', status: RecoveryRequestService::STATUS_APPROVED, expires: new DateTime('+1 day'));
		$closed = $this->request(id: 'r-closed', status: RecoveryRequestService::STATUS_DECLINED, expires: null);
		$this->requests->method('findByUser')->with('alice')->willReturn([$open, $closed]);
		$this->requests->expects($this->once())->method('update')->with($open);
		$this->requests->method('insert')->willReturnArgument(0);

		$created = $service->create(userId: 'alice', publicKey: base64_encode(str_repeat('k', 32)));

		$this->assertSame(expected: RecoveryRequestService::STATUS_PENDING, actual: $created->getStatus());
		$this->assertSame(expected: RecoveryRequestService::STATUS_EXPIRED, actual: $open->getStatus());
		$this->assertNull($open->getSealedResult());
		$this->assertSame(expected: RecoveryRequestService::STATUS_DECLINED, actual: $closed->getStatus());
		$this->assertSame(expected: 'sealed-r-closed', actual: $closed->getSealedResult());
	}//end testCreateEndsTheUsersOpenRequests()

	/**
	 * A new request is pending for 72 hours and every officer is told.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/organisation-account-recovery/spec.md#scenario-forgotten-password-starts-a-request
	 */
	public function testANewRequestIsPendingFor72HoursAndEveryOfficerIsTold(): void {
		$this->service();
		$enrolment = new RecoveryEnrolment();
		$enrolment->setSuiteId('suite-1');
		$this->enrolment->method('current')->with(userId: 'alice')->willReturn($enrolment);
		$this->requests->method('findByUser')->willReturn([]);
		$this->requests->method('insert')->willReturnArgument(0);

		$policy = $this->createMock(originalClassName: RecoveryPolicyService::class);
		$policy->method('policy')->willReturn('optional');
		$policy->method('officers')->willReturn(['olga', 'omar']);
		$told = [];
		$notifications = $this->createMock(originalClassName: NotificationService::class);
		$notifications->method('notify')->willReturnCallback(
			static function (string $subject, string $recipientId) use (&$told): bool {
				$told[] = $subject . ':' . $recipientId;
				return true;
			}
		);
		$service = new RecoveryRequestService(
			requests: $this->requests,
			approvals: $this->createMock(originalClassName: RecoveryApprovalMapper::class),
			enrolments: $this->createMock(originalClassName: RecoveryEnrolmentMapper::class),
			enrolment: $this->enrolment,
			keys: $this->createMock(originalClassName: RecoveryKeyService::class),
			policy: $policy,
			notifications: $notifications,
			audit: $this->createMock(originalClassName: RecoveryAudit::class),
		);

		$before  = time();
		$created = $service->create(userId: 'alice', publicKey: base64_encode(str_repeat('k', 32)));

		$this->assertSame(expected: RecoveryRequestService::STATUS_PENDING, actual: $created->getStatus());
		$lapse = $created->getExpiresAt()?->getTimestamp() - $before;
		$this->assertGreaterThanOrEqual(72 * 3600, $lapse);
		$this->assertLessThan(72 * 3600 + 60, $lapse);
		$this->assertSame(['recovery_requested:olga', 'recovery_requested:omar'], $told);
	}//end testANewRequestIsPendingFor72HoursAndEveryOfficerIsTold()

	/**
	 * A pending request past its expiry is shown to the user as expired.
	 *
	 * @return void
	 */
	public function testForUserReportsALapsedOpenRequestAsExpired(): void {
		$service = $this->service();
		$this->requests->method('findByUser')->willReturn(
			[$this->request(id: 'r-1', status: RecoveryRequestService::STATUS_PENDING, expires: new DateTime('-1 hour'))]
		);

		$view = $service->forUser(userId: 'alice');

		$this->assertSame(expected: 'r-1', actual: $view['id']);
		$this->assertSame(expected: RecoveryRequestService::STATUS_EXPIRED, actual: $view['status']);
	}//end testForUserReportsALapsedOpenRequestAsExpired()
}//end class
