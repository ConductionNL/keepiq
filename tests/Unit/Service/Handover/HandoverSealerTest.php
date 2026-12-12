<?php

/**
 * Keepiq - HandoverSealer tests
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

use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\HandoverSealer;
use OCA\Keepiq\Tests\Support\HandoverFixture;
use PHPUnit\Framework\TestCase;

/**
 * The key is wrapped with ICrypto, a WebCrypto ciphertext opens with its
 * additional data, a moved ciphertext does not, and a changed instance secret
 * reads as key_unavailable without leaking the key.
 */
class HandoverSealerTest extends TestCase {
	/**
	 * A payload sealed by WebCrypto in a browser opens in PHP.
	 *
	 * @return void
	 */
	public function testWebCryptoVectorRoundTrip(): void {
		$vector = json_decode((string)file_get_contents(dirname(__DIR__, 4) . '/tests/fixtures/handover-webcrypto-vector.json'), true);
		$sealer = new HandoverSealer(crypto: HandoverFixture::crypto());
		$item   = HandoverFixture::item(['id' => $vector['itemId']]);
		$item->setWrappedKey($sealer->wrap(keyB64: $vector['key'], nonceB64: $vector['nonce'], ciphertextB64: $vector['ciphertext']));
		$item->setNonce($vector['nonce']);
		$item->setCiphertext($vector['ciphertext']);

		$fields = $sealer->open(item: $item, clientOrganisationId: $vector['client']);

		$this->assertSame([['label' => 'API-sleutel', 'value' => 'kq_test_9f8e7d6c5b4a'], ['label' => 'Basis-URL', 'value' => 'https://zuiddrecht.conduction.cloud/api']], $fields);
	}

	/**
	 * The stored wrapped key is not the raw key in any encoding.
	 *
	 * @return void
	 */
	public function testOnlyAWrappedKeyIsStored(): void {
		$sealed  = HandoverFixture::seal(itemId: 'item', client: HandoverFixture::CLIENT, fields: [['label' => 'x', 'value' => 'geheim']]);
		$wrapped = (new HandoverSealer(crypto: HandoverFixture::crypto()))->wrap(keyB64: $sealed['key'], nonceB64: $sealed['nonce'], ciphertextB64: $sealed['ciphertext']);

		$this->assertStringNotContainsString($sealed['key'], $wrapped);
		$this->assertStringNotContainsString(base64_decode($sealed['key']), $wrapped);
	}

	/**
	 * A ciphertext copied onto another item fails on the additional data.
	 *
	 * @return void
	 */
	public function testMovedCiphertextDoesNotOpen(): void {
		$sealer = new HandoverSealer(crypto: HandoverFixture::crypto());
		$sealed = HandoverFixture::seal(itemId: 'item-a', client: HandoverFixture::CLIENT, fields: [['label' => 'x', 'value' => 'geheim']]);
		$item   = HandoverFixture::item(['id' => 'item-b']);
		$item->setWrappedKey($sealer->wrap(keyB64: $sealed['key'], nonceB64: $sealed['nonce'], ciphertextB64: $sealed['ciphertext']));
		$item->setNonce($sealed['nonce']);
		$item->setCiphertext($sealed['ciphertext']);

		try {
			$sealer->open(item: $item, clientOrganisationId: HandoverFixture::CLIENT);
			$this->fail('A moved ciphertext opened');
		} catch (HandoverException $failure) {
			$this->assertSame('open_failed', $failure->getCheck());
			$this->assertStringNotContainsString('geheim', $failure->getMessage());
		}
	}

	/**
	 * Another client in the additional data fails too.
	 *
	 * @return void
	 */
	public function testOtherClientDoesNotOpen(): void {
		$sealer = new HandoverSealer(crypto: HandoverFixture::crypto());
		$sealed = HandoverFixture::seal(itemId: 'item-a', client: HandoverFixture::CLIENT, fields: [['label' => 'x', 'value' => 'v']]);
		$item   = HandoverFixture::item(['id' => 'item-a']);
		$item->setWrappedKey($sealer->wrap(keyB64: $sealed['key'], nonceB64: $sealed['nonce'], ciphertextB64: $sealed['ciphertext']));
		$item->setNonce($sealed['nonce']);
		$item->setCiphertext($sealed['ciphertext']);

		$this->expectException(HandoverException::class);
		$sealer->open(item: $item, clientOrganisationId: HandoverFixture::OTHER_CLIENT);
	}

	/**
	 * A key wrapped under an old instance secret reads as key_unavailable, and
	 * the exception carries no key or ciphertext.
	 *
	 * @return void
	 */
	public function testChangedInstanceSecretIsKeyUnavailable(): void {
		$sealed = HandoverFixture::seal(itemId: 'item-a', client: HandoverFixture::CLIENT, fields: [['label' => 'x', 'value' => 'v']]);
		$item   = HandoverFixture::item(['id' => 'item-a']);
		$item->setWrappedKey((new HandoverSealer(crypto: HandoverFixture::crypto('old')))->wrap(keyB64: $sealed['key'], nonceB64: $sealed['nonce'], ciphertextB64: $sealed['ciphertext']));
		$item->setNonce($sealed['nonce']);
		$item->setCiphertext($sealed['ciphertext']);

		try {
			(new HandoverSealer(crypto: HandoverFixture::crypto('new')))->open(item: $item, clientOrganisationId: HandoverFixture::CLIENT);
			$this->fail('Opened under a changed secret');
		} catch (HandoverException $failure) {
			$this->assertSame('key_unavailable', $failure->getCheck());
			$this->assertNull($failure->getPrevious());
			$this->assertStringNotContainsString($sealed['key'], $failure->getMessage() . $failure->getTraceAsString());
		}
	}

	/**
	 * Wrong sizes and a payload over 16 KiB are refused with 422.
	 *
	 * @return void
	 */
	public function testShapeAndSizeAreChecked(): void {
		$sealer = new HandoverSealer(crypto: HandoverFixture::crypto());
		$cases  = [
			[base64_encode(random_bytes(16)), base64_encode(random_bytes(12)), base64_encode(random_bytes(40))],
			[base64_encode(random_bytes(32)), base64_encode(random_bytes(16)), base64_encode(random_bytes(40))],
			[base64_encode(random_bytes(32)), base64_encode(random_bytes(12)), base64_encode(random_bytes(16384 + 17))],
		];
		foreach ($cases as [$key, $nonce, $ciphertext]) {
			try {
				$sealer->wrap(keyB64: $key, nonceB64: $nonce, ciphertextB64: $ciphertext);
				$this->fail('A malformed payload was wrapped');
			} catch (HandoverException $failure) {
				$this->assertSame(422, $failure->getStatus());
			}
		}
	}

	/**
	 * The additional data names the version, item and client.
	 *
	 * @return void
	 */
	public function testAdditionalData(): void {
		$this->assertSame('keepiq-handover-v1|i|c', (new HandoverSealer(crypto: HandoverFixture::crypto()))->additionalData(itemId: 'i', clientOrganisationId: 'c'));
	}
}
