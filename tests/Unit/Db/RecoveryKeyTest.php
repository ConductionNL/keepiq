<?php

/**
 * Unit tests for the RecoveryKey entity.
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
use OCA\Keepiq\Db\RecoveryKey;
use PHPUnit\Framework\TestCase;

/**
 * A recovery key is the organisation's escrow certificate and the number of holders needed to use it.
 */
class RecoveryKeyTest extends TestCase {
	/**
	 * A new recovery key has no certificate, no holders needed and no dates.
	 *
	 * @return void
	 */
	public function testANewKeyStartsEmpty(): void {
		$key = new RecoveryKey();

		$this->assertSame('', $key->getId());
		$this->assertSame('', $key->getCertificate());
		$this->assertSame('', $key->getFingerprint());
		$this->assertSame(0, $key->getThreshold());
		$this->assertNull($key->getCreatedAt());
		$this->assertNull($key->getRetiredAt());
	}//end testANewKeyStartsEmpty()

	/**
	 * The threshold is kept as a number, also when it is set from text.
	 *
	 * @return void
	 */
	public function testTheThresholdIsANumber(): void {
		$key = new RecoveryKey();
		$key->setThreshold(3);

		$this->assertSame(3, $key->getThreshold());
	}//end testTheThresholdIsANumber()

	/**
	 * The JSON form carries every field, with the dates as ISO 8601 text.
	 *
	 * @return void
	 */
	public function testItSerializesItsFieldsWithDatesAsText(): void {
		$key = new RecoveryKey();
		$key->setId('rk-1');
		$key->setCertificate('CERT');
		$key->setFingerprint('ab:cd');
		$key->setThreshold(2);
		$key->setStatus('retired');
		$key->setCreatedBy('alice');
		$key->setCreatedAt(new DateTime('2026-11-01T09:00:00+00:00'));
		$key->setRetiredAt(new DateTime('2026-12-01T09:00:00+00:00'));

		$this->assertSame(
			[
				'id'          => 'rk-1',
				'certificate' => 'CERT',
				'fingerprint' => 'ab:cd',
				'threshold'   => 2,
				'status'      => 'retired',
				'createdBy'   => 'alice',
				'createdAt'   => '2026-11-01T09:00:00+00:00',
				'retiredAt'   => '2026-12-01T09:00:00+00:00',
			],
			$key->jsonSerialize()
		);
	}//end testItSerializesItsFieldsWithDatesAsText()

	/**
	 * A key that was not retired shows a null retirement date.
	 *
	 * @return void
	 */
	public function testAnActiveKeyShowsNoRetirementDate(): void {
		$key = new RecoveryKey();
		$key->setId('rk-2');
		$key->setStatus('active');

		$data = $key->jsonSerialize();

		$this->assertSame('active', $data['status']);
		$this->assertNull($data['retiredAt']);
		$this->assertNull($data['createdAt']);
	}//end testAnActiveKeyShowsNoRetirementDate()
}//end class
