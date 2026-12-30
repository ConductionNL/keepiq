<?php

/**
 * Keepiq FederatedInboundService Test
 *
 * @category Tests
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

use OCA\Keepiq\Db\FederatedInbound;
use OCA\Keepiq\Db\FederatedInboundMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\FederatedCopyDeclineService;
use OCA\Keepiq\Service\FederatedCopyService;
use OCA\Keepiq\Service\FederatedInboundService;
use OCA\Keepiq\Service\FederatedShareAuditTrail;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Accepting and declining a federated share is only possible for the recipient, while it is pending.
 */
#[CoversClass(FederatedInboundService::class)]
#[UsesClass(FederatedInbound::class)]
#[UsesClass(Secret::class)]
#[UsesTrait(StringPrimaryKey::class)]
class FederatedInboundServiceTest extends TestCase {

	/**
	 * The inbound mapper.
	 *
	 * @var FederatedInboundMapper&MockObject
	 */
	private FederatedInboundMapper&MockObject $mapper;

	/**
	 * The copy service.
	 *
	 * @var FederatedCopyService&MockObject
	 */
	private FederatedCopyService&MockObject $copies;

	/**
	 * The audit trail.
	 *
	 * @var FederatedShareAuditTrail&MockObject
	 */
	private FederatedShareAuditTrail&MockObject $audit;

	/**
	 * The service that tells the sender about a decline.
	 *
	 * @var FederatedCopyDeclineService&MockObject
	 */
	private FederatedCopyDeclineService&MockObject $declines;

	/**
	 * The service under test.
	 *
	 * @var FederatedInboundService
	 */
	private FederatedInboundService $service;

	/**
	 * Build the service over mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper   = $this->createMock(type: FederatedInboundMapper::class);
		$this->copies   = $this->createMock(type: FederatedCopyService::class);
		$this->audit    = $this->createMock(type: FederatedShareAuditTrail::class);
		$this->declines = $this->createMock(type: FederatedCopyDeclineService::class);
		$this->service  = new FederatedInboundService(
			inboundMapper: $this->mapper,
			copies: $this->copies,
			audit: $this->audit,
			declines: $this->declines
		);
	}//end setUp()

	/**
	 * An inbound row for a recipient.
	 *
	 * @param string $recipient The recipient's user ID
	 * @param string $status    The row's status
	 *
	 * @return FederatedInbound
	 */
	private function row(string $recipient='alice', string $status=FederatedInbound::STATUS_PENDING): FederatedInbound {
		$row = new FederatedInbound();
		$row->setRecipientUid($recipient);
		$row->setStatus($status);

		return $row;
	}//end row()

	/**
	 * The recipient's shares are listed from the mapper.
	 *
	 * @return void
	 */
	public function testListForReturnsTheRecipientsRows(): void {
		$rows = [$this->row()];
		$this->mapper->expects($this->once())->method('findByRecipient')->with(recipientUid: 'alice')->willReturn($rows);

		$this->assertSame(expected: $rows, actual: $this->service->listFor(userId: 'alice'));
	}//end testListForReturnsTheRecipientsRows()

	/**
	 * Accepting makes the copy, links it to the row, marks it accepted and audits it.
	 *
	 * @return void
	 */
	public function testAcceptLinksTheCopyAndMarksTheRowAccepted(): void {
		$row  = $this->row();
		$copy = new Secret();
		$copy->setId('copy-1');
		$this->mapper->method('findById')->with(id: 'in-1')->willReturn($row);
		$this->copies->expects($this->once())->method('pullNew')->with(row: $row)->willReturn($copy);
		$this->mapper->expects($this->once())->method('update')->willReturnArgument(0);
		$this->audit->expects($this->once())->method('recordInbound')->with(
			eventType: AuditEventTypes::FEDERATED_SHARE_ACCEPTED,
			row: $row,
			actorId: 'alice'
		);

		$result = $this->service->accept(id: 'in-1', userId: 'alice');

		$this->assertSame(expected: 'copy-1', actual: $result->getSecretId());
		$this->assertSame(expected: FederatedInbound::STATUS_ACCEPTED, actual: $result->getStatus());
		$this->assertNotNull(actual: $result->getUpdatedAt());
	}//end testAcceptLinksTheCopyAndMarksTheRowAccepted()

	/**
	 * Declining marks the row declined, audits it and tells the sender.
	 *
	 * @return void
	 */
	public function testDeclineMarksTheRowDeclinedAndTellsTheSender(): void {
		$row = $this->row();
		$this->mapper->method('findById')->willReturn($row);
		$this->copies->expects($this->never())->method('pullNew');
		$this->mapper->expects($this->once())->method('update')->willReturnArgument(0);
		$this->audit->expects($this->once())->method('recordInbound')->with(
			eventType: AuditEventTypes::FEDERATED_SHARE_DECLINED,
			row: $row,
			actorId: 'alice'
		);
		$this->declines->expects($this->once())->method('tellOwner')->with(row: $row);

		$result = $this->service->decline(id: 'in-1', userId: 'alice');

		$this->assertSame(expected: FederatedInbound::STATUS_DECLINED, actual: $result->getStatus());
	}//end testDeclineMarksTheRowDeclinedAndTellsTheSender()

	/**
	 * Declining works without a service to tell the sender.
	 *
	 * @return void
	 */
	public function testDeclineWithoutADeclineServiceStillDeclines(): void {
		$service = new FederatedInboundService(inboundMapper: $this->mapper, copies: $this->copies, audit: $this->audit);
		$this->mapper->method('findById')->willReturn($this->row());
		$this->mapper->method('update')->willReturnArgument(0);

		$result = $service->decline(id: 'in-1', userId: 'alice');

		$this->assertSame(expected: FederatedInbound::STATUS_DECLINED, actual: $result->getStatus());
	}//end testDeclineWithoutADeclineServiceStillDeclines()

	/**
	 * An unknown share, another user's share and a share that is no longer pending all read as not found,
	 * and nothing is changed.
	 *
	 * @return void
	 */
	public function testAcceptAndDeclineRefuseAnythingThatIsNotAPendingShareOfTheUser(): void {
		$this->mapper->method('findById')->willReturnOnConsecutiveCalls(
			$this->row(recipient: 'mallory'),
			$this->row(status: FederatedInbound::STATUS_ACCEPTED),
			$this->row(recipient: 'mallory'),
			$this->row(status: FederatedInbound::STATUS_DECLINED)
		);
		$this->copies->expects($this->never())->method('pullNew');
		$this->mapper->expects($this->never())->method('update');
		$this->audit->expects($this->never())->method('recordInbound');

		foreach (['accept', 'accept', 'decline', 'decline'] as $action) {
			try {
				$this->service->$action(id: 'in-1', userId: 'alice');
				$this->fail(message: 'Expected NotFoundException for '.$action);
			} catch (NotFoundException $e) {
				$this->assertSame(expected: 'Share not found', actual: $e->getMessage());
			}
		}
	}//end testAcceptAndDeclineRefuseAnythingThatIsNotAPendingShareOfTheUser()

	/**
	 * A share that does not exist reads as not found.
	 *
	 * @return void
	 */
	public function testAnUnknownShareIsNotFound(): void {
		$this->mapper->method('findById')->willThrowException(new DoesNotExistException(''));

		$this->expectException(exception: NotFoundException::class);
		$this->expectExceptionMessage(message: 'Share not found');

		$this->service->accept(id: 'missing', userId: 'alice');
	}//end testAnUnknownShareIsNotFound()
}
