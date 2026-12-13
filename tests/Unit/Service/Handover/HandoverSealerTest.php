<?php

/**
 * HandoverSealer unit tests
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

use OCA\Keepiq\Exception\HandoverSealException;
use OCA\Keepiq\Service\Handover\HandoverSealer;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @covers \OCA\Keepiq\Service\Handover\HandoverSealer
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
 */
final class HandoverSealerTest extends TestCase {

	/*
	 * A vector made with Node's WebCrypto (crypto.subtle.encrypt, AES-GCM,
	 * 128-bit tag appended): key bytes 1..32, nonce bytes 0xa0..0xab,
	 * additional data keepiq-handover-v1|item-0001|client-zuiddrecht.
	 */
	private const KEY = 'AQIDBAUGBwgJCgsMDQ4PEBESExQVFhcYGRobHB0eHyA=';

	private const NONCE = 'oKGio6Slpqeoqaqr';

	private const CIPHERTEXT = '4qofCpzXP2hdNIAqocwN9zuyxW09BEKoBS20kScr+g8TvuuXg7vGUXJFpqDHFDMLYpQcpa7+kvdyxsGRsVMnPf4OgciMXS2dr/VkziCyj6u97CxkV5ciH+eIs1ODoyfEZ7Z2cySZOcTU5StUDjs014qrJXHr5w3iPWWcuM1h';

	private const PLAINTEXT = '[{"label":"API-sleutel","value":"or_live_3f9a"},{"label":"Base URL","value":"https://api.zuiddrecht.example"}]';

	/**
	 * An ICrypto that wraps reversibly with a marker, so the test can see what
	 * was handed to it without a Nextcloud instance secret.
	 *
	 * @param array<int, string> $seen Receives every plaintext passed to encrypt().
	 *
	 * @return ICrypto
	 */
	private function crypto(array &$seen = []): ICrypto {
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(
			static function (string $plain) use (&$seen): string {
				$seen[] = $plain;
				return 'wrapped:'.strrev($plain);
			}
		);
		$crypto->method('decrypt')->willReturnCallback(
			static function (string $wrapped): string {
				if (str_starts_with($wrapped, 'wrapped:') === false) {
					throw new RuntimeException('HMAC does not match.');
				}

				return strrev(substr($wrapped, strlen('wrapped:')));
			}
		);

		return $crypto;
	}

	/**
	 * Wrap the vector's key.
	 *
	 * @param HandoverSealer $sealer The sealer.
	 *
	 * @return string
	 */
	private static function wrapped(HandoverSealer $sealer): string {
		$key = base64_decode(self::KEY, true);
		return $sealer->wrapKey($key);
	}

	public function testWebCryptoCiphertextOpensWithTheWrappedKey(): void {
		$sealer = new HandoverSealer($this->crypto());

		$plain = $sealer->open(
			self::wrapped($sealer),
			base64_decode(self::CIPHERTEXT, true),
			base64_decode(self::NONCE, true),
			'item-0001',
			'client-zuiddrecht'
		);

		self::assertSame(self::PLAINTEXT, $plain);
	}

	public function testWrapStoresNoRawKeyAndWipesTheCallersCopy(): void {
		$seen   = [];
		$sealer = new HandoverSealer($this->crypto($seen));
		$key    = base64_decode(self::KEY, true);
		$raw    = $key;

		$wrapped = $sealer->wrapKey($key);

		self::assertNull($key, 'the caller\'s key is wiped (sodium_memzero)');
		self::assertStringNotContainsString($raw, $wrapped);
		self::assertStringNotContainsString(self::KEY, $wrapped);
		self::assertSame([self::KEY], $seen, 'only ICrypto sees the key');
	}

	public function testACiphertextMovedToAnotherItemDoesNotOpen(): void {
		$sealer = new HandoverSealer($this->crypto());

		try {
			$sealer->open(
				self::wrapped($sealer),
				base64_decode(self::CIPHERTEXT, true),
				base64_decode(self::NONCE, true),
				'item-0002',
				'client-zuiddrecht'
			);
			self::fail('opened under another item');
		} catch (HandoverSealException $e) {
			self::assertSame(HandoverSealException::REASON_OPEN_FAILED, $e->reason);
		}
	}

	public function testACiphertextMovedToAnotherClientDoesNotOpen(): void {
		$sealer = new HandoverSealer($this->crypto());

		$this->expectException(HandoverSealException::class);
		$sealer->open(
			self::wrapped($sealer),
			base64_decode(self::CIPHERTEXT, true),
			base64_decode(self::NONCE, true),
			'item-0001',
			'client-elders'
		);
	}

	public function testATamperedTagDoesNotOpen(): void {
		$sealer     = new HandoverSealer($this->crypto());
		$ciphertext = base64_decode(self::CIPHERTEXT, true);
		$ciphertext[strlen($ciphertext) - 1] = chr(ord($ciphertext[strlen($ciphertext) - 1]) ^ 1);

		try {
			$sealer->open(self::wrapped($sealer), $ciphertext, base64_decode(self::NONCE, true), 'item-0001', 'client-zuiddrecht');
			self::fail('opened with a tampered tag');
		} catch (HandoverSealException $e) {
			self::assertSame(HandoverSealException::REASON_OPEN_FAILED, $e->reason);
		}
	}

	public function testAKeyICryptoCannotUnwrapIsKeyUnavailable(): void {
		$sealer = new HandoverSealer($this->crypto());

		try {
			$sealer->open('not-wrapped-here', base64_decode(self::CIPHERTEXT, true), base64_decode(self::NONCE, true), 'item-0001', 'client-zuiddrecht');
			self::fail('opened with an unwrappable key');
		} catch (HandoverSealException $e) {
			self::assertSame(HandoverSealException::REASON_KEY_UNAVAILABLE, $e->reason);
			self::assertStringNotContainsString('HMAC', $e->getMessage());
		}
	}

	public function testAKeyOfTheWrongLengthIsRefused(): void {
		$sealer = new HandoverSealer($this->crypto());
		$short  = random_bytes(16);

		$this->expectException(HandoverSealException::class);
		$sealer->wrapKey($short);
	}

	public function testAPayloadOver16KiBIsRefused(): void {
		try {
			HandoverSealer::assertSealedPayload(str_repeat('x', 16384 + 16 + 1), random_bytes(12));
			self::fail('accepted a payload over 16 KiB');
		} catch (HandoverSealException $e) {
			self::assertSame(HandoverSealException::REASON_TOO_LARGE, $e->reason);
		}

		HandoverSealer::assertSealedPayload(str_repeat('x', 16384 + 16), random_bytes(12));
		$this->addToAssertionCount(1);
	}

	public function testAWrongNonceLengthIsMalformed(): void {
		try {
			HandoverSealer::assertSealedPayload(base64_decode(self::CIPHERTEXT, true), random_bytes(16));
			self::fail('accepted a 128-bit nonce');
		} catch (HandoverSealException $e) {
			self::assertSame(HandoverSealException::REASON_MALFORMED, $e->reason);
		}
	}

	public function testTheAdditionalDataNamesVersionItemAndClient(): void {
		self::assertSame('keepiq-handover-v1|item-0001|client-zuiddrecht', HandoverSealer::additionalData('item-0001', 'client-zuiddrecht'));

		$this->expectException(HandoverSealException::class);
		HandoverSealer::additionalData('item|0001', 'client-zuiddrecht');
	}
}
