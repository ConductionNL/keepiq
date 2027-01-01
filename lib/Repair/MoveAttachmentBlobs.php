<?php

/**
 * Moves attachment blobs from the `doriath` AppData namespace to `keepiq`.
 *
 * `IAppDataFactory::get($namespace)` resolves to `appdata_<instanceid>/<namespace>/`,
 * so the namespace string is a STORAGE LOCATION, not a label. Every attachment
 * ever uploaded lives at `appdata_<instanceid>/doriath/attachments/<blob_ref>`,
 * addressed by the `blob_ref` column in `keepiq_attachments`.
 *
 * REPOINTING AttachmentService WITHOUT THIS STEP LOSES EVERY ATTACHMENT, AND
 * LOSES IT SILENTLY. The app would open an empty `appdata_<instanceid>/keepiq/`
 * folder: uploads would keep working, every existing download would 404, and
 * nothing would log an error — the rows still exist and still name a file, just
 * one nothing looks for any more. The bytes are AES-GCM ciphertext whose file
 * key is RSA-wrapped per recipient, so an orphaned blob cannot be regenerated
 * from anything the server holds.
 *
 * IT MOVES THROUGH THE STORAGE API, NOT THE FILESYSTEM. A `mv` on disk would
 * leave `oc_filecache` pointing at the old path, which is the same silent-404
 * this step exists to prevent, one layer down. Going through ISimpleFolder
 * keeps the cache consistent.
 *
 * IT VERIFIES BEFORE IT DELETES. The source is removed only after the target
 * exists and reports the same byte count, because the alternative to a correct
 * copy here is unrecoverable data loss, not an inconvenience.
 *
 * IT NEVER OVERWRITES. Where the target already holds that name, equal sizes
 * mean this step has already run and the source is redundant, so it goes.
 * Different sizes mean two distinct blobs share a ref: both are left in place
 * and reported, because choosing between two ciphertexts is a decision about
 * data, not a rename.
 *
 * IT CANNOT MAKE AN ATTACHMENT UNREADABLE. Every failure path here leaves the
 * source where it is, and AttachmentService reads the old namespace as a
 * fallback, so a blob this step declines to move stays reachable. Preserving
 * bytes that nothing looks for would protect the data and still lose the
 * attachment; the fallback is what makes a non-fatal migration honest.
 *
 * IT NEVER THROWS. It runs as a pre-migration step, where an escaping
 * exception aborts the upgrade.
 *
 * IT LEAVES THE EMPTY NAMESPACE DIRECTORY BEHIND. `ISimpleRoot` exposes no
 * delete(), so `appdata_<instanceid>/doriath/` itself cannot be removed
 * through the public API, and removing it on the filesystem would strand its
 * `oc_filecache` row — the same staleness this step routes around. An empty
 * directory and one cache row are harmless; the step reports them so nobody
 * has to wonder whether the move half-finished.
 *
 * @spec openspec/specs/encrypted-attachments/spec.md#requirement-blob-addressing-survives-relocation
 *
 * @category  Repair
 * @package   OCA\Keepiq\Repair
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

namespace OCA\Keepiq\Repair;

use OCA\Keepiq\Kernel\AppIdentity;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Throwable;

/**
 * Relocates attachment blobs to the keepiq AppData namespace.
 *
 * @spec openspec/specs/encrypted-attachments/spec.md#requirement-blob-addressing-survives-relocation
 */
class MoveAttachmentBlobs implements IRepairStep {

	/**
	 * The AppData namespace blobs are moving away from.
	 *
	 * @var string
	 */
	private const OLD_NAMESPACE = 'doriath';

	/**
	 * The folder holding the blobs inside either namespace.
	 *
	 * Mirrors AttachmentService::BLOB_FOLDER.
	 *
	 * @var string
	 */
	private const BLOB_FOLDER = 'attachments';

	/**
	 * Constructor.
	 *
	 * @param IAppDataFactory $appDataFactory Resolves an AppData namespace.
	 */
	public function __construct(
		private readonly IAppDataFactory $appDataFactory,
	) {
	}//end __construct()

	/**
	 * Human-readable step name.
	 *
	 * @spec openspec/specs/encrypted-attachments/spec.md#requirement-blob-addressing-survives-relocation
	 *
	 * @return string The name.
	 */
	public function getName(): string {
		return 'Keepiq: move attachment blobs to the keepiq AppData namespace';
	}//end getName()

