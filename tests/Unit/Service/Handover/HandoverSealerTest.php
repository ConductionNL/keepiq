<?php

/**
 * Unit tests for HandoverSealer: the content key is wrapped with ICrypto,
 * the payload opens only with the additional data of its own item and
 * client, and a failure carries no key, ciphertext or value (ADR-008).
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

use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\HandoverSealer;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Sealing, wrapping and opening of handover items.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverSealerTest extends TestCase {
	private const ITEM_ID = '5b0c8f3e-7a1d-4c2e-9f00-1234567890ab';
	private const OTHER_ITEM_ID = '5b0c8f3e-7a1d-4c2e-9f00-ba0987654321';
	private const CLIENT = '0f6a1e7c-3b2a-4d5e-8f90-aabbccddeeff';
	private const VALUE = 'sk-live-OpenRegister-4f9c2e1b';

	/**
	 * The instance secret of the fake ICrypto; changing it models a rotated secret.
	 *
	 * @var string
	 */
	private string $instanceSecret = 'instance-secret-one';

	/**
	 * A fake ICrypto: a real authenticated cipher keyed by the instance secret.
	 *
	 * @return ICrypto
	 */
	private function crypto(): ICrypto {
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(
			function (string $plain): string {
				$iv  = random_bytes(12);
				$tag = '';
				$out = openssl_encrypt($plain, 'aes-256-gcm', hash('sha256', $this->instanceSecret, true), OPENSSL_RAW_DATA, $iv, $tag);
				return base64_encode($iv . $tag . $out);
			}
		);
		$crypto->method('decrypt')->willReturnCallback(
			function (string $wrapped): string {
				$raw   = (string)base64_decode($wrapped, true);
				$plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', $this->instanceSecret, true), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
				if ($plain === false) {
					throw new RuntimeException('HMAC does not match.');
				}

				return $plain;
			}
		);

		return $crypto;
	}//end crypto()

	/**
	 * Seal a payload the way the staff browser does (WebCrypto appends the tag).
	 *
	 * @param string $itemId The item id in the additional data
	 * @param string $client The client id in the additional data
	 * @param string $json   The payload
	 *
	 * @return array{key: string, nonce: string, ciphertext: string}
	 */
	private function seal(string $itemId, string $client, string $json): array {
		$key   = random_bytes(32);
		$nonce = random_bytes(12);
		$tag   = '';
		$out   = openssl_encrypt($json, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, 'keepiq-handover-v1|' . $itemId . '|' . $client);

		return ['key' => base64_encode($key), 'nonce' => base64_encode($nonce), 'ciphertext' => base64_encode($out . $tag)];
	}//end seal()

	/**
	 * Build a stored item from a sealed payload.
	 *
	 * @param HandoverSealer                                         $sealer The sealer
	 * @param string                                                 $itemId The item id of the row
	 * @param array{key: string, nonce: string, ciphertext: string} $sealed The sealed payload
	 *
	 * @return HandoverItem
	 */
	private function stored(HandoverSealer $sealer, string $itemId, array $sealed): HandoverItem {
		$item = new HandoverItem();
		$item->setId($itemId);
		$item->setWrappedKey($sealer->wrap(keyB64: $sealed['key'], nonceB64: $sealed['nonce'], ciphertextB64: $sealed['ciphertext']));
		$item->setCiphertext($sealed['ciphertext']);
		$item->setNonce($sealed['nonce']);

		return $item;
	}//end stored()

	/**
	 * The fields come back once the key is unwrapped and the data matches.
	 *
	 * @return void
	 */
	public function testAPayloadSealedInTheBrowserOpensWithItsOwnItemAndClient(): void {
		$sealer = new HandoverSealer(crypto: $this->crypto());
		$sealed = $this->seal(itemId: self::ITEM_ID, client: self::CLIENT, json: (string)json_encode(['fields' => [['label' => 'API-sleutel', 'value' => self::VALUE], ['label' => 'Basis-URL', 'value' => 'https://zuiddrecht.conduction.cloud']]]));
		$item   = $this->stored(sealer: $sealer, itemId: self::ITEM_ID, sealed: $sealed);

		$this->assertSame(
			[['label' => 'API-sleutel', 'value' => self::VALUE], ['label' => 'Basis-URL', 'value' => 'https://zuiddrecht.conduction.cloud']],
			$sealer->open(item: $item, clientOrganisationId: self::CLIENT)
		);
	}//end testAPayloadSealedInTheBrowserOpensWithItsOwnItemAndClient()

	/**
	 * The stored wrapped key is not the content key.
	 *
	 * @return void
	 */
	public function testOnlyAWrappedKeyIsStored(): void {
		$sealer = new HandoverSealer(crypto: $this->crypto());
		$sealed = $this->seal(itemId: self::ITEM_ID, client: self::CLIENT, json: '{"fields":[{"label":"k","value":"v"}]}');
		$item   = $this->stored(sealer: $sealer, itemId: self::ITEM_ID, sealed: $sealed);

		$this->assertStringNotContainsString($sealed['key'], (string)$item->getWrappedKey());
		$this->assertStringNotContainsString(bin2hex((string)base64_decode($sealed['key'])), (string)$item->getWrappedKey());
	}//end testOnlyAWrappedKeyIsStored()

	/**
	 * A ciphertext moved to another item does not open (REQ-PHO-003).
	 *
	 * @return void
	 */
	public function testACiphertextMovedToAnotherItemDoesNotOpen(): void {
		$sealer = new HandoverSealer(crypto: $this->crypto());
		$sealed = $this->seal(itemId: self::ITEM_ID, client: self::CLIENT, json: '{"fields":[{"label":"k","value":"' . self::VALUE . '"}]}');
		$item   = $this->stored(sealer: $sealer, itemId: self::OTHER_ITEM_ID, sealed: $sealed);

		$this->assertRefused(check: 'open_failed', open: fn () => $sealer->open(item: $item, clientOrganisationId: self::CLIENT), sealed: $sealed);
	}//end testACiphertextMovedToAnotherItemDoesNotOpen()

	/**
	 * A ciphertext does not open for another client.
	 *
	 * @return void
	 */
	public function testACiphertextDoesNotOpenForAnotherClient(): void {
		$sealer = new HandoverSealer(crypto: $this->crypto());
		$sealed = $this->seal(itemId: self::ITEM_ID, client: self::CLIENT, json: '{"fields":[{"label":"k","value":"' . self::VALUE . '"}]}');
		$item   = $this->stored(sealer: $sealer, itemId: self::ITEM_ID, sealed: $sealed);

		$this->assertRefused(check: 'open_failed', open: fn () => $sealer->open(item: $item, clientOrganisationId: 'another-client'), sealed: $sealed);
	}//end testACiphertextDoesNotOpenForAnotherClient()

	/**
	 * A rotated instance secret makes the key unavailable (REQ-HHD-004).
	 *
	 * @return void
	 */
	public function testARotatedInstanceSecretMakesTheKeyUnavailable(): void {
		$sealer = new HandoverSealer(crypto: $this->crypto());
		$sealed = $this->seal(itemId: self::ITEM_ID, client: self::CLIENT, json: '{"fields":[{"label":"k","value":"' . self::VALUE . '"}]}');
		$item   = $this->stored(sealer: $sealer, itemId: self::ITEM_ID, sealed: $sealed);
		$this->instanceSecret = 'instance-secret-two';

		$this->assertRefused(check: 'key_unavailable', open: fn () => $sealer->open(item: $item, clientOrganisationId: self::CLIENT), sealed: $sealed);
	}//end testARotatedInstanceSecretMakesTheKeyUnavailable()

	/**
	 * A payload over 16 KiB is refused before anything is wrapped.
	 *
	 * @return void
	 */
	public function testAPayloadOver16KibIsRefused(): void {
		$sealer = new HandoverSealer(crypto: $this->crypto());
		$sealed = $this->seal(itemId: self::ITEM_ID, client: self::CLIENT, json: str_repeat('x', 16385));

		try {
			$sealer->wrap(keyB64: $sealed['key'], nonceB64: $sealed['nonce'], ciphertextB64: $sealed['ciphertext']);
			$this->fail('A payload over 16 KiB was wrapped');
		} catch (HandoverException $refused) {
			$this->assertSame(422, $refused->getStatus());
			$this->assertSame('size', $refused->getCheck());
		}
	}//end testAPayloadOver16KibIsRefused()

	/**
	 * A key that is not 256 bits is refused, and the message names no key.
	 *
	 * @return void
	 */
	public function testAShortKeyIsRefusedWithoutNamingIt(): void {
		$sealer = new HandoverSealer(crypto: $this->crypto());
		$key    = base64_encode(random_bytes(16));

		try {
			$sealer->wrap(keyB64: $key, nonceB64: base64_encode(random_bytes(12)), ciphertextB64: base64_encode(random_bytes(40)));
			$this->fail('A 128-bit key was wrapped');
		} catch (HandoverException $refused) {
			$this->assertSame('shape', $refused->getCheck());
			$this->assertStringNotContainsString($key, $refused->getMessage());
		}
	}//end testAShortKeyIsRefusedWithoutNamingIt()

	/**
	 * The additional data binds the item and the client.
	 *
	 * @return void
	 */
	public function testTheAdditionalDataBindsItemAndClient(): void {
		$sealer = new HandoverSealer(crypto: $this->crypto());
		$this->assertSame('keepiq-handover-v1|' . self::ITEM_ID . '|' . self::CLIENT, $sealer->additionalData(itemId: self::ITEM_ID, clientOrganisationId: self::CLIENT));
	}//end testTheAdditionalDataBindsItemAndClient()

	/**
	 * Assert a refusal with a check, and that nothing secret is in it.
	 *
	 * @param string                                                 $check  The expected check
	 * @param callable                                               $open   The opening
	 * @param array{key: string, nonce: string, ciphertext: string} $sealed The sealed payload
	 *
	 * @return void
	 */
	private function assertRefused(string $check, callable $open, array $sealed): void {
		try {
			$open();
			$this->fail('The item opened');
		} catch (HandoverException $refused) {
			$this->assertSame($check, $refused->getCheck());
			$this->assertSame(404, $refused->getStatus());
			$text = $refused->getMessage() . ' ' . (string)$refused->getPrevious()?->getMessage();
			foreach ([$sealed['key'], $sealed['ciphertext'], self::VALUE] as $secret) {
				$this->assertStringNotContainsString($secret, $text);
			}

			$this->assertNull($refused->getPrevious());
		}
	}//end assertRefused()
}//end class
