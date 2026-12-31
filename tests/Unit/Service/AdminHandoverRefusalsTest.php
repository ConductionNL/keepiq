<?php

/**
 * DelegationService::createAdminHandover refusals, and canHandover.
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
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Service\DelegationAuthorizer;
use OCA\Keepiq\Service\DelegationService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * An admin handover promotes the initiating admin, never the owner.
 *
 * @spec openspec/specs/user-sharing/spec.md
 */
#[CoversClass(DelegationService::class)]
#[UsesClass(Secret::class)]
#[AllowMockObjectsWithoutExpectations]
class AdminHandoverRefusalsTest extends TestCase {

	/**
	 * The authorizer double.
	 *
	 * @var DelegationAuthorizer&MockObject
	 */
	private DelegationAuthorizer&MockObject $authorizer;

	/**
	 * The mapper double.
	 *
	 * @var SecretDelegationMapper&MockObject
	 */
	private SecretDelegationMapper&MockObject $mapper;

	/**
	 * The service under test.
	 *
	 * @var DelegationService
	 */
	private DelegationService $service;

	/**
	 * Set up alice's secret s1.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$secret = new Secret();
		$secret->setId('s1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');
		$this->authorizer = $this->createMock(DelegationAuthorizer::class);
		$this->authorizer->method('requireDelegableSecret')->willReturn($secret);
		$this->mapper = $this->createMock(SecretDelegationMapper::class);
		$this->mapper->expects($this->never())->method('insert');
		$this->service = new DelegationService(mapper: $this->mapper, authorizer: $this->authorizer);
	}//end setUp()

	/**
	 * A handover to anyone but the initiating admin is refused.
	 *
	 * @return void
	 */
	public function testAHandoverMustPromoteTheInitiator(): void {
		$this->authorizer->expects($this->never())->method('requirePreExistingShare');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Admin handover promotes the initiating admin; delegated_to must match the initiator');
		$this->service->createAdminHandover(secretId: 's1', delegatedTo: 'bob', initiatedBy: 'admin');
	}//end testAHandoverMustPromoteTheInitiator()

	/**
	 * The owner cannot hand their own secret over to themselves.
	 *
	 * @return void
	 */
	public function testTheOwnerIsNotHandedTheirOwnSecret(): void {
		$this->authorizer->expects($this->never())->method('requirePreExistingShare');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Admin handover does not apply to the secret owner themselves');
		$this->service->createAdminHandover(secretId: 's1', delegatedTo: 'alice', initiatedBy: 'alice');
	}//end testTheOwnerIsNotHandedTheirOwnSecret()

	/**
	 * A secret that is not a user's own (an application's) is not handed over.
	 *
	 * @return void
	 */
	public function testANonUserSecretIsNotHandedOver(): void {
		$secret = new Secret();
		$secret->setId('s2');
		$secret->setOwnerType('application');
		$secret->setOwnerId('backup-robot');
		$authorizer = $this->createMock(DelegationAuthorizer::class);
		$authorizer->method('requireDelegableSecret')->willReturn($secret);
		$authorizer->expects($this->never())->method('requirePreExistingShare');
		$service = new DelegationService(mapper: $this->mapper, authorizer: $authorizer);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Admin handover does not apply to the secret owner themselves');
		$service->createAdminHandover(secretId: 's2', delegatedTo: 'admin', initiatedBy: 'admin');
	}//end testANonUserSecretIsNotHandedOver()

	/**
	 * Whether a user may hand over is the authorizer's answer.
	 *
	 * @return void
	 */
	public function testCanHandoverAsksTheAuthorizer(): void {
		$this->authorizer->method('canHandover')->willReturnCallback(static fn (string $userId): bool => $userId === 'admin');

		$this->assertTrue($this->service->canHandover(userId: 'admin'));
		$this->assertFalse($this->service->canHandover(userId: 'bob'));
	}//end testCanHandoverAsksTheAuthorizer()
}//end class
