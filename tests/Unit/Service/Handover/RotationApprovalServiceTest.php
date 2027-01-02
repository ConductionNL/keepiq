<?php

/**
 * Unit tests for RotationApprovalService.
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
use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretVersionMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\HandoverAudit;
use OCA\Keepiq\Service\Handover\HandoverLog;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use OCA\Keepiq\Service\Handover\PortalItemScope;
use OCA\Keepiq\Service\Handover\RotationAlerts;
use OCA\Keepiq\Service\Handover\RotationApprovalService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Staff handling of a client's rotation request.
 */
#[AllowMockObjectsWithoutExpectations]
class RotationApprovalServiceTest extends TestCase {
	/**
	 * @var RotationRequestMapper&MockObject
	 */
	private $requests;

	/**
	 * @var PortalItemScope&MockObject
	 */
	private $scope;

	/**
	 * @var SecretMapper&MockObject
	 */
	private $secrets;

	/**
	 * @var SecretVersionMapper&MockObject
	 */
	private $versions;

	/**
	 * @var HandoverAudit&MockObject
	 */
	private $audit;

	/**
	 * @var RotationAlerts&MockObject
	 */
	private $alerts;

	/**
	 * @var HandoverLog&MockObject
	 */
	private $log;

	/**
	 * Build the service with mocked collaborators.
	 *
	 * @return RotationApprovalService
	 */
	private function service(): RotationApprovalService {
		$this->requests = $this->createMock(RotationRequestMapper::class);
		$this->scope = $this->createMock(PortalItemScope::class);
		$this->secrets = $this->createMock(SecretMapper::class);
		$this->versions = $this->createMock(SecretVersionMapper::class);
		$this->audit = $this->createMock(HandoverAudit::class);
		$this->alerts = $this->createMock(RotationAlerts::class);
		$this->log = $this->createMock(HandoverLog::class);
		return new RotationApprovalService($this->requests, $this->scope, $this->secrets, $this->versions, $this->audit, $this->alerts, $this->log);
	}//end service()

	/**
	 * Build a request in a state, and make the mapper find it.
	 *
	 * @param string $state The request state
	 *
	 * @return RotationRequest
	 */
	private function request(string $state = 'open'): RotationRequest {
		$request = new RotationRequest();
		$request->setId('r-1');
		$request->setItemId('i-1');
		$request->setSecretId('s-1');
		$request->setReference('RV-1');
		$request->setState($state);
		$request->setStepsSkipped(false);
		$request->setCreatedAt(new DateTime('2026-12-01 10:00:00'));
		$this->requests->method('findById')->willReturnCallback(
			fn (string $id): RotationRequest => $id === 'r-1' ? $request : throw new DoesNotExistException('x')
		);
		return $request;
	}//end request()

	/**
	 * Make the scope load an item that was in a status before the request.
	 *
	 * @param string|null $before The status before rotation was requested
	 *
	 * @return HandoverItem
	 */
	private function loaded(?string $before = HandoverStatus::SHOWN): HandoverItem {
		$item = new HandoverItem();
		$item->setId('i-1');
		$item->setLabel('API key');
		$item->setStatusBefore($before);
		$handover = new Handover();
		$handover->setId('h-1');
		$this->scope->method('load')->willReturn([$item, $handover]);
		return $item;
	}//end loaded()

	/**
	 * Make the vault secret's key newer or older than the request.
	 *
	 * @param string $keyUpdated The key update time
	 *
	 * @return void
	 */
	private function vault(string $keyUpdated): void {
		$secret = new Secret();
		$secret->setId('s-1');
		$secret->setOwnerId('bob');
		$secret->setKeyUpdatedAt(new DateTime($keyUpdated));
		$this->secrets->method('findById')->willReturn($secret);
		$this->versions->method('nextVersionNumber')->willReturn(3);
	}//end vault()

	/**
	 * Assert that a call is refused by the named check.
	 *
	 * @param callable $call The call that must throw
	 * @param string $check The expected check
	 *
	 * @return void
	 */
	private function assertRefusedBy(callable $call, string $check): void {
		try {
			$call();
			$this->fail('Expected the ' . $check . ' check to refuse.');
		} catch (HandoverException $exception) {
			$this->assertSame($check, $exception->getCheck());
		}
	}//end assertRefusedBy()

