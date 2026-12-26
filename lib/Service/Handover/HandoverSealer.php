<?php

/**
 * Keepiq HandoverSealer
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Handover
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

namespace OCA\Keepiq\Service\Handover;

use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Exception\HandoverException;
use OCP\Security\ICrypto;
use SensitiveParameter;
use Throwable;

/**
 * Key handling for a portal handover (ADR-008). The staff browser seals the
 * chosen fields with AES-256-GCM under a fresh 256-bit key; this class wraps
 * that key with Nextcloud's ICrypto under the instance secret and, once, at
 * the reveal, unwraps it and opens the ciphertext with the item's additional
 * data. The raw key and the plaintext are cleared from memory after use and
 * never reach a log, an exception message or the audit.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
 */
class HandoverSealer {
	/**
	 * The additional-data prefix, shared with the browser.
	 */
	public const AAD_PREFIX = 'keepiq-handover-v1';

	/**
	 * The largest plaintext payload accepted, in bytes.
	 */
	public const MAX_PAYLOAD_BYTES = 16384;

	private const KEY_BYTES = 32;
	private const NONCE_BYTES = 12;
	private const TAG_BYTES = 16;
	private const CIPHER = 'aes-256-gcm';

	/**
	 * Constructor.
	 *
	 * @param ICrypto $crypto Nextcloud's instance-secret crypto
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private ICrypto $crypto,
	) {
	}//end __construct()

	/**
	 * The additional data that binds a ciphertext to one item and one client.
	 *
	 * @param string $itemId               The handover item id
	 * @param string $clientOrganisationId The pipelinq client uuid
	 *
	 * @return string
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
	 */
	public function additionalData(string $itemId, string $clientOrganisationId): string {
		return self::AAD_PREFIX . '|' . $itemId . '|' . $clientOrganisationId;
	}//end additionalData()

	/**
	 * Check a sealed payload's shape and wrap its key. Returns the wrapped key;
	 * the raw key is cleared.
	 *
	 * @param string $keyB64        The base64 raw content key
	 * @param string $nonceB64      The base64 nonce
	 * @param string $ciphertextB64 The base64 ciphertext with its tag
	 *
	 * @return string The wrapped key
	 *
	 * @throws HandoverException 422 when the shape is wrong
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
	 */
	public function wrap(#[SensitiveParameter] string $keyB64, string $nonceB64, string $ciphertextB64): string {
		$rawKey = (string)base64_decode($keyB64, true);
		try {
			$this->assertShape(rawKey: $rawKey, nonceB64: $nonceB64, ciphertextB64: $ciphertextB64);
			$encoded = base64_encode($rawKey);
			$wrapped = $this->crypto->encrypt($encoded);
			sodium_memzero($encoded);
			return $wrapped;
		} finally {
			sodium_memzero($rawKey);
			sodium_memzero($keyB64);
		}
	}//end wrap()

	/**
	 * Unwrap an item's key and open its ciphertext. Returns the sealed fields
	 * as a list of {label, value}.
	 *
	 * @param HandoverItem $item                 The item, still holding its sealed material
	 * @param string       $clientOrganisationId The client of its handover
	 *
	 * @return array<int, array{label: string, value: string}>
	 *
	 * @throws HandoverException Check `key_unavailable` when the key cannot be unwrapped,
	 *                           `open_failed` when the tag or the additional data does not verify
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-content-key-is-handled-so-no-copy-outlives-the-item-req-hhd-004
	 */
	public function open(HandoverItem $item, string $clientOrganisationId): array {
		$rawKey = $this->unwrap(wrapped: (string)$item->getWrappedKey());
		try {
			$sealed = (string)base64_decode((string)$item->getCiphertext(), true);
			$nonce  = (string)base64_decode((string)$item->getNonce(), true);
			if (strlen($sealed) <= self::TAG_BYTES || strlen($nonce) !== self::NONCE_BYTES) {
				throw new HandoverException(message: 'Not found', check: 'open_failed');
			}

			$plain = openssl_decrypt(
				substr($sealed, 0, -self::TAG_BYTES),
				self::CIPHER,
				$rawKey,
				OPENSSL_RAW_DATA,
				$nonce,
				substr($sealed, -self::TAG_BYTES),
				$this->additionalData(itemId: $item->getId(), clientOrganisationId: $clientOrganisationId)
			);
			if ($plain === false) {
				throw new HandoverException(message: 'Not found', check: 'open_failed');
			}

			$fields = $this->fields(plain: $plain);
			sodium_memzero($plain);
			return $fields;
		} finally {
			sodium_memzero($rawKey);
		}
	}//end open()

