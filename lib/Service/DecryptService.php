<?php

/**
 * Keepiq Decrypt Service
 *
 * Stateless decryption service for RSA-OAEP and AES-256-GCM operations.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use OCA\Keepiq\Exception\DecryptionException;
use OCA\Keepiq\Kernel\Contracts\DecryptServiceInterface;
use OpenSSLAsymmetricKey;

/**
 * Stateless decryption service. No database access, no entity awareness.
 *
 * Implements:
 * - RSA-OAEP-SHA256 chunk parsing (D5): read chunk count, decrypt each 512-byte block
 * - AES-256-GCM envelope parsing (D4): parse version/salt/IV/ciphertext/tag
 *
 * The encrypted blobs are base64-encoded.
 */
class DecryptService implements DecryptServiceInterface {
	private const ENVELOPE_VERSION = 1;
	private const RSA_BLOCK_SIZE = 512;
	private const AES_SALT_LENGTH = 16;
	private const AES_IV_LENGTH = 12;
	private const AES_TAG_LENGTH = 16;

	/**
	 * Decrypt RSA-OAEP-SHA256 chunked ciphertext with a private key.
	 *
	 * @param string $ciphertext Base64-encoded chunked ciphertext
	 * @param string $privateKeyPem PEM-encoded private key (decrypted)
	 *
	 * @return string Decrypted plaintext
	 *
	 * @throws DecryptionException
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-3
	 */
	public function rsaDecrypt(string $ciphertext, string $privateKeyPem): string {
		$raw = base64_decode($ciphertext, true);
		if ($raw === false || strlen($raw) < 4) {
			throw new DecryptionException(message:'Invalid RSA ciphertext format');
		}

		$privateKey = $this->privateKeyOf(pem: $privateKeyPem);

		$plaintext = '';
		foreach ($this->rsaBlocks(raw: $raw) as $i => $block) {
			$decrypted = $this->rawPrivateDecrypt(block: $block, privateKey: $privateKey);

			// @codeCoverageIgnoreStart
			if ($decrypted === null) {
				throw new DecryptionException(message:'RSA decryption failed for chunk ' . $i . ': ' . openssl_error_string());
			}

			// @codeCoverageIgnoreEnd
			$plaintext .= $this->oaepSha256Unpad(encoded: $decrypted, blockSize: self::RSA_BLOCK_SIZE);
		}

		return $plaintext;
	}//end rsaDecrypt()

	/**
	 * Load a PEM private key.
	 *
	 * @param string $pem PEM-encoded private key
	 *
	 * @return OpenSSLAsymmetricKey The key
	 *
	 * @throws DecryptionException When the PEM is not a private key
	 */
	private function privateKeyOf(string $pem): OpenSSLAsymmetricKey {
		$privateKey = openssl_pkey_get_private(private_key: $pem);
		if ($privateKey === false) {
			throw new DecryptionException(message:'Invalid private key PEM');
		}

		return $privateKey;
	}//end privateKeyOf()

	/**
	 * Split a decoded chunked ciphertext into its RSA blocks.
	 *
	 * @param string $raw Decoded ciphertext: 4-byte chunk count, then the blocks
	 *
	 * @return array<int,string> The blocks in order
	 *
	 * @throws DecryptionException When the length does not match the chunk count
	 */
	private function rsaBlocks(string $raw): array {
		$chunkCount = unpack('N', substr($raw, 0, 4))[1];
		$expectedLength = 4 + ($chunkCount * self::RSA_BLOCK_SIZE);
		if (strlen($raw) !== $expectedLength) {
			throw new DecryptionException(
				message: "RSA ciphertext length mismatch: expected {$expectedLength}, got " . strlen($raw)
			);
		}

		$blocks = [];
		for ($i = 0; $i < $chunkCount; $i++) {
			$blocks[] = substr($raw, 4 + ($i * self::RSA_BLOCK_SIZE), self::RSA_BLOCK_SIZE);
		}

		return $blocks;
	}//end rsaBlocks()

