<?php

/**
 * Unit tests for one row of a share fan-out request.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\FanOutShareRow;
use PHPUnit\Framework\TestCase;

/**
 * Covers completeness, the recipient ciphertext and the two answer shapes of a fan-out row.
 */
class FanOutShareRowTest extends TestCase {

	/**
	 * A row is complete only with a source secret, a target user and an encrypted key.
	 *
	 * @return void
	 */
	public function testARowNeedsSourceTargetAndKey(): void {
		$full = ['sourceSecretId' => 's-1', 'targetUserId' => 'bob', 'encryptedKey' => 'k'];

		$this->assertTrue((new FanOutShareRow($full))->isComplete());
		foreach (array_keys($full) as $missing) {
			$partial = $full;
			unset($partial[$missing]);
			$this->assertFalse((new FanOutShareRow($partial))->isComplete(), $missing);
			$partial[$missing] = '';
			$this->assertFalse((new FanOutShareRow($partial))->isComplete(), $missing);
		}
	}//end testARowNeedsSourceTargetAndKey()

	/**
	 * The ciphertext carries the target as recipient, the key and each optional field.
	 *
	 * @return void
	 */
	public function testCiphertextCarriesTheRecipientAndOptionalFields(): void {
		$row = new FanOutShareRow(
			[
				'sourceSecretId' => 's-1',
				'targetUserId' => 'bob',
				'encryptedKey' => 'k',
				'encryptedLogin' => 'l',
				'encryptedAdditionalFields' => 'a',
				'encryptedTotp' => 't',
				'encryptedPasskeys' => 'p',
			]
		);

		$ciphertext = $row->ciphertext();

		$this->assertSame('bob', $ciphertext->recipientId);
		$this->assertSame('k', $ciphertext->key);
		$this->assertSame('l', $ciphertext->login);
		$this->assertSame('a', $ciphertext->additionalFields);
		$this->assertSame('t', $ciphertext->totp);
		$this->assertSame('p', $ciphertext->passkeys);
	}//end testCiphertextCarriesTheRecipientAndOptionalFields()

	/**
	 * Missing and empty optional fields both become null.
	 *
	 * @return void
	 */
	public function testEmptyOptionalFieldsBecomeNull(): void {
		$row = new FanOutShareRow(['sourceSecretId' => 's-1', 'targetUserId' => 'bob', 'encryptedKey' => 'k', 'encryptedLogin' => '']);

		$ciphertext = $row->ciphertext();

		$this->assertNull($ciphertext->login);
		$this->assertNull($ciphertext->additionalFields);
		$this->assertNull($ciphertext->totp);
		$this->assertNull($ciphertext->passkeys);
	}//end testEmptyOptionalFieldsBecomeNull()

	/**
	 * The skipped and created answers name the source and target, with the reason or the new copy id.
	 *
	 * @return void
	 */
	public function testAnswerShapes(): void {
		$row = new FanOutShareRow(['sourceSecretId' => 's-1', 'targetUserId' => 'bob', 'encryptedKey' => 'k']);

		$this->assertSame(['sourceSecretId' => 's-1', 'targetUserId' => 'bob', 'reason' => 'no_access'], $row->skipped('no_access'));
		$this->assertSame(['sourceSecretId' => 's-1', 'targetUserId' => 'bob', 'recipientSecretId' => 'copy-9'], $row->created('copy-9'));
	}//end testAnswerShapes()

	/**
	 * Non-string row values are read as strings, and an empty row is incomplete.
	 *
	 * @return void
	 */
	public function testValuesAreReadAsStrings(): void {
		$row = new FanOutShareRow(['sourceSecretId' => 12, 'targetUserId' => 'bob', 'encryptedKey' => 'k']);

		$this->assertSame('12', $row->sourceSecretId);
		$this->assertFalse((new FanOutShareRow([]))->isComplete());
	}//end testValuesAreReadAsStrings()
}//end class
