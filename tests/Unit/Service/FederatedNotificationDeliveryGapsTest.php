<?php

/**
 * FederatedNotificationDelivery edges: an update that cannot be queued, a
 * retry whose share went or is no longer live, a give-up that loses its
 * write, and a deleted secret's unshare whose share carries no version.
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
use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FederatedShareMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Service\FederatedNotificationAttempt;
use OCA\Keepiq\Service\FederatedNotificationDelivery;
use OCA\Keepiq\Service\FederatedShareAuditTrail;
use OCA\Keepiq\Service\FederatedShareMessenger;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[CoversClass(FederatedNotificationDelivery::class)]
#[UsesClass(FederatedShare::class)]
#[UsesClass(FederatedNotificationAttempt::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
class FederatedNotificationDeliveryGapsTest extends TestCase {

	/**
	 * The shareMapper under test or mocked
	 *
	 * @var FederatedShareMapper&Stub
	 */
	private FederatedShareMapper&MockObject $shareMapper;

	/**
	 * The messenger under test or mocked
	 *
	 * @var FederatedShareMessenger&MockObject
	 */
	private FederatedShareMessenger&MockObject $messenger;

	/**
	 * The audit under test or mocked
	 *
	 * @var FederatedShareAuditTrail&MockObject
	 */
	private FederatedShareAuditTrail&MockObject $audit;

	/**
	 * The secretMapper under test or mocked
	 *
	 * @var SecretMapper&MockObject
	 */
	private SecretMapper&Stub $secretMapper;

	/**
	 * The delivery under test or mocked
	 *
	 * @var FederatedNotificationDelivery
	 */
	private FederatedNotificationDelivery $delivery;

	/**
	 * A delivery over mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->shareMapper = $this->createMock(FederatedShareMapper::class);
		$this->messenger = $this->createMock(FederatedShareMessenger::class);
		$this->audit = $this->createMock(FederatedShareAuditTrail::class);
		$this->secretMapper = $this->createStub(SecretMapper::class);
		$this->delivery = new FederatedNotificationDelivery(
			shareMapper: $this->shareMapper,
			messenger: $this->messenger,
			audit: $this->audit,
			secretMapper: $this->secretMapper,
		);
	}//end setUp()

	/**
	 * A share with a notification due.
	 *
	 * @param string $status The share status
	 * @param string|null $pending The pending notification
	 * @param int $attempts The attempts made so far
	 *
	 * @return FederatedShare
	 */
	private function share(string $status, ?string $pending, int $attempts = 0): FederatedShare {
		$row = new FederatedShare();
		$row->setId('share-1');
		$row->setSourceSecretId('src');
		$row->setRecipientCloudId('bob@cloud.partner.example');
		$row->setPartnerId('p-1');
		$row->setStatus($status);
		$row->setPendingNotification($pending);
		$row->setNotifyAttempts($attempts);
		$row->setNextNotifyAt(new DateTime('-1 minute'));

		return $row;
	}//end share()

	/**
	 * A share-save whose first notification failed stays pending, and the
	 * retry sweep sends its SHARE_UPDATED once it is due.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-delivery-that-fails-is-retried
	 */
	public function testTheRetrySweepSendsAPendingUpdate(): void {
		$row = $this->share(status: FederatedShare::STATUS_ACTIVE, pending: FederatedNotificationDelivery::SHARE_UPDATED, attempts: 1);
		$this->shareMapper->method('findDueNotifications')->willReturn([$row]);
		$this->shareMapper->method('findById')->willReturnMap([['share-1', $row]]);
		$this->shareMapper->method('updateIfUnchanged')->willReturn(1);
		$this->messenger->expects($this->once())
			->method('notify')
			->with($row, FederatedNotificationDelivery::SHARE_UPDATED)
			->willReturn(FederatedShareMessenger::TAKEN);

		$this->assertSame(expected: 1, actual: $this->delivery->retryDue(now: new DateTime()));
		$this->assertNull($row->getPendingNotification());
	}//end testTheRetrySweepSendsAPendingUpdate()

	/**
	 * An update for a share that is no longer live is not queued and not sent.
	 *
	 * @return void
	 */
	public function testAnUpdateThatCannotBeQueuedIsNotSent(): void {
		$this->shareMapper->expects($this->once())->method('updateIfActive')->willReturn(0);
		$this->messenger->expects($this->never())->method('notify');

		$row = $this->share(status: FederatedShare::STATUS_SUSPENDED, pending: null);
		$this->assertFalse(condition: $this->delivery->deliver(row: $row, type: FederatedNotificationDelivery::SHARE_UPDATED));
	}//end testAnUpdateThatCannotBeQueuedIsNotSent()

	/**
	 * A due share deleted before its turn is skipped.
	 *
	 * @return void
	 */
	public function testARetryOfAShareGoneMeanwhileIsSkipped(): void {
		$row = $this->share(status: FederatedShare::STATUS_ACTIVE, pending: FederatedNotificationDelivery::SHARE_UPDATED);
		$this->shareMapper->method('findDueNotifications')->willReturn([$row]);
		$this->shareMapper->method('findById')->willThrowException(new DoesNotExistException('gone'));
		$this->messenger->expects($this->never())->method('notify');

		$this->assertSame(expected: 0, actual: $this->delivery->retryDue(now: new DateTime()));
	}//end testARetryOfAShareGoneMeanwhileIsSkipped()

	/**
	 * A due update of a share suspended meanwhile is not sent.
	 *
	 * @return void
	 */
	public function testARetriedUpdateOfAShareNoLongerLiveIsSkipped(): void {
		$row = $this->share(status: FederatedShare::STATUS_SUSPENDED, pending: FederatedNotificationDelivery::SHARE_UPDATED);
		$this->shareMapper->method('findDueNotifications')->willReturn([$row]);
		$this->shareMapper->method('findById')->willReturn($row);
		$this->messenger->expects($this->never())->method('notify');

		$this->assertSame(expected: 0, actual: $this->delivery->retryDue(now: new DateTime()));
	}//end testARetriedUpdateOfAShareNoLongerLiveIsSkipped()

	/**
	 * A last failed attempt whose write loses to a newer change records no failure.
	 *
	 * @return void
	 */
	public function testAGiveUpThatLosesItsWriteRecordsNothing(): void {
		$row = $this->share(
			status: FederatedShare::STATUS_ACTIVE,
			pending: FederatedNotificationDelivery::SHARE_UPDATED,
			attempts: FederatedNotificationDelivery::MAX_ATTEMPTS - 1
		);
		$this->shareMapper->method('findDueNotifications')->willReturn([$row]);
		$this->shareMapper->method('findById')->willReturn($row);
		$this->messenger->method('notify')->willReturn(FederatedShareMessenger::UNREACHABLE);
		$this->shareMapper->expects($this->once())->method('updateIfUnchanged')->willReturn(0);
		$this->audit->expects($this->never())->method('recordOutbound');

		$this->assertSame(expected: 0, actual: $this->delivery->retryDue(now: new DateTime()));
		$this->assertSame(expected: FederatedShare::STATUS_FAILED, actual: $row->getStatus());
	}//end testAGiveUpThatLosesItsWriteRecordsNothing()

	/**
	 * A deleted secret's unshare on a share without a version is never
	 * dropped: it is scheduled again.
	 *
	 * @return void
	 */
	public function testADeletedSecretsUnshareWithoutAVersionKeepsRetrying(): void {
		$row = $this->share(
			status: FederatedShare::STATUS_REVOKED,
			pending: FederatedNotificationDelivery::SHARE_UNSHARED,
			attempts: FederatedNotificationDelivery::MAX_ATTEMPTS - 1
		);
		$this->shareMapper->method('findDueNotifications')->willReturn([$row]);
		$this->shareMapper->method('findById')->willReturn($row);
		$this->messenger->method('notify')->willReturn(FederatedShareMessenger::UNREACHABLE);
		$this->secretMapper->method('findById')->willThrowException(new DoesNotExistException('deleted'));
		$this->shareMapper->expects($this->never())->method('deleteIfUnchanged');
		$this->shareMapper->expects($this->once())->method('updateIfUnchanged')->willReturn(1);
		$this->audit->expects($this->never())->method('recordOutbound');

		$now = new DateTime();
		$this->assertSame(expected: 0, actual: $this->delivery->retryDue(now: $now));
		$this->assertNotNull(actual: $row->getNextNotifyAt());
		$this->assertGreaterThan($now, $row->getNextNotifyAt());
	}//end testADeletedSecretsUnshareWithoutAVersionKeepsRetrying()
}//end class
