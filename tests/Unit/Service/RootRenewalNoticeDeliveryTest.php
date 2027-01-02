<?php

/**
 * Unit tests for RootRenewalNoticeDelivery on a server without the OCM endpoint API.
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
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCA\Keepiq\Service\FederationRootService;
use OCA\Keepiq\Service\RootRenewalNoticeDelivery;
use OCA\Keepiq\Service\RootRenewalNoticeSender;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Without a federation root there is nothing to announce.
 */
#[CoversClass(RootRenewalNoticeDelivery::class)]
class RootRenewalNoticeDeliveryTest extends TestCase {

	/**
	 * An unsupported server queues no notice and reads no partner.
	 *
	 * @return void
	 */
	public function testAnUnsupportedServerAnnouncesNothing(): void {
		$root = $this->createMock(FederationRootService::class);
		$root->expects($this->once())->method('isSupported')->willReturn(false);
		$partners = $this->createMock(FederationPartnerMapper::class);
		$partners->expects($this->never())->method($this->anything());
		$sender = $this->createMock(RootRenewalNoticeSender::class);
		$sender->expects($this->never())->method($this->anything());

		$delivery = new RootRenewalNoticeDelivery(
			partnerMapper: $partners,
			sender: $sender,
			root: $root,
			logger: $this->createStub(LoggerInterface::class),
		);

		$this->assertSame(0, $delivery->announce(now: new DateTime('2026-12-08')));
	}//end testAnUnsupportedServerAnnouncesNothing()
}//end class
