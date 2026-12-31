<?php

/**
 * Unit tests for the RecoveryEnrolment entity: what the API shows of an enrolment, and what it never shows.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\RecoveryEnrolment;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Keepiq\Db\RecoveryEnrolment
 * @uses   \OCA\Keepiq\Db\StringPrimaryKey
 */
class RecoveryEnrolmentTest extends TestCase {

	/**
	 * An enrolment that holds the user's recovery envelope.
	 *
	 * @return RecoveryEnrolment
	 */
	private function enrolment(): RecoveryEnrolment {
		$enrolment = new RecoveryEnrolment();
		$enrolment->setId('enrol-1');
		$enrolment->setUserId('alice');
		$enrolment->setSuiteId('suite-1');
		$enrolment->setRecoveryKeyId('key-1');
		$enrolment->setEnvelope('SECRET-ENVELOPE');
		$enrolment->setEnrolledAt(new DateTime('2026-12-01T10:00:00+00:00'));

		return $enrolment;
	}//end enrolment()

	/**
	 * The envelope is the user's secret, so the API serialization never shows it.
	 *
	 * @return void
	 */
	public function testTheEnvelopeIsNeverSerialized(): void {
		$data = $this->enrolment()->jsonSerialize();

		$this->assertArrayNotHasKey('envelope', $data);
		$this->assertStringNotContainsString('SECRET-ENVELOPE', (string)json_encode($data));
	}//end testTheEnvelopeIsNeverSerialized()

	/**
	 * Every other column is shown, with the date in ISO 8601.
	 *
	 * @return void
	 */
	public function testTheEnrolmentIsSerializedWithAnIsoDate(): void {
		$this->assertSame(
			[
				'id' => 'enrol-1',
				'userId' => 'alice',
				'suiteId' => 'suite-1',
				'recoveryKeyId' => 'key-1',
				'enrolledAt' => '2026-12-01T10:00:00+00:00',
			],
			$this->enrolment()->jsonSerialize()
		);
	}//end testTheEnrolmentIsSerializedWithAnIsoDate()

	/**
	 * An enrolment without a date serializes it as null, not as an error.
	 *
	 * @return void
	 */
	public function testAnEnrolmentWithoutADateSerializesNull(): void {
		$enrolment = new RecoveryEnrolment();
		$enrolment->setId('enrol-2');

		$this->assertNull($enrolment->jsonSerialize()['enrolledAt']);
	}//end testAnEnrolmentWithoutADateSerializesNull()

	/**
	 * Its columns are typed, so a database value is cast the way the table holds it.
	 *
	 * @return void
	 */
	public function testTheColumnsAreTyped(): void {
		$types = (new RecoveryEnrolment())->getFieldTypes();

		$this->assertSame('datetime', $types['enrolledAt']);
		$this->assertSame('string', $types['envelope']);
		$this->assertSame('string', $types['recoveryKeyId']);
	}//end testTheColumnsAreTyped()
}//end class
