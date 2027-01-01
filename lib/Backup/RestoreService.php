<?php

/**
 * Keepiq Restore Service
 *
 * Restores a vault backup (admin-scheduled-vault-backups D4 and D5). A
 * restore switches Nextcloud maintenance mode on for itself and always off
 * again, refuses when it is already on, decrypts with the administrator's
 * key file when the archive is encrypted, verifies every checksum, refuses
 * an archive from a different schema, and refuses an archive older than the
 * newest audit entry unless forced or a dry run. It then replaces every Keepiq table in
 * one database transaction and only after that the attachment blobs. A
 * restore that brings back share rows sets the share quarantine scan pending
 * before it writes them and runs it while maintenance mode is still on.
 *
 * A restore gives back ciphertext as it was: every user unlocks with the
 * master password valid at backup time. Nothing here asks for, derives or
 * stores a master password or a user private key.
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

use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Kernel\Contracts\AuditServiceInterface;
use OCA\Keepiq\Kernel\Contracts\ShareQuarantineScannerInterface;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use Throwable;

/**
 * Plans, checks and runs a restore.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) A restore joins the archive,
 *   database, blob, crypto, user, audit and share-quarantine sides by nature.
 */
class RestoreService {
	/**
	 * Why a restore refuses to start while maintenance mode is on.
	 */
	public const MAINTENANCE_ALREADY_ON = 'Maintenance mode is already on. The restore switches it on and off by itself, '
		. 'and switching it off at the end would cut short maintenance someone else started. '
		. 'Run occ maintenance:mode --off when that work is done, then restore again.';

	/**
	 * Constructor.
	 *
	 * @param ArchiveReader $reader Verifies and reads the archive
	 * @param ArchiveCipher $cipher Decrypts an encrypted archive
	 * @param TableStore $tables Counts and replaces table rows
	 * @param SchemaFingerprint $fingerprint The installed schema
	 * @param ArchiveStore $store Blob storage and scratch files
	 * @param IConfig $config Maintenance mode
	 * @param IUserManager $userManager Owners that no longer exist
	 * @param ICrypto $crypto The instance secret probe
	 * @param AuditServiceInterface $audit The audit trail
	 * @param ShareQuarantineScannerInterface $quarantineScan Reopens and runs the share quarantine scan
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) Constructor DI list, one per side the class note names.
	 */
	public function __construct(
		private ArchiveReader $reader,
		private ArchiveCipher $cipher,
		private TableStore $tables,
		private SchemaFingerprint $fingerprint,
		private ArchiveStore $store,
		private IConfig $config,
		private IUserManager $userManager,
		private ICrypto $crypto,
		private AuditServiceInterface $audit,
		private ShareQuarantineScannerInterface $quarantineScan,
	) {
	}//end __construct()

	/**
	 * Open an archive: decrypt when needed, then verify every checksum.
	 *
	 * @param string $localPath The archive file
	 * @param string|null $keyFile The private key file for an encrypted archive
	 *
	 * @return array{zip:string,manifest:array<string,mixed>}
	 *
	 * @throws InvalidArgumentException When it is encrypted without a key, the key is wrong, or a check fails
	 *
	 * @spec openspec/specs/vault-backups/spec.md#requirement-archives-are-verified-and-restored-from-the-command-line
	 */
	public function open(string $localPath, ?string $keyFile): array {
		$zip = $localPath;
		if ($this->cipher->isEncrypted(path: $localPath) === true) {
			$privatePem = $this->readKeyFile(keyFile: $keyFile);
			$zip = $this->store->tempFile(suffix: '.zip');
			$this->cipher->decryptFile(paths: ['encPath' => $localPath, 'outPath' => $zip], privatePem: $privatePem);
		}

		return ['zip' => $zip, 'manifest' => $this->reader->verify(zipPath: $zip)];
	}//end open()

	/**
	 * The private key an encrypted archive needs, read from the key file.
	 *
	 * @param string|null $keyFile The private key file
	 *
	 * @return string The key file's contents
	 *
	 * @throws InvalidArgumentException When no key file is given or it cannot be read
	 */
	private function readKeyFile(?string $keyFile): string {
		if ($keyFile === null || $keyFile === '') {
			throw new InvalidArgumentException('The archive is encrypted. Pass the private key with --key-file.');
		}

		if (is_readable($keyFile) === false) {
			throw new InvalidArgumentException('Cannot read the key file ' . $keyFile);
		}

		return (string)file_get_contents($keyFile);
	}//end readKeyFile()

	/**
	 * The checks a restore must pass, as refusal messages; empty means go.
	 *
	 * @param array<string,mixed> $manifest The verified manifest
	 * @param bool $force Whether the administrator forces an older archive
	 *
	 * @return string[]
	 *
	 * @spec openspec/specs/vault-backups/spec.md#requirement-archives-are-verified-and-restored-from-the-command-line
	 */
	public function refusals(array $manifest, bool $force): array {
		$refusals = [];
		if ($this->maintenanceIsOn() === true) {
			$refusals[] = self::MAINTENANCE_ALREADY_ON;
		}

		if (($manifest['schemaFingerprint'] ?? '') !== $this->fingerprint->current()) {
			$refusals[] = 'The archive was written by a different Keepiq schema. Restore it on the same Keepiq version.';
		}

		if ($force === false && $this->isOlderThanNewestAuditEntry(manifest: $manifest) === true) {
			$refusals[] = 'The archive is older than the newest audit entry. Pass --force to roll back on purpose.';
		}

		return $refusals;
	}//end refusals()

