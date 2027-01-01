<?php

/**
 * Unit tests for the RecoveryRequest entity: what the API shows of a request, and what it never shows.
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
use OCA\Keepiq\Db\RecoveryRequest;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Keepiq\Db\RecoveryRequest
 * @uses   \OCA\Keepiq\Db\StringPrimaryKey
 */
class RecoveryRequestTest extends TestCase {

	/**
	 * A fulfilled request that still holds its sealed result.
	 *
	 * @return RecoveryRequest
	 */
	private function request(): RecoveryRequest {
		$request = new RecoveryRequest();
		$request->setId('req-1');
		$request->setUserId('alice');
		$request->setSuiteId('suite-1');
		$request->setEnrolmentId('enrol-1');
		$request->setRequestPublicKey('PUBKEY');
		$request->setStatus('fulfilled');
		$request->setCreatedAt(new DateTime('2026-12-01T10:00:00+00:00'));
		$request->setExpiresAt(new DateTime('2026-12-02T10:00:00+00:00'));
		$request->setHandledBy('officer-1');
		$request->setSealedResult('SEALED-PRIVATE-KEY');
		$request->setFulfilledAt(new DateTime('2026-12-01T11:30:00+00:00'));
		$request->setPurpose('password');

		return $request;
	}//end request()

	/**
	 * The sealed private key never goes out through the API serialization.
	 *
	 * @return void
	 */
	public function testTheSealedResultIsNeverSerialized(): void {
		$data = $this->request()->jsonSerialize();

		$this->assertArrayNotHasKey('sealedResult', $data);
		$this->assertStringNotContainsString('SEALED-PRIVATE-KEY', (string)json_encode($data));
	}//end testTheSealedResultIsNeverSerialized()

	/**
	 * Every other column is shown, with dates in ISO 8601.
	 *
	 * @return void
	 */
	public function testTheRequestIsSerializedWithIsoDates(): void {
		$this->assertSame(
			[
				'id' => 'req-1',
				'userId' => 'alice',
				'suiteId' => 'suite-1',
				'enrolmentId' => 'enrol-1',
				'requestPublicKey' => 'PUBKEY',
				'status' => 'fulfilled',
				'createdAt' => '2026-12-01T10:00:00+00:00',
				'expiresAt' => '2026-12-02T10:00:00+00:00',
				'handledBy' => 'officer-1',
				'fulfilledAt' => '2026-12-01T11:30:00+00:00',
				'purpose' => 'password',
			],
			$this->request()->jsonSerialize()
		);
	}//end testTheRequestIsSerializedWithIsoDates()

	/**
	 * A request nobody handled yet shows empty dates and no officer, not an error.
	 *
	 * @return void
	 */
	public function testAFreshRequestSerializesWithoutDatesOrOfficer(): void {
		$request = new RecoveryRequest();
		$request->setId('req-2');
		$request->setStatus('pending');

		$data = $request->jsonSerialize();

		$this->assertSame('pending', $data['status']);
		$this->assertNull($data['createdAt']);
		$this->assertNull($data['expiresAt']);
		$this->assertNull($data['fulfilledAt']);
		$this->assertNull($data['handledBy']);
		$this->assertSame('', $data['purpose']);
	}//end testAFreshRequestSerializesWithoutDatesOrOfficer()

	/**
	 * Its columns are typed, so a database value is cast the way the table holds it.
	 *
	 * @return void
	 */
	public function testTheColumnsAreTyped(): void {
		$types = (new RecoveryRequest())->getFieldTypes();

		$this->assertSame('datetime', $types['createdAt']);
		$this->assertSame('datetime', $types['expiresAt']);
		$this->assertSame('datetime', $types['fulfilledAt']);
		$this->assertSame('string', $types['sealedResult']);
		$this->assertSame('string', $types['purpose']);
	}//end testTheColumnsAreTyped()
}//end class
