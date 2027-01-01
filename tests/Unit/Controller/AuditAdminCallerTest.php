<?php

/**
 * The Audit admin-area gate shared by the audit admin controllers.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\AuditAdminCaller;
use OCA\Keepiq\Kernel\Contracts\AdminAreaAuthorizerInterface;
use OCA\Keepiq\Settings\AuditAdminSettings;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

/**
 * Only a signed-in user who holds the Audit admin area gets a uid back.
 */
#[CoversTrait(AuditAdminCaller::class)]
#[AllowMockObjectsWithoutExpectations]
class AuditAdminCallerTest extends TestCase {

	/**
	 * A controller-shaped object that uses the trait.
	 *
	 * @param IUser|null $user The signed-in user, or null
	 * @param bool $holds Whether the authorizer grants the Audit area
	 *
	 * @return object
	 */
	private function caller(?IUser $user, bool $holds): object {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$areas = $this->createMock(AdminAreaAuthorizerInterface::class);
		$areas->method('holds')->willReturnCallback(
			static fn (string $userId, string $areaClass): bool => $holds === true && $userId === 'alice' && $areaClass === AuditAdminSettings::class
		);

		return new class($session, $areas) {
			use AuditAdminCaller;

			/**
			 * Constructor.
			 *
			 * @param IUserSession $userSession The session
			 * @param AdminAreaAuthorizerInterface $areas The authorizer
			 */
			public function __construct(
				private IUserSession $userSession,
				private AdminAreaAuthorizerInterface $areas,
			) {
			}//end __construct()

			/**
			 * The trait's gate, made callable.
			 *
			 * @return string|null
			 */
			public function uid(): ?string {
				return $this->adminUid();
			}//end uid()
		};
	}//end caller()

	/**
	 * A user named alice.
	 *
	 * @return IUser
	 */
	private function alice(): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		return $user;
	}//end alice()

	/**
	 * A user who holds the Audit admin area gets their uid.
	 *
	 * @return void
	 */
	public function testAnAuditAdminGetsTheirUid(): void {
		$this->assertSame(expected: 'alice', actual: $this->caller(user: $this->alice(), holds: true)->uid());
	}//end testAnAuditAdminGetsTheirUid()

	/**
	 * A signed-in user without the Audit admin area gets null.
	 *
	 * @return void
	 */
	public function testAUserWithoutTheAreaGetsNull(): void {
		$this->assertNull(actual: $this->caller(user: $this->alice(), holds: false)->uid());
	}//end testAUserWithoutTheAreaGetsNull()

	/**
	 * Without a signed-in user the gate is closed and the authorizer is not asked.
	 *
	 * @return void
	 */
	public function testNoSignedInUserGetsNull(): void {
		$this->assertNull(actual: $this->caller(user: null, holds: true)->uid());
	}//end testNoSignedInUserGetsNull()
}//end class