	/**
	 * Whether the archive was written before the newest audit entry, so a
	 * restore would roll back later changes.
	 *
	 * @param array<string,mixed> $manifest The verified manifest
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/vault-backups/spec.md#requirement-archives-are-verified-and-restored-from-the-command-line
	 */
	public function isOlderThanNewestAuditEntry(array $manifest): bool {
		$newest = $this->tables->newestAuditEntry();
		$createdAt = (string)($manifest['createdAt'] ?? '');
		if ($newest === null || $createdAt === '') {
			return false;
		}

		return new DateTime($createdAt) < new DateTime($newest);
	}//end isOlderThanNewestAuditEntry()

	/**
	 * Per table: rows now, and rows in the archive.
	 *
	 * @param array<string,mixed> $manifest The verified manifest
	 *
	 * @return array<string,array{current:int,archive:int}>
	 *
	 * @spec openspec/specs/vault-backups/spec.md#requirement-archives-are-verified-and-restored-from-the-command-line
	 */
	public function compare(array $manifest): array {
		$counts = [];
		foreach (BackupTableRegistry::TABLES as $table) {
			$counts[$table] = [
				'current' => $this->tables->count(table: $table),
				'archive' => (int)($manifest['files']['tables/' . $table . '.jsonl']['rows'] ?? 0),
			];
		}

		return $counts;
	}//end compare()

	/**
	 * What the administrator must know before confirming (design D5).
	 *
	 * @param array{zip:string,manifest:array<string,mixed>} $opened The verified archive and its manifest
	 *
	 * @return string[]
	 *
	 * @spec openspec/specs/vault-backups/spec.md#requirement-a-restore-returns-ciphertext-that-still-needs-each-users-key
	 */
	public function warnings(array $opened): array {
		$zip      = $opened['zip'];
		$manifest = $opened['manifest'];
		$warnings = [
			'Every change made after ' . ($manifest['createdAt'] ?? 'the backup') . ' is lost, including key rotations.',
			'Every user unlocks with the master password that was valid when the backup ran.',
		];

		return array_merge($warnings, $this->archiveWarnings(zip: $zip));
	}//end warnings()

	/**
	 * The warnings that depend on what the archive holds: the CA secret and the owners.
	 *
	 * @param string $zip The verified archive
	 *
	 * @return string[]
	 */
	private function archiveWarnings(string $zip): array {
		$warnings = [];
		if ($this->instanceSecretOpensCaKeys(zip: $zip) === false) {
			$warnings[] = 'The CA keys in this archive cannot be read with this instance\'s secret. '
				. 'Restore on the instance that wrote it, or with the same secret in config.php.';
		}

		$missing = $this->missingOwners(zip: $zip);
		if ($missing !== []) {
			$warnings[] = 'These owners no longer exist in Nextcloud; their rows are restored anyway: '
				. implode(', ', $missing);
		}

		return $warnings;
	}//end archiveWarnings()

	/**
	 * Switch maintenance mode on, replace every Keepiq table, then the
	 * attachment blobs, audit, and always switch maintenance mode off again.
	 *
	 * Nextcloud loads no app commands while maintenance mode is on, so the
	 * restore command cannot ask the administrator to switch it on first.
	 *
	 * @param array{zip:string,manifest:array<string,mixed>} $opened The verified archive and its manifest
	 * @param string $archiveName The name for the audit entry
	 *
	 * @return array{rows:int,blobs:int}
	 *
	 * @throws InvalidArgumentException When maintenance mode is already on
	 *
	 * @spec openspec/specs/vault-backups/spec.md#requirement-archives-are-verified-and-restored-from-the-command-line
	 */
	public function restore(array $opened, string $archiveName): array {
		if ($this->maintenanceIsOn() === true) {
			throw new InvalidArgumentException(self::MAINTENANCE_ALREADY_ON);
		}

		$this->config->setSystemValue('maintenance', true);
		try {
			return $this->replace(opened: $opened, archiveName: $archiveName);
		} finally {
			$this->config->setSystemValue('maintenance', false);
		}
	}//end restore()

	/**
	 * Whether Nextcloud maintenance mode is on.
	 *
	 * @return bool
	 */
	private function maintenanceIsOn(): bool {
		return (bool)$this->config->getSystemValue('maintenance', false) === true;
	}//end maintenanceIsOn()

