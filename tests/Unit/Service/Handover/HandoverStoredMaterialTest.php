<?php

/**
 * Keepiq HandoverStoredMaterialTest
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use DateTime;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Db\SecretVersionMapper;
use OCA\Keepiq\Service\Handover\HandoverDraft;
use OCA\Keepiq\Service\Handover\HandoverSealer;
use OCA\Keepiq\Service\Handover\HandoverWriter;
use OCP\IDBConnection;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

/**
 * Scenario "Only ciphertext and a wrapped key are stored": the stored item row
 * holds the ciphertext, the nonce and a wrapped key, and no column holds the raw
 * content key or the plaintext value.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
 */
class HandoverStoredMaterialTest extends TestCase {
	private const PLAINTEXT = 'sk-live-0123456789-the-secret-value';

	/**
	 * Seal a payload the way the staff browser does.
	 *
	 * @param string $rawKey The raw 256-bit key
	 * @param string $nonce  The 96-bit nonce
	 * @param string $itemId The item id
	 *
	 * @return string The base64 ciphertext with its tag
	 */
	private function seal(string $rawKey, string $nonce, string $itemId): string {
		$tag = '';
		$sealed = openssl_encrypt(
			(string)json_encode([['label' => 'Key', 'value' => self::PLAINTEXT]]),
			'aes-256-gcm',
			$rawKey,
			OPENSSL_RAW_DATA,
			$nonce,
			$tag,
			'keepiq-handover-v1|' . $itemId . '|org-1'
		);

		return base64_encode($sealed . $tag);
	}//end seal()

	/**
	 * The stored item row holds sealed material only.
	 *
	 * @return void
	 */
	public function testTheStoredItemHoldsCiphertextNonceAndAWrappedKeyOnly(): void {
		$itemId = '5b0c8f3e-7a1d-4c2e-9f00-1234567890ab';
		$rawKey = random_bytes(32);
		$nonce = random_bytes(12);
		$ciphertext = $this->seal(rawKey: $rawKey, nonce: $nonce, itemId: $itemId);

		$crypto = $this->createStub(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $plain): string => 'wrapped:' . strrev($plain));
		$versions = $this->createStub(SecretVersionMapper::class);
		$versions->method('nextVersionNumber')->willReturn(1);
		$writer = new HandoverWriter(
			new HandoverSealer($crypto),
			$this->createStub(HandoverMapper::class),
			$this->createStub(HandoverItemMapper::class),
			$versions,
			$this->createStub(IDBConnection::class)
		);

		$draft = new HandoverDraft(
			body: [
				'clientOrganisationId' => 'org-1',
				'environmentRef' => 'env-1',
				'recipients' => ['portal:a'],
				'items' => [
					[
						'id' => $itemId,
						'secretId' => 'secret-1',
						'label' => 'API key',
						'type' => 'api_key',
						'fieldLabels' => ['Key'],
						'ciphertext' => $ciphertext,
						'nonce' => base64_encode($nonce),
						'key' => base64_encode($rawKey),
					],
				],
				'expiryHours' => 24,
				'confirmationRequired' => true,
				'rotationAllowed' => false,
				'note' => 'Hello',
			]
		);
		$checked = [
			'client' => ['id' => 'org-1', 'name' => 'Acme'],
			'environment' => ['ref' => 'env-1', 'label' => 'Production'],
			'recipients' => [['subjectRef' => 'portal:a', 'name' => 'Anna']],
		];

		[, $rows] = $writer->write($draft, $checked, ['uid' => 'alice', 'name' => 'Alice'], new DateTime('2026-12-28 10:00:00'));

		$row = $rows[0];
		$this->assertInstanceOf(HandoverItem::class, $row);
		$this->assertSame($ciphertext, $row->getCiphertext());
		$this->assertSame(base64_encode($nonce), $row->getNonce());
		$this->assertNotSame('', (string)$row->getWrappedKey());
		$this->assertNotSame(base64_encode($rawKey), $row->getWrappedKey());

		$columns = [];
		foreach (array_keys($row->getFieldTypes()) as $field) {
			$value = $row->{'get' . ucfirst($field)}();
			if ($value instanceof DateTime) {
				$value = $value->format('c');
			}

			$columns[$field] = $value;
		}

		$stored = (string)json_encode($columns, JSON_UNESCAPED_SLASHES);
		$this->assertStringContainsString($ciphertext, $stored);
		$this->assertStringNotContainsString(base64_encode($rawKey), $stored);
		$this->assertStringNotContainsString(bin2hex($rawKey), $stored);
		$this->assertStringNotContainsString(self::PLAINTEXT, $stored);
		$this->assertStringNotContainsString(base64_encode(self::PLAINTEXT), $stored);
	}//end testTheStoredItemHoldsCiphertextNonceAndAWrappedKeyOnly()
}//end class
