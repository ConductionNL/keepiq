<?php

/**
 * Keepiq Backup Archive Cipher
 *
 * Optional encryption of a backup archive to an administrator-held public key
 * (admin-scheduled-vault-backups D2). The archive is streamed through
 * AES-256-GCM in 1 MiB segments, each with its own random nonce and tag,
 * under a random content key; the content key is wrapped with RSA-OAEP
 * (SHA-256, MGF1-SHA-256) under the recipient public key. The private key
 * never touches the server; verify and restore take it from a file.
 *
 * File layout: the magic line, a 4-byte big-endian header length, a JSON
 * header (format, wrapped key, segment size), then segments of
 * [4-byte length][12-byte nonce][ciphertext][16-byte tag]. Each segment's
 * additional data is its 8-byte index plus a final flag, so segments cannot
 * be reordered, dropped or cut off without the tag failing.
 *
 * @category Backup
 * @package  OCA\Keepiq\Backup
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

namespace OCA\Keepiq\Backup;

use InvalidArgumentException;
use phpseclib4\Crypt\PublicKeyLoader;
use phpseclib4\Crypt\RSA;
use RuntimeException;
use Throwable;

/**
 * Encrypts and decrypts backup archives.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) phpseclib's key loader is static by design.
 */
class ArchiveCipher {
	/**
	 * The first bytes of an encrypted archive.
	 */
	public const MAGIC = "KEEPIQ-BACKUP-ENC-1\n";

	/**
	 * Plaintext bytes per segment.
	 */
	private const SEGMENT = 1048576;

	/**
	 * Whether a file is an encrypted archive.
	 *
	 * @param string $path The file
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/vault-backups/spec.md#requirement-archives-can-be-encrypted-to-an-administrator-held-key
	 */
	public function isEncrypted(string $path): bool {
		$handle = fopen($path, 'rb');
		if ($handle === false) {
			return false;
		}

		$head = (string)fread($handle, strlen(self::MAGIC));
		fclose($handle);

		return $head === self::MAGIC;
	}//end isEncrypted()

	/**
	 * Whether a PEM is a usable RSA public key or certificate.
	 *
	 * @param string $pem The PEM
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/vault-backups/spec.md#requirement-administrator-schedules-vault-backups
	 */
	public function isValidPublicKey(string $pem): bool {
		try {
			$this->publicKey(pem: $pem);
			return true;
		} catch (Throwable) {
			return false;
		}
	}//end isValidPublicKey()

	/**
	 * Encrypt a plaintext archive file to a public key.
	 *
	 * @param array{plainPath:string,outPath:string} $paths The plaintext archive and where to write the encrypted one
	 * @param string $publicPem The recipient public key or certificate
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the key is unusable
	 * @throws RuntimeException When a file cannot be read or written
	 *
	 * @spec openspec/specs/vault-backups/spec.md#requirement-archives-can-be-encrypted-to-an-administrator-held-key
	 */
	public function encryptFile(array $paths, string $publicPem): void {
		$contentKey = random_bytes(32);
		$header = $this->encryptionHeader(contentKey: $contentKey, publicPem: $publicPem);

		$source = $this->open(path: $paths['plainPath'], mode: 'rb');
		$sink = $this->open(path: $paths['outPath'], mode: 'wb');
		fwrite($sink, self::MAGIC . pack('N', strlen($header)) . $header);
		$this->encryptSegments(streams: ['source' => $source, 'sink' => $sink], contentKey: $contentKey);

		fclose($source);
		fclose($sink);
	}//end encryptFile()

	/**
	 * Write every segment of the source to the sink, the last one marked final.
	 *
	 * @param array{source:resource,sink:resource} $streams The open plaintext and encrypted files
	 * @param string $contentKey The 32-byte content key
	 *
	 * @return void
	 */
	private function encryptSegments(array $streams, string $contentKey): void {
		$index = 0;
		$chunk = (string)fread($streams['source'], self::SEGMENT);
		do {
			$next = (string)fread($streams['source'], self::SEGMENT);
			$final = ($next === '');
			fwrite($streams['sink'], $this->encryptSegment(chunk: $chunk, seal: ['contentKey' => $contentKey, 'index' => $index, 'final' => $final]));
			$chunk = $next;
			$index++;
		} while ($final === false);
	}//end encryptSegments()

	/**
	 * Build the archive header that carries the wrapped content key.
	 *
	 * @param string $contentKey The 32-byte content key
	 * @param string $publicPem The recipient public key or certificate
	 *
	 * @return string The JSON header
	 *
	 * @throws InvalidArgumentException When the key is unusable
	 */
	private function encryptionHeader(string $contentKey, string $publicPem): string {
		$wrapped = $this->publicKey(pem: $publicPem)->encrypt($contentKey);
		return (string)json_encode(
			[
				'format' => 'keepiq-vault-backup-enc-v1',
				'cipher' => 'AES-256-GCM',
				'keyWrap' => 'RSA-OAEP-SHA256',
				'segmentSize' => self::SEGMENT,
				'wrappedKey' => base64_encode((string)$wrapped),
			]
		);
	}//end encryptionHeader()

