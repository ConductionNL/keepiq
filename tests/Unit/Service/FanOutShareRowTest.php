<?php

/**
 * FanOutShareRow: one submitted row of a team folder fan-out.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\FanOutShareRow;
use PHPUnit\Framework\TestCase;

/**
 * The row reads its three required fields, reports completeness, and builds the
 * recipient's ciphertext and the created and skipped reports.
 */
class FanOutShareRowTest extends TestCase {

	/**
	 * A row that names a source, a recipient and a key.
	 *
	 * @return array<string,mixed>
	 */
	private static function fullRow(): array {
		return [
			'sourceSecretId' => 'src-1',
			'targetUserId' => 'alice',
			'encryptedKey' => 'key-blob',
		];
	}//end fullRow()

	/**
	 * A row with all three fields is complete.
	 *
	 * @return void
	 */
	public function testARowWithSourceRecipientAndKeyIsComplete(): void {
		$row = new FanOutShareRow(row: self::fullRow());

		$this->assertSame(expected: 'src-1', actual: $row->sourceSecretId);
		$this->assertSame(expected: 'alice', actual: $row->targetUserId);
		$this->assertSame(expected: 'key-blob', actual: $row->encryptedKey);
		$this->assertTrue(condition: $row->isComplete());
	}//end testARowWithSourceRecipientAndKeyIsComplete()

	/**
	 * Each missing required field makes the row incomplete.
	 *
	 * @return void
	 */
	public function testARowMissingAnyRequiredFieldIsIncomplete(): void {
		foreach (['sourceSecretId', 'targetUserId', 'encryptedKey'] as $field) {
			$data = self::fullRow();
			unset($data[$field]);
			$row = new FanOutShareRow(row: $data);

			$this->assertFalse(condition: $row->isComplete(), message: $field . ' missing');
			$this->assertSame(expected: '', actual: $row->{$field});
		}

		$empty = self::fullRow();
		$empty['encryptedKey'] = '';
		$this->assertFalse(condition: (new FanOutShareRow(row: $empty))->isComplete());
	}//end testARowMissingAnyRequiredFieldIsIncomplete()

	/**
	 * An empty source or recipient makes the row incomplete, as a missing one does.
	 *
	 * @return void
	 */
	public function testAnEmptySourceOrRecipientIsIncomplete(): void {
		foreach (['sourceSecretId', 'targetUserId'] as $field) {
			$data = self::fullRow();
			$data[$field] = '';

			$this->assertFalse(condition: (new FanOutShareRow(row: $data))->isComplete(), message: $field . ' empty');
		}
	}//end testAnEmptySourceOrRecipientIsIncomplete()

	/**
	 * Non-string values are cast to strings.
	 *
	 * @return void
	 */
	public function testNumericValuesAreCastToStrings(): void {
		$row = new FanOutShareRow(row: ['sourceSecretId' => 12, 'targetUserId' => 'bob', 'encryptedKey' => 'k']);

		$this->assertSame(expected: '12', actual: $row->sourceSecretId);
	}//end testNumericValuesAreCastToStrings()

	/**
	 * The ciphertext carries the recipient and key, and the optional blobs when given.
	 *
	 * @return void
	 */
	public function testCiphertextCarriesTheRecipientKeyAndOptionalBlobs(): void {
		$data = self::fullRow() + [
			'encryptedLogin' => 'login-blob',
			'encryptedAdditionalFields' => 'fields-blob',
			'encryptedTotp' => 'totp-blob',
			'encryptedPasskeys' => 'passkeys-blob',
		];
		$cipher = (new FanOutShareRow(row: $data))->ciphertext();

		$this->assertSame(expected: 'alice', actual: $cipher->recipientId);
		$this->assertSame(expected: 'key-blob', actual: $cipher->key);
		$this->assertSame(expected: 'login-blob', actual: $cipher->login);
		$this->assertSame(expected: 'fields-blob', actual: $cipher->additionalFields);
		$this->assertSame(expected: 'totp-blob', actual: $cipher->totp);
		$this->assertSame(expected: 'passkeys-blob', actual: $cipher->passkeys);
	}//end testCiphertextCarriesTheRecipientKeyAndOptionalBlobs()

	/**
	 * Absent and empty optional blobs become null.
	 *
	 * @return void
	 */
	public function testAbsentAndEmptyOptionalBlobsBecomeNull(): void {
		$data = self::fullRow() + ['encryptedLogin' => '', 'encryptedTotp' => null];
		$cipher = (new FanOutShareRow(row: $data))->ciphertext();

		$this->assertNull(actual: $cipher->login);
		$this->assertNull(actual: $cipher->totp);
		$this->assertNull(actual: $cipher->additionalFields);
		$this->assertNull(actual: $cipher->passkeys);
	}//end testAbsentAndEmptyOptionalBlobsBecomeNull()

	/**
	 * The skipped report names the row and the reason.
	 *
	 * @return void
	 */
	public function testSkippedReportsTheRowAndTheReason(): void {
		$row = new FanOutShareRow(row: self::fullRow());

		$expected = ['sourceSecretId' => 'src-1', 'targetUserId' => 'alice', 'reason' => 'not shared'];
		$this->assertSame(expected: $expected, actual: $row->skipped(reason: 'not shared'));
	}//end testSkippedReportsTheRowAndTheReason()

	/**
	 * The created report names the row and the recipient's copy.
	 *
	 * @return void
	 */
	public function testCreatedReportsTheRowAndTheCopy(): void {
		$row = new FanOutShareRow(row: self::fullRow());

		$expected = ['sourceSecretId' => 'src-1', 'targetUserId' => 'alice', 'recipientSecretId' => 'copy-9'];
		$this->assertSame(expected: $expected, actual: $row->created(copyId: 'copy-9'));
	}//end testCreatedReportsTheRowAndTheCopy()
}//end class