	/**
	 * Move every blob this install still holds under the old namespace.
	 *
	 * @param IOutput $output Repair output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/encrypted-attachments/spec.md#requirement-blob-addressing-survives-relocation
	 */
	public function run(IOutput $output): void {
		$source = $this->sourceFolder();
		if ($source === null) {
			$output->info('No blobs under the old AppData namespace - nothing to move.');
			$this->reportEmptyNamespace(output: $output);
			return;
		}

		$listing = $this->listing(folder: $source, output: $output);
		if ($listing === []) {
			$this->removeEmptySource(source: $source, output: $output);
			$output->info('The old blob folder is already empty - nothing to move.');
			return;
		}

		$target = $this->targetFolder(output: $output);
		if ($target === null) {
			return;
		}

		$relocation = new BlobRelocation(target: $target, output: $output);
		$this->moveAll(listing: $listing, relocation: $relocation);
		$this->finish(source: $source, relocation: $relocation);
	}//end run()

	/**
	 * Move each listed file into the relocation's target and report the counts.
	 *
	 * @param ISimpleFile[]  $listing    The files to move.
	 * @param BlobRelocation $relocation The target folder, output and counts.
	 *
	 * @return void
	 */
	private function moveAll(array $listing, BlobRelocation $relocation): void {
		foreach ($listing as $file) {
			$relocation->count(moved: $this->moveOne(file: $file, relocation: $relocation));
		}

		$relocation->output->info(sprintf('Moved %d attachment blob(s), skipped %d.', $relocation->moved, $relocation->skipped));
	}//end moveAll()

	/**
	 * Remove the old folder once nothing was skipped.
	 *
	 * @param ISimpleFolder  $source     The old blob folder.
	 * @param BlobRelocation $relocation The finished relocation.
	 *
	 * @return void
	 */
	private function finish(ISimpleFolder $source, BlobRelocation $relocation): void {
		if ($relocation->skipped === 0) {
			$this->removeEmptySource(source: $source, output: $relocation->output);
			$this->reportEmptyNamespace(output: $relocation->output);
		}
	}//end finish()

	/**
	 * The blob folder under the old namespace, or null when there is none.
	 *
	 * @return ISimpleFolder|null The source folder.
	 */
	private function sourceFolder(): ?ISimpleFolder {
		try {
			return $this->appDataFactory->get(self::OLD_NAMESPACE)->getFolder(self::BLOB_FOLDER);
		} catch (Throwable) {
			return null;
		}
	}//end sourceFolder()

	/**
	 * The blob folder under the new namespace, creating it when absent.
	 *
	 * @param IOutput $output Repair output.
	 *
	 * @return ISimpleFolder|null The target folder, or null when unavailable.
	 */
	private function targetFolder(IOutput $output): ?ISimpleFolder {
		try {
			$appData = $this->appDataFactory->get(AppIdentity::APP_ID);

			try {
				return $appData->getFolder(self::BLOB_FOLDER);
			} catch (NotFoundException) {
				return $appData->newFolder(self::BLOB_FOLDER);
			}
		} catch (Throwable $e) {
			$output->warning('Could not open the target blob folder, leaving every blob in place: ' . $e->getMessage());
			return null;
		}
	}//end targetFolder()

	/**
	 * The files in a folder, or an empty list when it cannot be read.
	 *
	 * @param ISimpleFolder $folder The folder to list.
	 * @param IOutput       $output Repair output.
	 *
	 * @return ISimpleFile[] The files.
	 */
	private function listing(ISimpleFolder $folder, IOutput $output): array {
		try {
			return $folder->getDirectoryListing();
		} catch (Throwable $e) {
			$output->warning('Could not list the old blob folder: ' . $e->getMessage());
			return [];
		}
	}//end listing()

	/**
	 * Copy one blob to the target and remove the source once verified.
	 *
	 * @param ISimpleFile    $file       The blob to move.
	 * @param BlobRelocation $relocation The target, the output and the tally.
	 *
	 * @return bool True when the blob now lives only in the target.
	 */
	private function moveOne(ISimpleFile $file, BlobRelocation $relocation): bool {
		$name = $file->getName();

		try {
			$blob = new SourceBlob(file: $file, name: $name, size: $file->getSize());
			if ($relocation->target->fileExists($name) === true) {
				return $this->settleExisting(blob: $blob, relocation: $relocation);
			}

			return $this->copyVerified(blob: $blob, relocation: $relocation);
		} catch (Throwable $e) {
			$relocation->output->warning(sprintf('Could not move blob "%s": %s', $name, $e->getMessage()));
			return false;
		}
	}//end moveOne()