	/**
	 * Encrypt one segment into its length, nonce, cipher text and tag.
	 *
	 * @param string $chunk The plaintext segment
	 * @param array{contentKey: string, index: int, final: bool} $seal The 32-byte content key, the segment position and
	 *                                                                 whether this is the last segment
	 *
	 * @return string The framed encrypted segment
	 *
	 * @throws RuntimeException When encryption fails
	 */
	private function encryptSegment(string $chunk, array $seal): string {
		$nonce = random_bytes(12);
		$tag = '';
		$aad = $this->aad(index: $seal['index'], final: $seal['final']);
		$cipher = openssl_encrypt($chunk, 'aes-256-gcm', $seal['contentKey'], OPENSSL_RAW_DATA, $nonce, $tag, $aad);
		if ($cipher === false) {
			throw new RuntimeException('Archive encryption failed');
		}

		return pack('N', strlen($cipher)) . $nonce . $cipher . $tag;
	}//end encryptSegment()

	/**
	 * Decrypt an encrypted archive with the private key.
	 *
	 * @param array{encPath:string,outPath:string} $paths The encrypted archive and where to write the plaintext one
	 * @param string $privatePem The recipient private key
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the key is wrong or the archive was changed
	 *
	 * @spec openspec/specs/vault-backups/spec.md#requirement-archives-can-be-encrypted-to-an-administrator-held-key
	 */
	public function decryptFile(array $paths, string $privatePem): void {
		$source = $this->open(path: $paths['encPath'], mode: 'rb');
		try {
			if ((string)fread($source, strlen(self::MAGIC)) !== self::MAGIC) {
				throw new InvalidArgumentException('Not an encrypted Keepiq backup');
			}

			$header = json_decode((string)fread($source, (int)(unpack('N', (string)fread($source, 4))[1] ?? 0)), true);
			$contentKey = $this->unwrapKey(header: (array)$header, privatePem: $privatePem);
			$this->decryptSegments(source: $source, target: ['outPath' => $paths['outPath'], 'contentKey' => $contentKey]);
		} finally {
			fclose($source);
		}
	}//end decryptFile()

	/**
	 * Unwrap the content key with the administrator's private key.
	 *
	 * @param array<string,mixed> $header The archive header
	 * @param string $privatePem The private key
	 *
	 * @return string The 32-byte content key
	 *
	 * @throws InvalidArgumentException When the key does not open the archive
	 */
	private function unwrapKey(array $header, string $privatePem): string {
		$contentKey = $this->decryptWrappedKey(header: $header, privatePem: $privatePem);
		if (is_string($contentKey) === false || strlen($contentKey) !== 32) {
			throw new InvalidArgumentException('The key does not open this backup');
		}

		return $contentKey;
	}//end unwrapKey()

	/**
	 * Decrypt the wrapped content key, or null when the key or the header
	 * cannot be used. The caller checks the type and length.
	 *
	 * @param array<string,mixed> $header The archive header
	 * @param string $privatePem The private key
	 *
	 * @return mixed The decrypted key, of any length, or null
	 */
	private function decryptWrappedKey(array $header, string $privatePem): mixed {
		try {
			$private = PublicKeyLoader::load($privatePem);
			$wrapped = base64_decode((string)($header['wrappedKey'] ?? ''), true);
			if (($private instanceof RSA\PrivateKey) === false || $wrapped === false) {
				return null;
			}

			$contentKey = $private->withPadding(RSA::ENCRYPTION_OAEP)->withHash('sha256')->withMGFHash('sha256')
				->decrypt($wrapped);
		} catch (Throwable) {
			return null;
		}

		return $contentKey;
	}//end decryptWrappedKey()

	/**
	 * Decrypt every segment into the output file, refusing any change,
	 * reorder or cut.
	 *
	 * @param resource $source The archive, positioned after the header
	 * @param array{outPath:string,contentKey:string} $target Where to write the plaintext, and the content key
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a segment fails or the last one is missing
	 */
	private function decryptSegments($source, array $target): void {
		$sink = $this->open(path: $target['outPath'], mode: 'wb');
		try {
			$sawFinal = $this->writeSegments(streams: ['source' => $source, 'sink' => $sink], contentKey: $target['contentKey']);
		} finally {
			fclose($sink);
		}

		if ($sawFinal === false) {
			throw new InvalidArgumentException('The backup was changed or cut off');
		}
	}//end decryptSegments()

