<?php

/**
 * Unit tests for RecoveryEnrolmentService::isSuiteEnrolled.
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

use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\RecoveryEnrolment;
use OCA\Keepiq\Db\RecoveryEnrolmentMapper;
use OCA\Keepiq\Service\RecoveryAudit;
use OCA\Keepiq\Service\RecoveryEnrolmentService;
use OCA\Keepiq\Service\RecoveryKeyService;
use OCA\Keepiq\Service\RecoveryPolicyService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A suite is enrolled when it has at least one enrolment; a blank suite id
 * never is and is not looked up.
 */
#[CoversClass(RecoveryEnrolmentService::class)]
final class RecoveryEnrolmentSuiteEnrolledTest extends TestCase {
	/**
	 * The service over the given mapper.
	 *
	 * @param RecoveryEnrolmentMapper&MockObject $mapper The mapper
	 *
	 * @return RecoveryEnrolmentService
	 */
	private function service(RecoveryEnrolmentMapper&MockObject $mapper): RecoveryEnrolmentService {
		return new RecoveryEnrolmentService(
			mapper: $mapper,
			policy: $this->createMock(RecoveryPolicyService::class),
			keys: $this->createMock(RecoveryKeyService::class),
			suiteMapper: $this->createMock(EncryptionSuiteMapper::class),
			audit: $this->createMock(RecoveryAudit::class),
		);
	}//end service()

	/**
	 * A suite with an enrolment is enrolled; one without is not.
	 *
	 * @return void
	 */
	public function testEnrolledFollowsTheEnrolments(): void {
		$mapper = $this->createMock(RecoveryEnrolmentMapper::class);
		$mapper->expects($this->exactly(2))->method('findBySuite')->willReturnCallback(
			fn (string $suiteId): array => $suiteId === 'enrolled' ? [$this->createMock(RecoveryEnrolment::class)] : []
		);
		$service = $this->service(mapper: $mapper);

		$this->assertTrue($service->isSuiteEnrolled(suiteId: 'enrolled'));
		$this->assertFalse($service->isSuiteEnrolled(suiteId: 'bare'));
	}//end testEnrolledFollowsTheEnrolments()

	/**
	 * A blank suite id is never enrolled and is not looked up.
	 *
	 * @return void
	 */
	public function testABlankSuiteIsNotEnrolled(): void {
		$mapper = $this->createMock(RecoveryEnrolmentMapper::class);
		$mapper->expects($this->never())->method('findBySuite');

		$this->assertFalse($this->service(mapper: $mapper)->isSuiteEnrolled(suiteId: ''));
	}//end testABlankSuiteIsNotEnrolled()
}//end class