	/**
	 * Settle a blob whose name the target already holds.
	 *
	 * A name already present is almost always this step having run before,
	 * but "almost always" is not a basis for switching reads onto it. Compare
	 * sizes: equal means already relocated, and the source is redundant.
	 * Different means two distinct blobs share a ref, which is a data
	 * question, not a rename.
	 *
	 * @param SourceBlob     $blob       The blob to move.
	 * @param BlobRelocation $relocation The target, the output and the tally.
	 *
	 * @return bool True when the source was redundant and is removed.
	 */
	private function settleExisting(SourceBlob $blob, BlobRelocation $relocation): bool {
		if ($relocation->target->getFile($blob->name)->getSize() === $blob->size) {
			$blob->file->delete();

			return true;
		}

		$relocation->output->warning(
			sprintf(
				'Blob "%s" exists under BOTH namespaces with different sizes (%s vs %s bytes). '
				. 'Leaving both untouched: reads resolve the new namespace first, so verify by hand '
				. 'which is correct before removing either.',
				$blob->name,
				(string)$blob->size,
				(string)$relocation->target->getFile($blob->name)->getSize()
			)
		);

		return false;
	}//end settleExisting()

	/**
	 * Copy a blob and remove the source once the copy has the source's size.
	 *
	 * @param SourceBlob     $blob       The blob to move.
	 * @param BlobRelocation $relocation The target, the output and the tally.
	 *
	 * @return bool True when the blob now lives only in the target.
	 */
	private function copyVerified(SourceBlob $blob, BlobRelocation $relocation): bool {
		$written = $this->copy(blob: $blob, target: $relocation->target);
		if ($written->getSize() !== $blob->size) {
			$relocation->output->warning(
				sprintf(
					'Blob "%s" copied as %s bytes but the source is %s - keeping the source, remove the partial copy by hand.',
					$blob->name,
					(string)$written->getSize(),
					(string)$blob->size
				)
			);
			return false;
		}

		$blob->file->delete();

		return true;
	}//end copyVerified()

	/**
	 * Write a blob into the target folder, streaming where possible.
	 *
	 * @param SourceBlob    $blob   The source blob.
	 * @param ISimpleFolder $target The destination folder.
	 *
	 * @return ISimpleFile The written file.
	 */
	private function copy(SourceBlob $blob, ISimpleFolder $target): ISimpleFile {
		// Streamed so a large attachment never lands in memory whole. Not every
		// storage backend returns a usable handle, hence the string fallback.
		$handle = $blob->file->read();

		if (is_resource($handle) === false) {
			return $target->newFile($blob->name, $blob->file->getContent());
		}

		try {
			return $target->newFile($blob->name, $handle);
		} finally {
			// The caller owns this handle: Nextcloud's file_put_contents copies
			// FROM a passed resource and closes only its own target, never the
			// source. So it is still open here, on the throwing path too.
			fclose($handle);
		}
	}//end copy()

	/**
	 * Delete the old blob folder once nothing is left in it.
	 *
	 * @param ISimpleFolder $source The old folder.
	 * @param IOutput       $output Repair output.
	 *
	 * @return void
	 */
	private function removeEmptySource(ISimpleFolder $source, IOutput $output): void {
		try {
			if ($source->getDirectoryListing() !== []) {
				return;
			}

			$source->delete();
		} catch (Throwable $e) {
			$output->warning('Could not remove the emptied blob folder: ' . $e->getMessage());
		}
	}//end removeEmptySource()
	/**
	 * Note the empty old namespace directory, which cannot be deleted here.
	 *
	 * @param IOutput $output Repair output.
	 *
	 * @return void
	 */
	private function reportEmptyNamespace(IOutput $output): void {
		try {
			if ($this->appDataFactory->get(self::OLD_NAMESPACE)->getDirectoryListing() !== []) {
				return;
			}

			$output->info(
				sprintf(
					'The empty "%s" AppData directory remains; ISimpleRoot exposes no delete() so it '
					. 'must be removed by hand if you want it gone. Nothing reads it.',
					self::OLD_NAMESPACE
				)
			);
		} catch (Throwable) {
			// Nothing to report: the namespace is already gone or unreadable.
		}
	}//end reportEmptyNamespace()
}//end class
