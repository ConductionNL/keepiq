<?php

/**
 * Unit tests for the RotationFlag entity.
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
use OCA\Keepiq\Db\RotationFlag;
use PHPUnit\Framework\TestCase;

/**
 * A rotation flag says a secret should be rotated and why; its JSON form is what the API shows.
 */
class RotationFlagTest extends TestCase {
	/**
	 * A new flag has no secret, reason or status, and nothing is flagged or resolved yet.
	 *
	 * @return void
	 */
	public function testANewFlagStartsEmpty(): void {
		$flag = new RotationFlag();

		$this->assertSame('', $flag->getId());
		$this->assertSame('', $flag->getSecretId());
		$this->assertSame('', $flag->getReason());
		$this->assertSame('', $flag->getStatus());
		$this->assertNull($flag->getFlaggedAt());
		$this->assertNull($flag->getResolvedAt());
	}//end testANewFlagStartsEmpty()

	/**
	 * The JSON form carries the flag's fields with the dates as ISO 8601 text.
	 *
	 * @return void
	 */
	public function testItSerializesItsFieldsWithDatesAsText(): void {
		$flag = new RotationFlag();
		$flag->setId('flag-1');
		$flag->setSecretId('secret-9');
		$flag->setReason('member left the team');
		$flag->setStatus('open');
		$flag->setFlaggedBy('alice');
		$flag->setFlaggedAt(new DateTime('2026-12-01T10:00:00+00:00'));
		$flag->setResolvedAt(new DateTime('2026-12-02T08:30:00+00:00'));

		$this->assertSame(
			[
				'id'         => 'flag-1',
				'secretId'   => 'secret-9',
				'reason'     => 'member left the team',
				'status'     => 'open',
				'flaggedAt'  => '2026-12-01T10:00:00+00:00',
				'flaggedBy'  => 'alice',
				'resolvedAt' => '2026-12-02T08:30:00+00:00',
			],
			$flag->jsonSerialize()
		);
	}//end testItSerializesItsFieldsWithDatesAsText()

	/**
	 * A flag nobody resolved yet shows null for the dates and the flagger it does not have.
	 *
	 * @return void
	 */
	public function testAnOpenFlagShowsNullDates(): void {
		$flag = new RotationFlag();
		$flag->setId('flag-2');

		$data = $flag->jsonSerialize();

		$this->assertNull($data['flaggedAt']);
		$this->assertNull($data['flaggedBy']);
		$this->assertNull($data['resolvedAt']);
	}//end testAnOpenFlagShowsNullDates()

	/**
	 * The key timestamp taken at flagging time stays internal and is not part of the JSON form.
	 *
	 * @return void
	 */
	public function testTheKeyTimestampIsNotSerialized(): void {
		$flag = new RotationFlag();
		$flag->setKeyUpdatedAtAtFlag(new DateTime('2026-11-30T00:00:00+00:00'));

		$this->assertArrayNotHasKey('keyUpdatedAtAtFlag', $flag->jsonSerialize());
		$this->assertSame('2026-11-30', $flag->getKeyUpdatedAtAtFlag()->format('Y-m-d'));
	}//end testTheKeyTimestampIsNotSerialized()
}//end class
