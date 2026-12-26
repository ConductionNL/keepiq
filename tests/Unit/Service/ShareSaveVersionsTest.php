<?php

/**
 * ShareSaveVersions: the version checks of a shared save, which name the row
 * and the source that moved on.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Exception\StaleWriteException;
use OCA\Keepiq\Service\ShareSave\ShareSavePath;
use OCA\Keepiq\Service\ShareSave\ShareSaveRefusal;
use OCA\Keepiq\Service\ShareSave\ShareSaveRequest;
use OCA\Keepiq\Service\ShareSave\ShareSaveVersions;
use OCP\AppFramework\Http;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
 */
class ShareSaveVersionsTest extends TestCase {

	private const T1 = '2026-12-01T10:00:00+00:00';

	private const T2 = '2026-12-02T10:00:00+00:00';

	private const T3 = '2026-12-03T10:00:00+00:00';

	/**
	 * @var ShareSaveVersions
	 */
	private ShareSaveVersions $versions;

	/**
	 * Build the checks under test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->versions = new ShareSaveVersions();
	}//end setUp()

	/**
	 * A secret with an id and a last-saved time.
	 *
	 * @param string $id        The secret id
	 * @param string $updatedAt The last-saved time
	 *
	 * @return Secret
	 */
	private function secret(string $id, string $updatedAt): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setUpdatedAt(new DateTime($updatedAt));