	/**
	 * Unwrap a key with ICrypto.
	 *
	 * @param string $wrapped The wrapped key
	 *
	 * @return string The raw key
	 *
	 * @throws HandoverException Check `key_unavailable`
	 */
	private function unwrap(string $wrapped): string {
		try {
			$encoded = $this->crypto->decrypt($wrapped);
		} catch (Throwable) {
			// The cause names nothing secret, but it is not passed on either.
			throw new HandoverException(message: 'Not found', check: 'key_unavailable');
		}

		$rawKey = (string)base64_decode($encoded, true);
		sodium_memzero($encoded);
		if (strlen($rawKey) !== self::KEY_BYTES) {
			throw new HandoverException(message: 'Not found', check: 'key_unavailable');
		}

		return $rawKey;
	}//end unwrap()

	/**
	 * Refuse a payload whose key, nonce or ciphertext has the wrong size.
	 *
	 * @param string $rawKey        The raw key
	 * @param string $nonceB64      The base64 nonce
	 * @param string $ciphertextB64 The base64 ciphertext
	 *
	 * @return void
	 *
	 * @throws HandoverException 422
	 */
	private function assertShape(#[SensitiveParameter] string $rawKey, string $nonceB64, string $ciphertextB64): void {
		$nonce  = base64_decode($nonceB64, true);
		$sealed = base64_decode($ciphertextB64, true);
		if (self::keyAndNonceFit(rawKey: $rawKey, nonce: $nonce) === false || $sealed === false || strlen($sealed) <= self::TAG_BYTES) {
			throw new HandoverException(message: 'The sealed item is malformed', status: 422, check: 'shape');
		}

		if ((strlen($sealed) - self::TAG_BYTES) > self::MAX_PAYLOAD_BYTES) {
			throw new HandoverException(message: 'The sealed item is larger than 16 KiB', status: 422, check: 'size');
		}
	}//end assertShape()

	/**
	 * Whether the raw key and the decoded nonce have the sizes the cipher needs.
	 *
	 * @param string       $rawKey The raw key
	 * @param string|false $nonce  The decoded nonce, false when it was not base64
	 *
	 * @return bool
	 */
	private static function keyAndNonceFit(#[SensitiveParameter] string $rawKey, string|false $nonce): bool {
		return strlen($rawKey) === self::KEY_BYTES && $nonce !== false && strlen($nonce) === self::NONCE_BYTES;
	}//end keyAndNonceFit()

	/**
	 * The fields of an opened payload: `{"fields": [{"label", "value"}]}`.
	 *
	 * @param string $plain The plaintext JSON
	 *
	 * @return array<int, array{label: string, value: string}>
	 *
	 * @throws HandoverException Check `open_failed` on another shape
	 */
	private function fields(#[SensitiveParameter] string $plain): array {
		$decoded = json_decode($plain, true);
		if (is_array($decoded) === false || is_array($decoded['fields'] ?? null) === false) {
			throw new HandoverException(message: 'Not found', check: 'open_failed');
		}

		$fields = [];
		foreach ($decoded['fields'] as $field) {
			if (self::isField(field: $field) === false) {
				throw new HandoverException(message: 'Not found', check: 'open_failed');
			}

			$fields[] = ['label' => $field['label'], 'value' => $field['value']];
		}

		return $fields;
	}//end fields()

	/**
	 * Whether a decoded payload entry is a `{label, value}` pair of strings.
	 *
	 * @param mixed $field The decoded entry
	 *
	 * @return bool
	 */
	private static function isField(mixed $field): bool {
		return is_array($field) === true && is_string($field['label'] ?? null) === true && is_string($field['value'] ?? null) === true;
	}//end isField()
}//end class
