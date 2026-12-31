<?php

/**
 * Unit tests for the delivery failures of FederatedShareMessenger.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Federation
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

namespace OCA\Keepiq\Tests\Unit\Federation;

use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Service\FederatedShareMessenger;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/OcmDoubles.php';

/**
 * A recipient instance that cannot be reached is an answer, never an exception.
 */
#[CoversClass(FederatedShareMessenger::class)]
#[UsesClass(FederatedShare::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
class FederatedShareMessengerTest extends TestCase {

	/**
	 * A stored share from alice to bob on the partner.
	 *
	 * @return FederatedShare
	 */
	private function row(): FederatedShare {
		$row = new FederatedShare();
		$row->setId('share-1');
		$row->setOwnerId('alice');
		$row->setRecipientCloudId('bob@partner.example');
		$row->setSharedSecretHash('hash');
		return $row;
	}//end row()

	/**
	 * The messenger over the given OCM provider manager and cloud id manager.
	 *
	 * @param ICloudFederationProviderManager $ocm The OCM delivery
	 * @param ICloudIdManager $cloudIds The cloud id manager
	 *
	 * @return FederatedShareMessenger
	 */
	private function messenger(ICloudFederationProviderManager $ocm, ICloudIdManager $cloudIds): FederatedShareMessenger {
		$factory = $this->createStub(ICloudFederationFactory::class);
		$factory->method('getCloudFederationShare')->willReturn(new FakeCloudFederationShare());
		$factory->method('getCloudFederationNotification')->willReturn(new FakeCloudFederationNotification());
		$users = $this->createStub(IUserManager::class);
		$users->method('getDisplayName')->willReturn('Alice');

		return new FederatedShareMessenger(providerManager: $ocm, factory: $factory, cloudIdManager: $cloudIds, userManager: $users);
	}//end messenger()

	/**
	 * A cloud id manager that knows the local owner.
	 *
	 * @return ICloudIdManager
	 */
	private function cloudIds(): ICloudIdManager {
		$owner = $this->createStub(ICloudId::class);
		$owner->method('getId')->willReturn('alice@local.example');
		$cloudIds = $this->createMock(ICloudIdManager::class);
		$cloudIds->method('getCloudId')->willReturnMap([['alice', null, $owner]]);
		return $cloudIds;
	}//end cloudIds()

	/**
	 * An announcement whose delivery throws reports the share as not taken.
	 *
	 * @return void
	 */
	public function testAnAnnouncementThatCannotBeDeliveredIsNotTaken(): void {
		$ocm = $this->createMock(ICloudFederationProviderManager::class);
		$ocm->expects($this->once())->method('sendCloudShare')->willThrowException(new RuntimeException('connection refused'));

		$this->assertFalse($this->messenger(ocm: $ocm, cloudIds: $this->cloudIds())->announce(row: $this->row(), name: 'Mail', sharedSecret: 'secret'));
	}//end testAnAnnouncementThatCannotBeDeliveredIsNotTaken()

	/**
	 * A notification whose recipient cannot be resolved is unreachable, and nothing is sent.
	 *
	 * @return void
	 */
	public function testANotificationToAnUnresolvableRecipientIsUnreachable(): void {
		$ocm = $this->createMock(ICloudFederationProviderManager::class);
		$ocm->expects($this->never())->method('sendCloudNotification');
		$cloudIds = $this->cloudIds();
		$cloudIds->expects($this->once())->method('resolveCloudId')->with('bob@partner.example')->willThrowException(new RuntimeException('invalid cloud id'));

		$outcome = $this->messenger(ocm: $ocm, cloudIds: $cloudIds)->notify(row: $this->row(), type: 'SHARE_UNSHARED');

		$this->assertSame(FederatedShareMessenger::UNREACHABLE, $outcome);
	}//end testANotificationToAnUnresolvableRecipientIsUnreachable()
}//end class
