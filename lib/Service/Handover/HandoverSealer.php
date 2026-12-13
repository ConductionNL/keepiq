<?php

/**
 * Keepiq Handover Sealer
 *
 * Wraps the content key of a handover item with ICrypto and opens the item's
 * AES-256-GCM ciphertext once, at reveal (portal-handover design D1).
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

use OCA\Keepiq\Exception\HandoverSealException;
use OCP\Security\ICrypto;
use SensitiveParameter;
use Throwable;

/**
 * The staff browser seals the chosen fields with AES-256-GCM under a fresh
 * 256-bit key K and a 96-bit nonce, with additional data
 * `keepiq-handover-v1|<item id>|<client organisation id>`, and posts the
 * ciphertext (WebCrypto layout: ciphertext followed by the 16-byte tag), the
 * nonce and K. The server keeps only the ciphertext, the nonce and K wrapped
 * with ICrypto; the unwrapped key and the plaintext are never stored, logged
 * or audited, and every copy this class makes is wiped with sodium_memzero.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
 */
final class HandoverSealer {

	/**
	 * Version tag at the head of the additional data.
	 */
	public const AAD_PREFIX = 'keepiq-handover-v1';

	/**
	 * The largest payload (plaintext) the server accepts, in bytes.
	 */
	public const MAX_PAYLOAD_BYTES = 16384;

	private const KEY_BYTES = 32;

	private const NONCE_BYTES = 12;

	private const TAG_BYTES = 16;

	private const CIPHER = 'aes-256-gcm';

	/**
	 * Constructor.
	 *
	 * @param ICrypto $crypto Nextcloud's instance-secret encryption.
	 */
	public function __construct(
		private readonly ICrypto $crypto,
	) {
	}//end __construct()

	/**
	 * The additional data binding a ciphertext to its item and client, so a
	 * ciphertext copied onto another row does not open.
	 *
	 * @param string $itemId                 The handover item id.
	 * @param string $clientOrganisationId   The client organisation id.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
	 */
	public static function additionalData(string $itemId, string $clientOrganisationId): string {
		if ($itemId === '' || $clientOrganisationId === ''
			|| str_contains($itemId, '|') === true || str_contains($clientOrganisationId, '|') === true
		) {
			throw new HandoverSealException(reason: HandoverSealException::REASON_MALFORMED);
		}

		return self::AAD_PREFIX.'|'.$itemId.'|'.$clientOrganisationId;
	}//end additionalData()

	/**
	 * Check what the browser posted before anything is stored: a 96-bit nonce
	 * and a GCM ciphertext whose payload is at most 16 KiB.
	 *
	 * @param string $ciphertext The ciphertext with its tag (binary).
	 * @param string $nonce      The nonce (binary).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
	 */
	public static function assertSealedPayload(string $ciphertext, string $nonce): void {
		if (strlen($nonce) !== self::NONCE_BYTES || strlen($ciphertext) <= self::TAG_BYTES) {
			throw new HandoverSealException(reason: HandoverSealException::REASON_MALFORMED);
		}

		if ((strlen($ciphertext) - self::TAG_BYTES) > self::MAX_PAYLOAD_BYTES) {
			throw new HandoverSealException(reason: HandoverSealException::REASON_TOO_LARGE);
		}
	}//end assertSealedPayload()

	/**
	 * Wrap the content key with ICrypto for storage. The caller's copy of the
	 * key is wiped.
	 *
	 * @param string $key The 256-bit content key (binary); wiped on return.
	 *
	 * @return string The wrapped key, safe to store.
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
	 */
	public function wrapKey(#[SensitiveParameter] string &$key): string {
		try {
			if (strlen($key) !== self::KEY_BYTES) {
				throw new HandoverSealException(reason: HandoverSealException::REASON_MALFORMED);
			}

			$encoded = sodium_bin2base64($key, SODIUM_BASE64_VARIANT_ORIGINAL);
			try {
				return $this->crypto->encrypt($encoded);
			} finally {
				sodium_memzero($encoded);
			}
		} finally {
			sodium_memzero($key);
		}
	}//end wrapKey()

	/**
	 * Unwrap the content key and open the item's ciphertext. Every key copy is
	 * wiped before returning; the caller owns (and should wipe) the plaintext.
	 *
	 * @param string $wrappedKey           The ICrypto-wrapped key as stored.
	 * @param string $ciphertext           The ciphertext with its 16-byte tag (binary).
	 * @param string $nonce                The 96-bit nonce (binary).
	 * @param string $itemId               The handover item id.
	 * @param string $clientOrganisationId The client organisation id.
	 *
	 * @return string The plaintext payload (the JSON of the chosen fields).
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
	 */
	public function open(
		#[SensitiveParameter] string $wrappedKey,
		string $ciphertext,
		string $nonce,
		string $itemId,
		string $clientOrganisationId
	): string {
		self::assertSealedPayload(ciphertext: $ciphertext, nonce: $nonce);
		$aad = self::additionalData(itemId: $itemId, clientOrganisationId: $clientOrganisationId);

		$key = $this->unwrapKey(wrappedKey: $wrappedKey);
		try {
			$tag       = substr($ciphertext, -self::TAG_BYTES);
			$body      = substr($ciphertext, 0, -self::TAG_BYTES);
			$plaintext = openssl_decrypt($body, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad);
		} finally {
			sodium_memzero($key);
		}

		if ($plaintext === false) {
			throw new HandoverSealException(reason: HandoverSealException::REASON_OPEN_FAILED);
		}

		return $plaintext;
	}//end open()

	/**
	 * Unwrap the stored key.
	 *
	 * @param string $wrappedKey The ICrypto-wrapped key.
	 *
	 * @return string The 256-bit key (binary); the caller wipes it.
	 */
	private function unwrapKey(#[SensitiveParameter] string $wrappedKey): string {
		try {
			$encoded = $this->crypto->decrypt($wrappedKey);
		} catch (Throwable) {
			throw new HandoverSealException(reason: HandoverSealException::REASON_KEY_UNAVAILABLE);
		}

		try {
			$key = sodium_base642bin($encoded, SODIUM_BASE64_VARIANT_ORIGINAL);
		} catch (Throwable) {
			throw new HandoverSealException(reason: HandoverSealException::REASON_KEY_UNAVAILABLE);
		} finally {
			sodium_memzero($encoded);
		}

		if (strlen($key) !== self::KEY_BYTES) {
			sodium_memzero($key);
			throw new HandoverSealException(reason: HandoverSealException::REASON_KEY_UNAVAILABLE);
		}

		return $key;
	}//end unwrapKey()
}//end class
