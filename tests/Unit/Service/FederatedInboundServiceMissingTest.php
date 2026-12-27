<?php

/**
 * A pending inbound share that does not exist.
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

use OCA\Keepiq\Db\FederatedInboundMapper;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\FederatedCopyService;
use OCA\Keepiq\Service\FederatedInboundService;
use OCA\Keepiq\Service\FederatedShareAuditTrail;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Declining an inbound share that is not there is not found, and nothing
 * is written or audited.
 */
#[CoversClass(FederatedInboundService::class)]
final class FederatedInboundServiceMissingTest extends TestCase {
	/**
	 * A missing inbound row is not found.
	 *
	 * @return void
	 */
	public function testAMissingShareIsNotFound(): void {
		$inbound = $this->createMock(originalClassName: FederatedInboundMapper::class);
		$inbound->expects($this->once())->method('findById')->with('in-404')
			->willThrowException(new DoesNotExistException('none'));
		$inbound->expects($this->never())->method('update');
		$audit = $this->createMock(originalClassName: FederatedShareAuditTrail::class);
		$audit->expects($this->never())->method('recordInbound');
		$service = new FederatedInboundService(
			inboundMapper: $inbound,
			copies: $this->createMock(originalClassName: FederatedCopyService::class),
			audit: $audit,
		);

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('Share not found');
		$service->decline(id: 'in-404', userId: 'bob');
	}//end testAMissingShareIsNotFound()
}//end class