	/**
	 * Raw RSA private-key operation on one block, without padding removal.
	 *
	 * PHP's openssl_private_decrypt(OPENSSL_PKCS1_OAEP_PADDING) hard-codes the
	 * OAEP/MGF1 hash to SHA-1; the ciphertext is SHA-256 OAEP (matching
	 * WebCrypto), so the caller strips the padding itself.
	 *
	 * @param string $block One RSA block
	 * @param OpenSSLAsymmetricKey $privateKey The private key
	 *
	 * @return string|null The decrypted encoded message, or null when OpenSSL refused
	 */
	private function rawPrivateDecrypt(string $block, OpenSSLAsymmetricKey $privateKey): ?string {
		$decrypted = '';
		$success = openssl_private_decrypt(
			data: $block,
			decrypted_data: $decrypted,
			private_key: $privateKey,
			padding: OPENSSL_NO_PADDING
		);
		if ($success === false) {
			return null;
		}

		return $decrypted;
	}//end rawPrivateDecrypt()

	/**
	 * Remove EME-OAEP padding (RFC 8017 §7.1.2) with SHA-256 as both the label
	 * hash and the MGF1 hash, recovering the original message from a raw-RSA
	 * decrypted block.
	 *
	 * @param string $encoded The raw-decrypted encoded message (EM), length blockSize
	 * @param int $blockSize The RSA modulus size in bytes (k)
	 *
	 * @return string The recovered message
	 *
	 * @throws DecryptionException When the OAEP structure is invalid
	 */
	private function oaepSha256Unpad(string $encoded, int $blockSize): string {
		// SHA-256 output length.
		$hLen = 32;

		// @codeCoverageIgnoreStart
		if (strlen($encoded) !== $blockSize || $encoded[0] !== "\0") {
			throw new DecryptionException(message:'Invalid OAEP block');
		}

		// @codeCoverageIgnoreEnd
		$maskedSeed = substr($encoded, 1, $hLen);
		$maskedDb = substr($encoded, 1 + $hLen);

		$seedMask = (new CryptoPrimitives())->mgf1Sha256(seed: $maskedDb, length: $hLen);
		$seed = $maskedSeed ^ $seedMask;

		$dbMask = (new CryptoPrimitives())->mgf1Sha256(seed: $seed, length: ($blockSize - $hLen - 1));
		$dataBlock = $maskedDb ^ $dbMask;

		// DB = lHash' || PS || 0x01 || M. Verify lHash and locate the 0x01 marker.
		$lHash = hash('sha256', '', true);

		// @codeCoverageIgnoreStart
		if (hash_equals($lHash, substr($dataBlock, 0, $hLen)) === false) {
			throw new DecryptionException(message:'OAEP label hash mismatch');
		}

		// @codeCoverageIgnoreEnd
		return $this->messageAfterMarker(rest: substr($dataBlock, $hLen));
	}//end oaepSha256Unpad()

	/**
	 * The message that follows the zero padding string and the 0x01 marker.
	 *
	 * @param string $rest The data block after the label hash: PS || 0x01 || M
	 *
	 * @return string The recovered message
	 *
	 * @throws DecryptionException When the marker is missing or the padding string is not all zero
	 */
	private function messageAfterMarker(string $rest): string {
		$markerPos = strpos($rest, "\x01");

		// @codeCoverageIgnoreStart
		if ($markerPos === false) {
			throw new DecryptionException(message:'OAEP marker not found');
		}

		// PS must be all-zero up to the marker.
		if (substr($rest, 0, $markerPos) !== str_repeat("\0", $markerPos)) {
			throw new DecryptionException(message:'OAEP padding string is non-zero');
		}

		// @codeCoverageIgnoreEnd
		return substr($rest, $markerPos + 1);
	}//end messageAfterMarker()