	/**
	 * The open list skips a request whose item is gone.
	 *
	 * @return void
	 */
	public function testListOpenSkipsRequestsWithoutAnItem(): void {
		$service = $this->service();
		$this->requests->method('findByStates')->willReturn([$this->request(), $this->request()]);
		$item = new HandoverItem();
		$item->setLabel('API key');
		$handover = new Handover();
		$handover->setClientOrganisationName('Acme');
		$calls = 0;
		$this->scope->method('load')->willReturnCallback(
			function () use (&$calls, $item, $handover): array {
				$calls++;
				return $calls === 1 ? [$item, $handover] : throw new HandoverException('Not found');
			}
		);

		$rows = $service->listOpen();
		$this->assertCount(1, $rows);
		$this->assertSame('Acme', $rows[0]['clientOrganisationName']);
		$this->assertSame('API key', $rows[0]['label']);
	}//end testListOpenSkipsRequestsWithoutAnItem()

	/**
	 * The detail shows the vault state, the skip option and the timeline.
	 *
	 * @return void
	 */
	public function testDetailShowsVaultStateAndTimeline(): void {
		$service = $this->service();
		$this->request();
		$this->loaded(HandoverStatus::EXPIRED);
		$this->vault('2026-12-02 10:00:00');
		$this->log->method('lines')->willReturn([['text' => 'x']]);

		$detail = $service->detail('r-1');
		$this->assertTrue($detail['canSkipSteps']);
		$this->assertTrue($detail['secret']['rotatedSinceRequest']);
		$this->assertSame(3, $detail['secret']['version']);
		$this->assertSame('bob', $detail['secret']['ownerId']);
		$this->assertSame('s-1', $detail['secret']['id']);
		$this->assertSame([['text' => 'x']], $detail['timeline']);
	}//end testDetailShowsVaultStateAndTimeline()

	/**
	 * The detail names the three steps and the one the request waits on.
	 *
	 * @return void
	 */
	public function testDetailNamesTheStepItWaitsOn(): void {
		$service = $this->service();
		$request = $this->request();
		$this->loaded();
		$this->vault(keyUpdated: '2026-12-02 10:00:00');

		$detail = $service->detail('r-1');
		$this->assertSame(expected: ['vault', 'target', 'handover'], actual: array_column($detail['steps'], 'id'));
		$this->assertSame(expected: 'vault', actual: $detail['currentStep']);

		$request->setStepVaultAt(new DateTime());
		$this->assertSame(expected: 'target', actual: $service->detail('r-1')['currentStep']);

		$request->setStepTargetAt(new DateTime());
		$this->assertSame(expected: 'handover', actual: $service->detail('r-1')['currentStep']);

		$request->setStepHandoverAt(new DateTime());
		$this->assertSame(expected: '', actual: $service->detail('r-1')['currentStep']);
	}//end testDetailNamesTheStepItWaitsOn()

	/**
	 * Skipped steps count as done, so a skipped request waits on the handover.
	 *
	 * @return void
	 */
	public function testSkippedStepsWaitOnTheHandover(): void {
		$service = $this->service();
		$request = $this->request();
		$this->loaded();
		$this->vault(keyUpdated: '2026-12-02 10:00:00');
		$request->setStepsSkipped(true);

		$this->assertSame(expected: 'handover', actual: $service->detail('r-1')['currentStep']);
	}//end testSkippedStepsWaitOnTheHandover()

	/**
	 * A secret that cannot be read leaves the secret block empty.
	 *
	 * @return void
	 */
	public function testDetailSurvivesAMissingSecret(): void {
		$service = $this->service();
		$this->request();
		$this->loaded();
		$this->secrets->method('findById')->willThrowException(new DoesNotExistException('x'));

		$this->assertNull($service->detail('r-1')['secret']);
	}//end testDetailSurvivesAMissingSecret()

	/**
	 * The vault step needs a newer key, the target step needs the vault step first.
	 *
	 * @return void
	 */
	public function testStepsRunInOrder(): void {
		$service = $this->service();
		$request = $this->request();
		$this->loaded();
		$this->vault('2026-11-01 10:00:00');

		$this->assertRefusedBy(fn () => $service->markVault('r-1', 'alice'), 'vault_step');
		$this->assertRefusedBy(fn () => $service->markTarget('r-1', 'alice'), 'target_step');

		$request->setStepVaultAt(new DateTime());
		$this->audit->expects($this->once())->method('item')->with(AuditEventTypes::ROTATION_REQUEST_STEP);
		$done = $service->markTarget('r-1', 'alice');
		$this->assertSame('in_progress', $done->getState());
		$this->assertSame('alice', $done->getStepTargetBy());
	}//end testStepsRunInOrder()

