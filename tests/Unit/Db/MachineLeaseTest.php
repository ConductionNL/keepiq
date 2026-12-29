<?php

/**
 * Unit tests for the MachineLease entity.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\MachineLease;
use PHPUnit\Framework\TestCase;

/**
 * A machine lease lets an application read one secret for a while; its JSON form is what the API shows.
 */
class MachineLeaseTest extends TestCase {
	/**
	 * A new lease has no application or secret, has never been renewed and is not revoked.
	 *
	 * @return void
	 */
	public function testANewLeaseStartsEmpty(): void {
		$lease = new MachineLease();

		$this->assertSame('', $lease->getId());
		$this->assertSame('', $lease->getApplicationId());
		$this->assertSame('', $lease->getSecretId());
		$this->assertSame(0, $lease->getRenewedCount());
		$this->assertNull($lease->getRevokedAt());
		$this->assertNull($lease->getRevokedBy());
	}//end testANewLeaseStartsEmpty()

	/**
	 * The JSON form carries a live lease's fields with the dates as ISO 8601 text.
	 *
	 * @return void
	 */
	public function testItSerializesALiveLease(): void {
		$lease = new MachineLease();
		$lease->setId('lease-1');
		$lease->setApplicationId('app-7');
		$lease->setSecretId('secret-3');
		$lease->setScope('read');
		$lease->setStatus('active');
		$lease->setGrantedAt(new DateTime('2026-12-01T09:00:00+00:00'));
		$lease->setExpiresAt(new DateTime('2026-12-01T10:00:00+00:00'));
		$lease->setRenewedCount(2);
		$lease->setLastRenewedAt(new DateTime('2026-12-01T09:30:00+00:00'));

		$this->assertSame(
			[
				'id'            => 'lease-1',
				'applicationId' => 'app-7',
				'secretId'      => 'secret-3',
				'scope'         => 'read',
				'grantedAt'     => '2026-12-01T09:00:00+00:00',
				'expiresAt'     => '2026-12-01T10:00:00+00:00',
				'renewedCount'  => 2,
				'lastRenewedAt' => '2026-12-01T09:30:00+00:00',
				'status'        => 'active',
				'revokedAt'     => null,
				'revokedBy'     => null,
			],
			$lease->jsonSerialize()
		);
	}//end testItSerializesALiveLease()

	/**
	 * A revoked lease shows who revoked it and when.
	 *
	 * @return void
	 */
	public function testItSerializesARevokedLease(): void {
		$lease = new MachineLease();
		$lease->setId('lease-2');
		$lease->setStatus('revoked');
		$lease->setRevokedAt(new DateTime('2026-12-01T09:45:00+00:00'));
		$lease->setRevokedBy('alice');

		$data = $lease->jsonSerialize();

		$this->assertSame('revoked', $data['status']);
		$this->assertSame('2026-12-01T09:45:00+00:00', $data['revokedAt']);
		$this->assertSame('alice', $data['revokedBy']);
		$this->assertNull($data['lastRenewedAt']);
	}//end testItSerializesARevokedLease()
}//end class