		return $secret;
	}//end secret()

	/**
	 * A request made against the given row and source versions.
	 *
	 * @param string      $base       The row version the edit was made on
	 * @param string|null $sourceBase The source version the copy was written with
	 *
	 * @return ShareSaveRequest
	 */
	private function request(string $base, ?string $sourceBase = null): ShareSaveRequest {
		return new ShareSaveRequest(params: ['baseUpdatedAt' => $base, 'sourceBaseUpdatedAt' => $sourceBase, 'patch' => ['key' => 'K']]);
	}//end request()

	/**
	 * An owner saving on a row that has not moved passes.
	 *
	 * @return void
	 */
	public function testAnOwnerSavingOnTheCurrentVersionPasses(): void {
		$row = $this->secret(id: 'src', updatedAt: self::T1);

		$this->versions->assertBasesCurrent(path: new ShareSavePath(row: $row, source: $row), 
				request: $this->request(base: self::T1));

		$this->addToAssertionCount(count: 1);
	}//end testAnOwnerSavingOnTheCurrentVersionPasses()

	/**
	 * An owner whose row moved on gets a stale-write conflict that carries no source version.
	 *
	 * @return void
	 */
	public function testAnOwnerWhoseRowMovedOnIsStale(): void {
		$row = $this->secret(id: 'src', updatedAt: self::T2);

		try {
			$this->versions->assertBasesCurrent(path: new ShareSavePath(row: $row, source: $row), 
				request: $this->request(base: self::T1));
			$this->fail(message: 'A moved-on row must be refused');
		} catch (StaleWriteException $e) {
			$this->assertSame(expected: $row, actual: $e->getCurrent());
			$this->assertNull(actual: $e->getSourceUpdatedAt());
		}
	}//end testAnOwnerWhoseRowMovedOnIsStale()

	/**
	 * A copy editor on a row and source that have not moved passes.
	 *
	 * @return void
	 */
	public function testACopyEditorOnCurrentVersionsPasses(): void {
		$copy   = $this->secret(id: 'copy', updatedAt: self::T2);
		$source = $this->secret(id: 'src', updatedAt: self::T1);

		$this->versions->assertBasesCurrent(path: new ShareSavePath(row: $copy, source: $source), 
				request: $this->request(base: self::T2, sourceBase: self::T1));

		$this->addToAssertionCount(count: 1);
	}//end testACopyEditorOnCurrentVersionsPasses()

	/**
	 * A copy editor whose source moved alone is refused with a stale-source answer that names the source's time.
	 *
	 * @return void
	 */
	public function testACopyEditorWhoseSourceMovedOnGetsAStaleSourceRefusal(): void {
		$copy   = $this->secret(id: 'copy', updatedAt: self::T2);
		$source = $this->secret(id: 'src', updatedAt: self::T3);

		try {
			$this->versions->assertBasesCurrent(path: new ShareSavePath(row: $copy, source: $source), 
				request: $this->request(base: self::T2, sourceBase: self::T1));
			$this->fail(message: 'A moved-on source must be refused');
		} catch (ShareSaveRefusal $e) {
			$this->assertSame(expected: 'stale_source', actual: $e->getError());
			$this->assertSame(expected: Http::STATUS_CONFLICT, actual: $e->getStatus());
			$this->assertSame(expected: (new DateTime(self::T3))->format(DATE_ATOM), actual: $e->getBody()['sourceUpdatedAt']);
		}
	}//end testACopyEditorWhoseSourceMovedOnGetsAStaleSourceRefusal()

	/**
	 * A copy that moved on while the source did not is stale and names the source version the copy was written with.
	 *
	 * @return void
	 */
	public function testACopyThatMovedOnNamesTheSourceVersionItWasWrittenWith(): void {
		$copy   = $this->secret(id: 'copy', updatedAt: self::T3);
		$source = $this->secret(id: 'src', updatedAt: self::T2);

		try {
			$this->versions->assertBasesCurrent(path: new ShareSavePath(row: $copy, source: $source), 
				request: $this->request(base: self::T1, sourceBase: self::T2));
			$this->fail(message: 'A moved-on copy must be refused');
		} catch (StaleWriteException $e) {
			$this->assertSame(expected: $copy, actual: $e->getCurrent());
			$this->assertSame(expected: self::T2, actual: $e->getSourceUpdatedAt()?->format(format: DATE_ATOM));
		}
	}//end testACopyThatMovedOnNamesTheSourceVersionItWasWrittenWith()

	/**
	 * When the source was saved together with the copy, the conflict names the source's own current version.
	 *
	 * @return void
	 */
	public function testAConflictNamesTheSourceVersionItWasSavedTogetherWithTheCopy(): void {
		$copy   = $this->secret(id: 'copy', updatedAt: self::T2);
		$source = $this->secret(id: 'src', updatedAt: self::T2);

		try {
			$this->versions->assertBasesCurrent(path: new ShareSavePath(row: $copy, source: $source), 
				request: $this->request(base: self::T1, sourceBase: self::T1));
			$this->fail(message: 'A moved-on copy must be refused');
		} catch (StaleWriteException $e) {
			$this->assertSame(expected: self::T2, actual: $e->getSourceUpdatedAt()?->format(format: DATE_ATOM));
		}
	}//end testAConflictNamesTheSourceVersionItWasSavedTogetherWithTheCopy()

	/**
	 * When the source moved past the copy on its own, the conflict keeps the source version the request carried.
	 *
	 * @return void
	 */
	public function testAConflictKeepsTheRequestsSourceVersionWhenTheSourceMovedAlone(): void {
		$copy   = $this->secret(id: 'copy', updatedAt: self::T2);
		$source = $this->secret(id: 'src', updatedAt: self::T3);

		try {
			$this->versions->assertBasesCurrent(path: new ShareSavePath(row: $copy, source: $source), 
				request: $this->request(base: self::T1, sourceBase: self::T1));
			$this->fail(message: 'A moved-on copy must be refused');
		} catch (StaleWriteException $e) {
			$this->assertSame(expected: self::T1, actual: $e->getSourceUpdatedAt()?->format(format: DATE_ATOM));
		}
	}//end testAConflictKeepsTheRequestsSourceVersionWhenTheSourceMovedAlone()

	/**
	 * Only a copy editor's conflict carries a source version; an owner's drops it.
	 *
	 * @return void
	 */
	public function testStaleRowCarriesTheSourceVersionOnlyForACopyEditor(): void {
		$copy   = $this->secret(id: 'copy', updatedAt: self::T2);
		$source = $this->secret(id: 'src', updatedAt: self::T1);
		$asCopy = $this->versions->staleRow(path: new ShareSavePath(row: $copy, source: $source), current: $copy, sourceVersion: new DateTime(self::T1));
		$asOwner = $this->versions->staleRow(
			path: new ShareSavePath(row: $source, source: $source),
			current: $source,
			sourceVersion: new DateTime(self::T1)
		);

		$this->assertSame(expected: self::T1, actual: $asCopy->getSourceUpdatedAt()?->format(format: DATE_ATOM));
		$this->assertNull(actual: $asOwner->getSourceUpdatedAt());
	}//end testStaleRowCarriesTheSourceVersionOnlyForACopyEditor()
}//end class