	/**
	 * Replace every Keepiq table, then the attachment blobs, and audit.
	 *
	 * @param array{zip:string,manifest:array<string,mixed>} $opened The verified archive and its manifest
	 * @param string $archiveName The name for the audit entry
	 *
	 * @return array{rows:int,blobs:int}
	 */
	private function replace(array $opened, string $archiveName): array {
		$zip      = $opened['zip'];
		$restores = $this->restoresShareRows(manifest: $opened['manifest']);
		// An archive written while the share quarantine scan was pending can
		// hold planted rows without the marker, so the scan runs again. It is
		// reopened before the write, so no restored row is live while the scan
		// counts as done.
		if ($restores === true) {
			$this->quarantineScan->reopen();
		}

		$written = $this->tables->replaceAll(
			rowsFor: fn (string $table): iterable => $this->reader->rows(zipPath: $zip, table: $table)
		);

		// Scanned right after the write, before a blob failure can end the
		// restore and while maintenance mode is on, so no restored planted row
		// is live in between. The scanner never throws: a failed pass stays
		// pending for its background job.
		if ($restores === true) {
			$this->quarantineScan->run();
		}

		return $this->finishRestore(opened: $opened, done: ['archiveName' => $archiveName, 'written' => $written]);
	}//end replace()

	/**
	 * Restore the attachment blobs and record the restore in the audit log.
	 *
	 * @param array{zip:string,manifest:array<string,mixed>} $opened The verified archive and its manifest
	 * @param array{archiveName:string,written:array<string,int>} $done The name for the audit entry and the rows written per table
	 *
	 * @return array{rows:int,blobs:int}
	 */
	private function finishRestore(array $opened, array $done): array {
		$written = $done['written'];
		$blobs   = $this->replaceBlobs(zip: $opened['zip']);
		$rows    = array_sum($written);
		$this->auditRestore(
			archiveName: $done['archiveName'],
			details: [
				'createdAt' => (string)($opened['manifest']['createdAt'] ?? ''),
				'tables'    => count($written),
				'rows'      => $rows,
				'blobs'     => $blobs,
			]
		);

		return ['rows' => $rows, 'blobs' => $blobs];
	}//end finishRestore()

	/**
	 * Whether the archive carries share rows, which makes the quarantine scan run again.
	 *
	 * @param array<string,mixed> $manifest The archive manifest
	 *
	 * @return bool
	 */
	private function restoresShareRows(array $manifest): bool {
		return (int)($manifest['files']['tables/share_targets.jsonl']['rows'] ?? 0) > 0;
	}//end restoresShareRows()

	/**
	 * Record the restore in the audit log.
	 *
	 * @param string                                                $archiveName The archive name
	 * @param array{createdAt:string,tables:int,rows:int,blobs:int} $details     When the archive was written and what was restored
	 *
	 * @return void
	 */
	private function auditRestore(string $archiveName, array $details): void {
		$this->audit->record(
			(new AuditEventFactory())->forSystem(
				eventType: AuditEventTypes::BACKUP_RESTORED,
				objectType: 'backup',
				objectId: $archiveName,
				objectName: $archiveName,
				metadata: (['archive' => $archiveName] + $details),
			)
		);
	}//end auditRestore()

	/**
	 * Replace the stored blobs with the ones in the archive.
	 *
	 * @param string $zip The archive
	 *
	 * @return int The number of blobs restored
	 */
	private function replaceBlobs(string $zip): int {
		$folder = $this->store->blobs();
		foreach ($folder->getDirectoryListing() as $file) {
			$file->delete();
		}

		$blobs = 0;
		foreach ($this->reader->blobs(zipPath: $zip) as $name => $content) {
			$folder->newFile((string)$name)->putContent($content);
			$blobs++;
		}

		return $blobs;
	}//end replaceBlobs()

	/**
	 * Whether this instance's secret opens the first CA key in the archive.
	 *
	 * @param string $zip The archive
	 *
	 * @return bool True when it opens, or when there is no CA key to try
	 */
	private function instanceSecretOpensCaKeys(string $zip): bool {
		foreach ($this->reader->rows(zipPath: $zip, table: 'ca_certs') as $row) {
			$encrypted = (string)($row['private_key'] ?? '');
			if ($encrypted === '') {
				continue;
			}

			try {
				$this->crypto->decrypt($encrypted);
				return true;
			} catch (Throwable) {
				return false;
			}
		}

		return true;
	}//end instanceSecretOpensCaKeys()

	/**
	 * User owners in the archive that Nextcloud no longer knows.
	 *
	 * @param string $zip The archive
	 *
	 * @return string[]
	 */
	private function missingOwners(string $zip): array {
		$missing = [];
		foreach ($this->archiveUserOwners(zip: $zip) as $owner) {
			if ($this->userManager->userExists((string)$owner) === false) {
				$missing[] = (string)$owner;
			}
		}

		sort($missing);

		return $missing;
	}//end missingOwners()

	/**
	 * The distinct user owners of the secrets and suites in the archive.
	 *
	 * @param string $zip The archive
	 *
	 * @return array<int|string> The owner ids, each once
	 */
	private function archiveUserOwners(string $zip): array {
		$owners = [];
		foreach (['secrets', 'enc_suites'] as $table) {
			foreach ($this->reader->rows(zipPath: $zip, table: $table) as $row) {
				if (($row['owner_type'] ?? '') === 'user') {
					$owners[(string)$row['owner_id']] = true;
				}
			}
		}

		return array_keys($owners);
	}//end archiveUserOwners()
}//end class
