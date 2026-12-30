<?php

/**
 * A member delegated only the People and offboarding area is offered the
 * admin handover, and a member delegated another area is not.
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
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Service\AdminAreaAuthorizer;
use OCA\Keepiq\Service\DelegationAuthorizer;
use OCA\Keepiq\Service\ShareRowJudge;
use OCA\Keepiq\Settings\AdminAreaSettings;
use OCA\Keepiq\Settings\AuditAdminSettings;
use OCA\Keepiq\Settings\PeopleAdminSettings;
use OCA\Keepiq\Tests\Support\AdminAreaFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The handover panel's check, `canHandover`, answered through the real area
 * authorizer for a helpdesk group that is not an instance administrator.
 *
 * @spec openspec/specs/admin-scoped-roles/spec.md#scenario-helpdesk-member-sees-the-handover-panel
 */
#[CoversClass(DelegationAuthorizer::class)]
#[UsesClass(AdminAreaAuthorizer::class)]
#[UsesClass(AdminAreaSettings::class)]
#[AllowMockObjectsWithoutExpectations]
class DelegationHelpdeskHandoverTest extends TestCase {
	use AdminAreaFixture;

	/**
	 * A delegation authorizer whose user holds exactly $delegated.
	 *
	 * @param string[] $delegated The area classes delegated to the user's groups
	 *
	 * @return DelegationAuthorizer
	 */
	private function authorizerFor(array $delegated): DelegationAuthorizer {
		return new DelegationAuthorizer(
			secretMapper: $this->createMock(type: SecretMapper::class),
			rowJudge: $this->createMock(type: ShareRowJudge::class),
			areas: $this->areaAuthorizer(delegated: $delegated),
		);
	}//end authorizerFor()

	/**
	 * A People and offboarding holder is offered the handover and passes its
	 * area check, without being an instance administrator.
	 *
	 * @return void
	 */
	public function testAPeopleAreaHolderIsOfferedTheHandover(): void {
		$authorizer = $this->authorizerFor(delegated: [PeopleAdminSettings::class]);

		$this->assertTrue($authorizer->canHandover(userId: 'helpdesk'));
		$authorizer->requireHandoverAdmin(userId: 'helpdesk');
	}//end testAPeopleAreaHolderIsOfferedTheHandover()

	/**
	 * A holder of only the audit area is not offered the handover and is
	 * refused by the same check.
	 *
	 * @return void
	 */
	public function testAnAuditAreaHolderIsNotOfferedTheHandover(): void {
		$authorizer = $this->authorizerFor(delegated: [AuditAdminSettings::class]);

		$this->assertFalse($authorizer->canHandover(userId: 'auditor'));
		$this->expectException(InvalidArgumentException::class);
		$authorizer->requireHandoverAdmin(userId: 'auditor');
	}//end testAnAuditAreaHolderIsNotOfferedTheHandover()
}//end class
