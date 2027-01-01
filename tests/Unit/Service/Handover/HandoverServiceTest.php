<?php

/**
 * Unit tests for HandoverService.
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

use DateTime;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\Handover\PortalHandoverNoticeEvent;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\HandoverAudit;
use OCA\Keepiq\Service\Handover\HandoverCheck;
use OCA\Keepiq\Service\Handover\HandoverDraft;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverNotices;
use OCA\Keepiq\Service\Handover\HandoverService;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use OCA\Keepiq\Service\Handover\HandoverWriter;
use OCA\Keepiq\Service\Handover\PortalItemScope;
use OCA\Keepiq\Service\Handover\RotationApprovalService;
use OCP\IUser;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Creating, revoking and reminding about handovers.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverServiceTest extends TestCase {
	/**
	 * @var HandoverCheck&MockObject
	 */
	private $check;

	/**
	 * @var HandoverWriter&MockObject
	 */
	private $writer;

	/**
	 * @var PortalItemScope&MockObject
	 */
	private $scope;

	/**
	 * @var HandoverAudit&MockObject
	 */
	private $audit;

	/**
	 * @var HandoverNotices&MockObject
	 */
	private $notices;

	/**
	 * @var RotationApprovalService&MockObject
	 */
	private $approval;

	/**
	 * @var HandoverExpiry&MockObject
	 */
	private $expiry;

	/**
	 * @var ILimiter&MockObject
	 */
	private $limiter;

	/**
	 * Build the service with mocked collaborators.
	 *
	 * @return HandoverService
	 */
	private function service(): HandoverService {
		$this->check = $this->createMock(HandoverCheck::class);
		$this->writer = $this->createMock(HandoverWriter::class);
		$this->scope = $this->createMock(PortalItemScope::class);
		$this->audit = $this->createMock(HandoverAudit::class);
		$this->notices = $this->createMock(HandoverNotices::class);
		$this->approval = $this->createMock(RotationApprovalService::class);
		$this->expiry = $this->createMock(HandoverExpiry::class);
		$this->limiter = $this->createMock(ILimiter::class);
		return new HandoverService($this->check, $this->writer, $this->scope, $this->audit, $this->notices, $this->approval, $this->expiry, $this->limiter);
	}//end service()

	/**
	 * Build the staff user.
	 *
	 * @return IUser
	 */
	private function staff(): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('getDisplayName')->willReturn('Alice');
		return $user;
	}//end staff()

	/**
	 * Build a draft body with one item.
	 *
	 * @param array<string, mixed> $override Fields to change
	 *
	 * @return HandoverDraft
	 */
	private function draft(array $override = []): HandoverDraft {
		return new HandoverDraft(
			body: array_merge(
				[
					'clientOrganisationId' => 'org-1',
					'environmentRef' => 'env-1',
					'recipients' => ['portal:a'],
					'items' => [
						[
							'id' => '5b0c8f3e-7a1d-4c2e-9f00-1234567890ab',
							'secretId' => 'secret-1',
							'label' => 'API key',
							'type' => 'api_key',
							'fieldLabels' => ['Key'],
							'ciphertext' => base64_encode(random_bytes(64)),
							'nonce' => base64_encode(random_bytes(12)),
							'key' => base64_encode(random_bytes(32)),
						],
					],
					'expiryHours' => 24,
					'confirmationRequired' => true,
					'rotationAllowed' => true,
					'note' => '',
				],
				$override
			)
		);
	}//end draft()

	/**
	 * Build an item of handover h-1 in the given status.
	 *
	 * @param string $status The item status
	 *
	 * @return HandoverItem
	 */
	private function item(string $status = HandoverStatus::SENT): HandoverItem {
		$item = new HandoverItem();
		$item->setId('i-1');
		$item->setHandoverId('h-1');
		$item->setStatus($status);
		return $item;
	}//end item()

	/**
	 * Creating writes, audits and tells the portal that items wait.
	 *
	 * @return void
	 */
	public function testCreateWritesAuditsAndNotifies(): void {
		$service = $this->service();
		$handover = new Handover();
		$handover->setId('h-1');
		$this->check->method('check')->willReturn(['client' => []]);
		$this->writer->method('write')->willReturn([$handover, [$this->item()]]);
		$this->limiter->expects($this->once())->method('registerUserRequest');
		$this->audit->expects($this->once())->method('created');
		$this->notices->expects($this->once())->method('portal')->with(PortalHandoverNoticeEvent::KIND_WAITING, $handover, 1);

		$result = $service->create($this->draft(), $this->staff());
		$this->assertSame($handover, $result['handover']);
		$this->assertCount(1, $result['items']);
	}//end testCreateWritesAuditsAndNotifies()

	/**
	 * A rate limit hit is a 429 and nothing is written.
	 *
	 * @return void
	 */
	public function testCreateIsThrottled(): void {
		$service = $this->service();
		$this->limiter->method('registerUserRequest')->willThrowException($this->createStub(IRateLimitExceededException::class));
		$this->writer->expects($this->never())->method('write');

		try {
			$service->create($this->draft(), $this->staff());
			$this->fail('Expected a throttle refusal.');
		} catch (HandoverException $exception) {
			$this->assertSame('throttled', $exception->getCheck());
			$this->assertSame(429, $exception->getStatus());
		}
	}//end testCreateIsThrottled()

	/**
	 * A resend is noted on the old item, and an unknown old item is ignored.
	 *
	 * @return void
	 */
	public function testCreateNotesAResend(): void {
		$service = $this->service();
		$handover = new Handover();
		$handover->setId('h-2');
		$this->check->method('check')->willReturn([]);
		$this->writer->method('write')->willReturn([$handover, []]);
		$this->scope->method('load')->willReturnOnConsecutiveCalls([$this->item(), new Handover()]);
		$this->audit->expects($this->once())->method('item')->with(AuditEventTypes::HANDOVER_ITEM_RESENT);

		$service->create($this->draft(['resendOf' => '5b0c8f3e-7a1d-4c2e-9f00-1234567890ab']), $this->staff());
	}//end testCreateNotesAResend()

	/**
	 * Revoking an unseen item wipes it and audits the reason, trimmed.
	 *
	 * @return void
	 */
	public function testRevokeWipesAnUnseenItem(): void {
		$service = $this->service();
		$item = $this->item();
		$this->scope->method('load')->willReturn([$item, new Handover()]);
		$this->scope->expects($this->once())->method('updateWhereStatus')
			->with('i-1', [HandoverStatus::SENT], $this->callback(fn (array $set): bool => $set['status'] === HandoverStatus::REVOKED && $set['revoke_reason'] === 'lost' && $set['revoked_by'] === 'alice' && $set['revoked_at'] instanceof \DateTime && [$set['ciphertext'], $set['wrapped_key'], $set['nonce']] === [null, null, null]))
			->willReturn(1);
		$this->audit->expects($this->once())->method('item')->with(AuditEventTypes::HANDOVER_ITEM_REVOKED);

		$revoked = $service->revoke('i-1', '  lost ', $this->staff());
		$this->assertSame(HandoverStatus::REVOKED, $revoked->getStatus());
		$this->assertSame('lost', $revoked->getRevokeReason());
	}//end testRevokeWipesAnUnseenItem()

	/**
	 * An item that was already shown cannot be revoked.
	 *
	 * @return void
	 */
	public function testRevokeRefusesAShownItem(): void {
		$service = $this->service();
		$this->scope->method('load')->willReturn([$this->item(HandoverStatus::SHOWN), new Handover()]);
		$this->scope->method('updateWhereStatus')->willReturn(0);
		$this->audit->expects($this->never())->method('item');

		$this->expectException(HandoverException::class);
		$service->revoke('i-1', 'late', $this->staff());
	}//end testRevokeRefusesAShownItem()

	/**
	 * A waiting item is reminded once, and the next reminder waits a day.
	 *
	 * @return void
	 */
	public function testRemindSendsOnceADay(): void {
		$service = $this->service();
		$item = $this->item();
		$this->scope->method('load')->willReturn([$item, new Handover()]);
		$this->scope->expects($this->once())->method('save');
		$this->notices->expects($this->once())->method('portal')->with(PortalHandoverNoticeEvent::KIND_REMINDER);

		$result = $service->remind('i-1', $this->staff());
		$this->assertArrayHasKey('nextAt', $result);

		$item->setRemindedAt(new DateTime());
		try {
			$service->remind('i-1', $this->staff());
			$this->fail('Expected a reminder limit.');
		} catch (HandoverException $exception) {
			$this->assertSame('remind_limit', $exception->getCheck());
		}
	}//end testRemindSendsOnceADay()

	/**
	 * Only a waiting or shown item can be reminded.
	 *
	 * @return void
	 */
	public function testRemindRefusesAnExpiredItem(): void {
		$service = $this->service();
		$this->scope->method('load')->willReturn([$this->item(HandoverStatus::EXPIRED), new Handover()]);

		$this->expectException(HandoverException::class);
		$service->remind('i-1', $this->staff());
	}//end testRemindRefusesAnExpiredItem()

	/**
	 * A follow-up of a rotation request is checked first and recorded after the write.
	 *
	 * @return void
	 */
	public function testCreateRecordsARotationFollowUp(): void {
		$service = $this->service();
		$handover = new Handover();
		$handover->setId('h-3');
		$request = new \OCA\Keepiq\Db\RotationRequest();
		$this->check->method('check')->willReturn([]);
		$this->writer->method('write')->willReturn([$handover, [$this->item()]]);
		$this->approval->expects($this->once())->method('assertFollowUpAllowed')->with('5b0c8f3e-7a1d-4c2e-9f00-1234567890cd', ['secret-1'])->willReturn($request);
		$this->approval->expects($this->once())->method('recordFollowUp')->with($request, $handover, 'alice');

		$service->create($this->draft(['rotationRequestId' => '5b0c8f3e-7a1d-4c2e-9f00-1234567890cd']), $this->staff());
	}//end testCreateRecordsARotationFollowUp()

	/**
	 * A resend whose old item is gone is skipped without an audit entry.
	 *
	 * @return void
	 */
	public function testCreateIgnoresAResendOfAnUnknownItem(): void {
		$service = $this->service();
		$handover = new Handover();
		$handover->setId('h-4');
		$this->check->method('check')->willReturn([]);
		$this->writer->method('write')->willReturn([$handover, []]);
		$this->scope->method('load')->willThrowException(new HandoverException('Not found'));
		$this->audit->expects($this->never())->method('item');

		$service->create($this->draft(['resendOf' => '5b0c8f3e-7a1d-4c2e-9f00-1234567890ab']), $this->staff());
	}//end testCreateIgnoresAResendOfAnUnknownItem()
}//end class
