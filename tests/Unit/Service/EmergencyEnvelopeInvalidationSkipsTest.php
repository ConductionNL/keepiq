<?php

/**
 * Unit tests for the already-invalidated skips of EmergencyEnvelopeInvalidationService.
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

use OCA\Keepiq\Db\EmergencyContact;
use OCA\Keepiq\Db\EmergencyContactMapper;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Service\EmergencyAccessAuditTrail;
use OCA\Keepiq\Service\EmergencyEnvelopeInvalidationService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A contact that is already invalidated is neither re-invalidated nor counted.
 */
#[CoversClass(EmergencyEnvelopeInvalidationService::class)]
#[UsesClass(EmergencyContact::class)]
final class EmergencyEnvelopeInvalidationSkipsTest extends TestCase {
	/**
	 * An invalidated contact.
	 *
	 * @return EmergencyContact
	 */
	private static function invalidated(): EmergencyContact {
		$contact = new EmergencyContact();
		$contact->setState(EmergencyContact::STATE_INVALIDATED);
		return $contact;
	}//end invalidated()

	/**
	 * A service whose mapper never writes and whose audit trail is never told.
	 *
	 * @param EmergencyContactMapper $mapper The mapper
	 *
	 * @return EmergencyEnvelopeInvalidationService
	 */
	private function service(EmergencyContactMapper $mapper): EmergencyEnvelopeInvalidationService {
		$mapper->expects($this->never())->method('update');
		$audit = $this->createMock(EmergencyAccessAuditTrail::class);
		$audit->expects($this->never())->method($this->anything());

		return new EmergencyEnvelopeInvalidationService(
			mapper: $mapper,
			suiteMapper: $this->createMock(EncryptionSuiteMapper::class),
			auditTrail: $audit,
		);
	}//end service()

	/**
	 * A grantor rotation skips a contact that is already invalidated.
	 *
	 * @return void
	 */
	public function testGrantorRotationSkipsInvalidated(): void {
		$mapper = $this->createMock(EmergencyContactMapper::class);
		$mapper->expects($this->once())->method('findByGrantorSuite')->with(grantorSuiteId: 'old')->willReturn([self::invalidated()]);

		$this->assertSame(expected: 0, actual: $this->service(mapper: $mapper)->invalidateForGrantorRotation(grantorSuiteId: 'old'));
	}//end testGrantorRotationSkipsInvalidated()

	/**
	 * A grantee revocation skips a contact that is already invalidated.
	 *
	 * @return void
	 */
	public function testGranteeRevocationSkipsInvalidated(): void {
		$mapper = $this->createMock(EmergencyContactMapper::class);
		$mapper->expects($this->once())->method('findByGranteeSuite')->with(granteeSuiteId: 'revoked')->willReturn([self::invalidated()]);

		$this->assertSame(expected: 0, actual: $this->service(mapper: $mapper)->invalidateForGranteeRevocation(granteeSuiteId: 'revoked'));
	}//end testGranteeRevocationSkipsInvalidated()
}//end class
