<?php

/**
 * Unit tests for the failure paths of PartnerRootRenewalNotifier.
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

use OCA\Keepiq\Db\DelegatedSettingsGroups;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Kernel\Contracts\NotificationServiceInterface;
use OCA\Keepiq\Service\PartnerRootRenewalNotifier;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A notification or a dismissal that fails is logged; the rest still goes out.
 */
#[CoversClass(PartnerRootRenewalNotifier::class)]
#[UsesClass(FederationPartner::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
class PartnerRootRenewalNotifierTest extends TestCase {

	/** @var NotificationServiceInterface&MockObject */
	private NotificationServiceInterface $notifications;

	/** @var LoggerInterface&MockObject */
	private LoggerInterface $logger;

	/**
	 * Fresh doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->notifications = $this->createMock(NotificationServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The notifier, with an `admin` group of the given users and no delegated groups.
	 *
	 * @param list<string> $admins The admin user ids
	 *
	 * @return PartnerRootRenewalNotifier
	 */
	private function notifier(array $admins): PartnerRootRenewalNotifier {
		$users = [];
		foreach ($admins as $uid) {
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$users[] = $user;
		}

		$group = $this->createStub(IGroup::class);
		$group->method('getUsers')->willReturn($users);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturnMap([['admin', $group]]);
		$delegates = $this->createMock(DelegatedSettingsGroups::class);
		$delegates->method('groupIdsFor')->willReturn([]);

		return new PartnerRootRenewalNotifier(
			notifications: $this->notifications,
			groupManager: $groups,
			logger: $this->logger,
			delegates: $delegates,
		);
	}//end notifier()

	/**
	 * A notification that throws for one admin is logged by class, and the next admin is still notified.
	 *
	 * @return void
	 */
	public function testAFailedNotificationIsLoggedAndTheNextAdminIsStillNotified(): void {
		$partner = new FederationPartner();
		$partner->setId('partner-1');
		$partner->setBaseUrl('https://partner.example');
		$notified = [];
		$this->notifications->method('notify')->willReturnCallback(
			static function (string $subject, string $recipientId, array $params, ?string $objectType, ?string $objectId) use (&$notified): bool {
				if ($recipientId === 'root') {
					throw new RuntimeException('push down');
				}

				$notified[] = [$subject, $recipientId, $params, $objectType, $objectId];
				return true;
			}
		);
		$this->logger->expects($this->once())->method('warning')
			->with('Keepiq: partner root renewal notification failed: ' . RuntimeException::class);

		$this->notifier(admins: ['root', 'ada'])->notifyAdmins(subject: 'partner_root_renewal_offered', partner: $partner, daysLeft: 7);

		$this->assertSame(
			[['partner_root_renewal_offered', 'ada', ['partner' => 'https://partner.example', 'partner_id' => 'partner-1', 'days_left' => 7], 'federation_partner', 'partner-1']],
			$notified
		);
	}//end testAFailedNotificationIsLoggedAndTheNextAdminIsStillNotified()

	/**
	 * A dismissal that throws is logged, not raised.
	 *
	 * @return void
	 */
	public function testAFailedDismissalIsLogged(): void {
		$this->notifications->expects($this->once())->method('dismiss')
			->with('federation_partner', 'partner-1')
			->willThrowException(new RuntimeException('db down'));
		$this->logger->expects($this->once())->method('warning')
			->with('Keepiq: removing the partner root renewal notifications failed: ' . RuntimeException::class);

		$this->notifier(admins: [])->dismiss(partnerId: 'partner-1');
	}//end testAFailedDismissalIsLogged()
}//end class
