<?php

/**
 * DelegationAuthorizer refusals: a delegation without a delegate, and the
 * admin handover path when no admin-area check is wired.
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
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Service\DelegationAuthorizer;
use OCA\Keepiq\Service\ShareRowJudge;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DelegationAuthorizer::class)]
#[UsesClass(Secret::class)]
class DelegationAuthorizerGapsTest extends TestCase {
	/**
	 * An authorizer without an admin-area check.
	 *
	 * @param SecretMapper|null $secrets The secret rows
	 *
	 * @return DelegationAuthorizer
	 */
	private function authorizer(?SecretMapper $secrets = null): DelegationAuthorizer {
		return new DelegationAuthorizer(
			secretMapper: ($secrets ?? $this->createMock(originalClassName: SecretMapper::class)),
			rowJudge: $this->createMock(originalClassName: ShareRowJudge::class),
		);
	}//end authorizer()

	/**
	 * A delegation must name its delegate.
	 *
	 * @return void
	 */
	public function testDelegableSecretRequiresADelegate(): void {
		$secrets = $this->createMock(originalClassName: SecretMapper::class);
		$secrets->expects($this->once())->method('findById')->with('s-1')->willReturn(new Secret());

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('delegated_to is required');
		$this->authorizer(secrets: $secrets)->requireDelegableSecret(secretId: 's-1', delegatedTo: '');
	}//end testDelegableSecretRequiresADelegate()

	/**
	 * Without an area check the admin handover is refused outright.
	 *
	 * @return void
	 */
	public function testHandoverAdminIsRefusedWithoutAnAreaCheck(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Admin handover is not available in this context');
		$this->authorizer()->requireHandoverAdmin(userId: 'admin');
	}//end testHandoverAdminIsRefusedWithoutAnAreaCheck()

	/**
	 * Without an area check nobody is offered the handover.
	 *
	 * @return void
	 */
	public function testCanHandoverIsFalseWithoutAnAreaCheck(): void {
		$this->assertFalse($this->authorizer()->canHandover(userId: 'admin'));
	}//end testCanHandoverIsFalseWithoutAnAreaCheck()
}//end class
