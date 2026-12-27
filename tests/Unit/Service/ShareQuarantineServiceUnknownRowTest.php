<?php

/**
 * Unit tests for ShareQuarantineService on an id no quarantined row has.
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

use InvalidArgumentException;
use OCA\Keepiq\Db\GroupShareMapper;
use OCA\Keepiq\Db\QuarantinedShareTargetMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Service\ShareQuarantineService;
use OCA\Keepiq\Service\TeamFolderMembershipResolver;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Release and drop refuse an id that names no single quarantined row, and
 * change nothing.
 */
#[CoversClass(ShareQuarantineService::class)]
#[UsesClass(AuditEventFactory::class)]
final class ShareQuarantineServiceUnknownRowTest extends TestCase {
	/**
	 * A service whose lookup throws the given exception and which never writes.
	 *
	 * @param Throwable $lookupFailure What the lookup throws
	 *
	 * @return ShareQuarantineService
	 */
	private function service(Throwable $lookupFailure): ShareQuarantineService {
		$quarantined = $this->createMock(QuarantinedShareTargetMapper::class);
		$quarantined->expects($this->once())->method('findQuarantinedById')->with('row-x')->willThrowException($lookupFailure);
		$quarantined->expects($this->never())->method('update');
		$quarantined->expects($this->never())->method('delete');
		$events = $this->createMock(IEventDispatcher::class);
		$events->expects($this->never())->method('dispatchTyped');

		return new ShareQuarantineService(
			quarantined: $quarantined,
			mapper: $this->createMock(ShareTargetMapper::class),
			secretMapper: $this->createMock(SecretMapper::class),
			groupShareMapper: $this->createMock(GroupShareMapper::class),
			eventDispatcher: $events,
			teamFolders: $this->createMock(TeamFolderMapper::class),
			memberships: $this->createMock(TeamFolderMembershipResolver::class),
		);
	}//end service()

	/**
	 * Releasing a missing row is refused with the id in the message.
	 *
	 * @return void
	 */
	public function testReleasingAMissingRowIsRefused(): void {
		$service = $this->service(lookupFailure: new DoesNotExistException('none'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('No quarantined share has the id row-x');
		$service->release(id: 'row-x', force: true);
	}//end testReleasingAMissingRowIsRefused()

	/**
	 * Dropping an ambiguous id is refused the same way.
	 *
	 * @return void
	 */
	public function testDroppingAnAmbiguousRowIsRefused(): void {
		$service = $this->service(lookupFailure: new MultipleObjectsReturnedException('two'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('No quarantined share has the id row-x');
		$service->drop(id: 'row-x', clearRestrictions: true);
	}//end testDroppingAnAmbiguousRowIsRefused()
}//end class