	/**
	 * A newer vault key lets the vault step through.
	 *
	 * @return void
	 */
	public function testVaultStepPassesAfterRotation(): void {
		$service = $this->service();
		$this->request();
		$this->loaded();
		$this->vault('2026-12-05 10:00:00');
		$this->requests->expects($this->once())->method('update');

		$request = $service->markVault('r-1', 'alice');
		$this->assertSame('alice', $request->getStepVaultBy());
	}//end testVaultStepPassesAfterRotation()

	/**
	 * Only an item that expired unseen may skip the steps.
	 *
	 * @return void
	 */
	public function testSkipIsOnlyForUnseenExpiredItems(): void {
		$service = $this->service();
		$this->request();
		$this->loaded(HandoverStatus::SHOWN);
		$this->assertRefusedBy(fn () => $service->skipSteps('r-1', 'alice'), 'skip');

		$other = $this->service();
		$this->request();
		$this->loaded(HandoverStatus::EXPIRED);
		$this->assertTrue($other->skipSteps('r-1', 'alice')->getStepsSkipped());
	}//end testSkipIsOnlyForUnseenExpiredItems()

	/**
	 * Declining needs a reason, restores the item and tells the portal.
	 *
	 * @return void
	 */
	public function testDeclineRestoresTheItem(): void {
		$service = $this->service();
		$this->request();
		$this->loaded(HandoverStatus::CONFIRMED);
		$this->assertRefusedBy(fn () => $service->decline('r-1', 'alice', 'Alice', '  '), 'decline');

		$this->scope->expects($this->once())->method('updateWhereStatus')
			->with('i-1', [HandoverStatus::ROTATION_REQUESTED], ['status' => HandoverStatus::CONFIRMED, 'status_before' => null]);
		$this->audit->expects($this->once())->method('item')->with(AuditEventTypes::ROTATION_REQUEST_DECLINED);
		$this->alerts->expects($this->once())->method('progress');

		$declined = $service->decline('r-1', 'alice', 'Alice', ' not needed ');
		$this->assertSame('declined', $declined->getState());
		$this->assertSame('not needed', $declined->getDeclineReason());
	}//end testDeclineRestoresTheItem()

	/**
	 * A closed or unknown request is refused.
	 *
	 * @return void
	 */
	public function testClosedAndUnknownRequestsAreRefused(): void {
		$service = $this->service();
		$this->request('closed');

		$this->assertRefusedBy(fn () => $service->decline('r-1', 'alice', 'Alice', 'x'), 'state');
		$this->assertRefusedBy(fn () => $service->detail('nope'), 'request');
	}//end testClosedAndUnknownRequestsAreRefused()

	/**
	 * A follow-up needs both steps (or the skip) and must hand over the requested secret.
	 *
	 * @return void
	 */
	public function testFollowUpNeedsTheStepsAndTheSecret(): void {
		$service = $this->service();
		$request = $this->request('in_progress');
		$this->assertRefusedBy(fn () => $service->assertFollowUpAllowed('r-1', ['s-1']), 'handover_step');

		$request->setStepVaultAt(new DateTime());
		$request->setStepTargetAt(new DateTime());
		$this->assertRefusedBy(fn () => $service->assertFollowUpAllowed('r-1', ['other']), 'handover_step');
		$this->assertSame($request, $service->assertFollowUpAllowed('r-1', ['s-1']));
	}//end testFollowUpNeedsTheStepsAndTheSecret()

	/**
	 * Recording the follow-up marks the request handed over and audits it.
	 *
	 * @return void
	 */
	public function testRecordFollowUpMarksHandedOver(): void {
		$service = $this->service();
		$request = $this->request('in_progress');
		$this->loaded();
		$this->requests->expects($this->once())->method('update');
		$this->audit->expects($this->once())->method('item')->with(AuditEventTypes::ROTATION_REQUEST_HANDED_OVER);
		$followUp = new Handover();
		$followUp->setId('h-2');
		$followUp->setCreatedByName('Alice');

		$service->recordFollowUp($request, $followUp, 'alice');
		$this->assertSame('handed_over', $request->getState());
		$this->assertSame('h-2', $request->getFollowUpHandoverId());
	}//end testRecordFollowUpMarksHandedOver()
}//end class
