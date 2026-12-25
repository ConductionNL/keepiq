<?php

/**
 * Keepiq Backup Archive Reader
 *
 * Verifies a plaintext backup archive before anything trusts it: the
 * manifest names the expected format, every Keepiq table is present, and
 * every file matches its recorded SHA-256 (admin-scheduled-vault-backups D4).
 * Then it streams rows and blobs back for a restore.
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
use ZipArchive;

/**
 * Reads and verifies backup archives.
 */
class ArchiveReader {
	/**
	 * Verify an archive and return its manifest.
	 *
	 * @param string $zipPath The plaintext zip
	 *
	 * @return array<string,mixed> The manifest
	 *
	 * @throws InvalidArgumentException When the archive is not a complete, unchanged backup
	 *
	 * @spec openspec/specs/vault-backups/spec.md#requirement-archives-are-verified-and-restored-from-the-command-line
	 */
	public function verify(string $zipPath): array {
		$zip = $this->open(zipPath: $zipPath);
		try {
			$manifest = $this->manifestOf(zip: $zip);
			$files    = (array)($manifest['files'] ?? []);
			$this->assertEveryTablePresent(files: $files);
			$this->assertChecksums(zip: $zip, files: $files);
		} finally {
			$zip->close();
		}

		return $manifest;
	}//end verify()

	/**
	 * The archive's manifest, refused when it is missing or of another format.
	 *
	 * @param ZipArchive $zip The open archive
	 *
	 * @return array<string,mixed> The manifest
	 *
	 * @throws InvalidArgumentException When the archive has no valid manifest
	 */
	private function manifestOf(ZipArchive $zip): array {
		$manifest = json_decode((string)$zip->getFromName('manifest.json'), true);
		if (is_array($manifest) === false || ($manifest['format'] ?? '') !== ArchiveWriter::FORMAT) {
			throw new InvalidArgumentException('Not a Keepiq vault backup (no valid manifest)');
		}

		return $manifest;
	}//end manifestOf()

	/**
	 * Refuse a manifest that lists no data file for one of the backed-up tables.
	 *
	 * @param array<array-key,mixed> $files The manifest's files, by name
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a table has no data file
	 */
	private function assertEveryTablePresent(array $files): void {
		foreach (BackupTableRegistry::TABLES as $table) {
			if (isset($files['tables/' . $table . '.jsonl']) === false) {
				throw new InvalidArgumentException('The backup has no data for table ' . $table);
			}
		}
	}//end assertEveryTablePresent()

	/**
	 * Refuse an archive in which a listed file is missing or differs from its recorded checksum.
	 *
	 * @param ZipArchive             $zip   The open archive
	 * @param array<array-key,mixed> $files The manifest's files, by name
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a file is missing or changed
	 */
	private function assertChecksums(ZipArchive $zip, array $files): void {
		foreach ($files as $name => $meta) {
			$content = $zip->getFromName((string)$name);
			if ($content === false || hash('sha256', $content) !== ($meta['sha256'] ?? '')) {
				throw new InvalidArgumentException('Checksum mismatch in ' . $name);
			}
		}
	}//end assertChecksums()

	/**
	 * The stored rows of one table.
	 *
	 * @param string $zipPath The verified zip
	 * @param string $table The unprefixed table
	 *
	 * @return iterable<int,array<string,mixed>>
	 *
	 * @spec openspec/specs/vault-backups/spec.md#requirement-archives-are-verified-and-restored-from-the-command-line
	 */
	public function rows(string $zipPath, string $table): iterable {
		$zip = $this->open(zipPath: $zipPath);
		$stream = $zip->getStream('tables/' . $table . '.jsonl');
		if ($stream === false) {
			$zip->close();
			return;
		}

		while (($line = fgets($stream)) !== false) {
			$line = trim($line);
			if ($line !== '') {
				yield (array)json_decode($line, true);
			}
		}

		fclose($stream);
		$zip->close();
	}//end rows()

	/**
	 * The attachment blobs, by blob ref.
	 *
	 * @param string $zipPath The verified zip
	 *
	 * @return iterable<string,string>
	 *
	 * @spec openspec/specs/vault-backups/spec.md#requirement-archives-are-verified-and-restored-from-the-command-line
	 */
	public function blobs(string $zipPath): iterable {
		$zip = $this->open(zipPath: $zipPath);
		for ($index = 0; $index < $zip->numFiles; $index++) {
			$name = (string)$zip->getNameIndex($index);
			if (str_starts_with($name, 'blobs/') === true) {
				yield substr($name, 6) => (string)$zip->getFromIndex($index);
			}
		}

		$zip->close();
	}//end blobs()

	/**
	 * Open a zip or say it is not one.
	 *
	 * @param string $zipPath The zip
	 *
	 * @return ZipArchive
	 *
	 * @throws InvalidArgumentException When it is not a readable zip
	 */
	private function open(string $zipPath): ZipArchive {
		$zip = new ZipArchive();
		if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
			throw new InvalidArgumentException('Not a readable backup archive');
		}

		return $zip;
	}//end open()
}//end class