	/**
	 * Decrypt each segment and write it to the sink.
	 *
	 * @param array{source:resource,sink:resource} $streams The open encrypted and plaintext files
	 * @param string $contentKey The content key
	 *
	 * @return bool Whether the last segment read was marked final
	 */
	private function writeSegments(array $streams, string $contentKey): bool {
		$index = 0;
		$sawFinal = false;
		while (($lengthBytes = (string)fread($streams['source'], 4)) !== '') {
			$segment = $this->decryptSegment(
				source: $streams['source'],
				segment: ['lengthBytes' => $lengthBytes, 'contentKey' => $contentKey, 'index' => $index]
			);
			fwrite($streams['sink'], $segment['plain']);
			$sawFinal = $segment['final'];
			$index++;
		}

		return $sawFinal;
	}//end writeSegments()

	/**
	 * Read and authenticate one segment.
	 *
	 * @param resource $source                                               The archive, positioned after the segment length
	 * @param array{lengthBytes: string, contentKey: string, index: int} $segment The four length bytes already read, the
	 *                                                                       content key and the segment index
	 *
	 * @return array{plain: string, final: bool} The plaintext and whether it was the last segment
	 *
	 * @throws InvalidArgumentException When the segment does not authenticate
	 */
	private function decryptSegment($source, array $segment): array {
		$parts = $this->readSegmentParts(source: $source, lengthBytes: $segment['lengthBytes']);
		$final = $this->atEnd(handle: $source);
		$aad = $this->aad(index: $segment['index'], final: $final);
		$plain = openssl_decrypt($parts['cipher'], 'aes-256-gcm', $segment['contentKey'], OPENSSL_RAW_DATA, $parts['nonce'], $parts['tag'], $aad);
		if ($plain === false) {
			throw new InvalidArgumentException('The backup was changed or cut off');
		}

		return ['plain' => $plain, 'final' => $final];
	}//end decryptSegment()

	/**
	 * Read the nonce, ciphertext and tag of one segment.
	 *
	 * @param resource $source The archive, positioned after the segment length
	 * @param string $lengthBytes The four length bytes already read
	 *
	 * @return array{nonce: string, cipher: string, tag: string}
	 */
	private function readSegmentParts($source, string $lengthBytes): array {
		$length = (int)(unpack('N', $lengthBytes)[1] ?? 0);
		$nonce = (string)fread($source, 12);
		$cipher = '';
		if ($length > 0) {
			$cipher = (string)fread($source, $length);
		}

		return ['nonce' => $nonce, 'cipher' => $cipher, 'tag' => (string)fread($source, 16)];
	}//end readSegmentParts()

	/**
	 * The additional data that binds a segment to its place.
	 *
	 * @param int $index The segment index
	 * @param bool $final Whether it is the last segment
	 *
	 * @return string
	 */
	private function aad(int $index, bool $final): string {
		$flag = "\x00";
		if ($final === true) {
			$flag = "\x01";
		}

		return pack('J', $index) . $flag;
	}//end aad()

	/**
	 * Whether a stream has no more bytes, without consuming any.
	 *
	 * @param resource $handle The stream
	 *
	 * @return bool
	 */
	private function atEnd($handle): bool {
		$position = ftell($handle);
		$probe = fread($handle, 1);
		if ($probe === false || $probe === '') {
			return true;
		}

		fseek($handle, (int)$position);

		return false;
	}//end atEnd()

	/**
	 * Load a public key from a PEM key or certificate, OAEP-SHA256 ready.
	 *
	 * @param string $pem The PEM
	 *
	 * @return RSA\PublicKey
	 *
	 * @throws InvalidArgumentException When it is not an RSA public key
	 */
	private function publicKey(string $pem): RSA\PublicKey {
		$resource = openssl_pkey_get_public($pem);
		if ($resource === false) {
			throw new InvalidArgumentException('Not a public key or certificate');
		}

		$details = openssl_pkey_get_details($resource);
		$key = PublicKeyLoader::load((string)($details['key'] ?? ''));
		if (($key instanceof RSA\PublicKey) === false) {
			throw new InvalidArgumentException('Only RSA keys are supported');
		}

		return $key->withPadding(RSA::ENCRYPTION_OAEP)->withHash('sha256')->withMGFHash('sha256');
	}//end publicKey()

	/**
	 * Open a file or fail loudly.
	 *
	 * @param string $path The file
	 * @param string $mode The fopen mode
	 *
	 * @return resource
	 *
	 * @throws RuntimeException When it cannot be opened
	 */
	private function open(string $path, string $mode) {
		$handle = fopen($path, $mode);
		if ($handle === false) {
			throw new RuntimeException('Cannot open ' . $path);
		}

		return $handle;
	}//end open()
}//end class