	/**
	 * Decrypt AES-256-GCM envelope with a raw 32-byte key.
	 *
	 * @param string $envelope Base64-encoded envelope
	 * @param string $key Raw 32-byte AES key
	 *
	 * @return string Decrypted plaintext
	 *
	 * @throws DecryptionException
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-3
	 */
	public function aesDecrypt(string $envelope, string $key): string {
		$plaintext = $this->gcmOpen(raw: $this->openedEnvelope(envelope: $envelope), key: $key);
		if ($plaintext === false) {
			throw new DecryptionException(message:'AES-256-GCM decryption failed (authentication tag mismatch)');
		}

		return $plaintext;
	}//end aesDecrypt()

	/**
	 * Decrypt a PEM private key from an AES envelope using a password.
	 *
	 * @param string $blob Base64-encoded envelope containing the encrypted private key
	 * @param string $password The master password (or passphrase)
	 *
	 * @return string PEM-encoded private key
	 *
	 * @throws DecryptionException
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-3
	 */
	public function decryptPrivateKey(string $blob, string $password): string {
		$raw = $this->openedEnvelope(envelope: $blob);

		$salt = substr($raw, 4, self::AES_SALT_LENGTH);
		$key = $this->deriveKey(password: $password, salt: $salt);

		$plaintext = $this->gcmOpen(raw: $raw, key: $key);
		if ($plaintext === false) {
			throw new DecryptionException(message:'Private key decryption failed (wrong password or corrupted blob)');
		}

		return $plaintext;
	}//end decryptPrivateKey()

	/**
	 * The raw envelope, once it decodes, is long enough and has this version.
	 *
	 * @param string $envelope Base64-encoded envelope: version(4) + salt(16) + IV(12) + ciphertext + tag(16)
	 *
	 * @return string The raw envelope
	 *
	 * @throws DecryptionException
	 */
	private function openedEnvelope(string $envelope): string {
		$raw = base64_decode($envelope, true);
		if ($raw === false) {
			throw new DecryptionException(message:'Invalid base64 envelope');
		}

		$minLength = 4 + self::AES_SALT_LENGTH + self::AES_IV_LENGTH + self::AES_TAG_LENGTH;
		if (strlen($raw) < $minLength) {
			throw new DecryptionException(message:'Envelope too short');
		}

		$version = unpack('N', substr($raw, 0, 4))[1];
		if ($version !== self::ENVELOPE_VERSION) {
			throw new DecryptionException(message:"Unsupported envelope version: {$version}");
		}

		return $raw;
	}//end openedEnvelope()

	/**
	 * AES-256-GCM decryption of a raw envelope's ciphertext with its IV and tag.
	 *
	 * @param string $raw The raw envelope
	 * @param string $key Raw 32-byte AES key
	 *
	 * @return string|false The plaintext, or false when the tag does not match
	 */
	private function gcmOpen(string $raw, string $key): string|false {
		$offset = 4 + self::AES_SALT_LENGTH;
		$ivector = substr($raw, $offset, self::AES_IV_LENGTH);
		$offset += self::AES_IV_LENGTH;

		$ciphertext = substr($raw, $offset, -self::AES_TAG_LENGTH);
		$tag = substr($raw, -self::AES_TAG_LENGTH);

		return openssl_decrypt(
			data: $ciphertext,
			cipher_algo: 'aes-256-gcm',
			passphrase: $key,
			options: OPENSSL_RAW_DATA,
			iv: $ivector,
			tag: $tag
		);
	}//end gcmOpen()

	/**
	 * Derive a 256-bit AES key from a password using PBKDF2-SHA256.
	 *
	 * @param string $password The password
	 * @param string $salt 16-byte salt
	 *
	 * @return string Raw 32-byte key
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-3
	 */
	public function deriveKey(string $password, string $salt): string {
		return (new CryptoPrimitives())->pbkdf2Sha256(password: $password, salt: $salt);
	}//end deriveKey()
}//end class
