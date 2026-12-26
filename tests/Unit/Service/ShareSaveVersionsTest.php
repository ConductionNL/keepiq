<?php

/**
 * Whether a share save still stands on the versions its edit was made from.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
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
use PHPUnit\Framework\TestCase;

/**
 * The owner's save is refused when its row moved on; a copy editor's save is
 * refused when its copy or the source moved on, and the conflict names the
 * source version the client should keep.
 *
 * @covers \OCA\Keepiq\Service\ShareSave\ShareSaveVersions
 * @uses   \OCA\Keepiq\Db\Secret
 * @uses   \OCA\Keepiq\Db\StringPrimaryKey
 * @uses   \OCA\Keepiq\Exception\StaleWriteException
 * @uses   \OCA\Keepiq\Service\ShareSave\ShareSaveEntries
 * @uses   \OCA\Keepiq\Service\ShareSave\ShareSaveEntryParser
 * @uses   \OCA\Keepiq\Service\ShareSave\ShareSavePath
 * @uses   \OCA\Keepiq\Service\ShareSave\ShareSaveRefusal
 * @uses   \OCA\Keepiq\Service\ShareSave\ShareSaveRequest
 */
class ShareSaveVersionsTest extends TestCase {

	private const BASE = '2026-03-01T10:00:00+00:00';

	private const SOURCE_BASE = '2026-03-01T09:00:00+00:00';

	private const LATER = '2026-03-02T10:00:00+00:00';

	/**
	 * A secret row at a version.
	 *
	 * @param string $id        The row id
	 * @param string $updatedAt The row's version
	 *
	 * @return Secret
	 */
	private function row(string $id, string $updatedAt): Secret {
		$row = new Secret();
		$row->setId($id);
		$row->setUpdatedAt(new DateTime(datetime: $updatedAt));
		return $row;
	}//end row()

	/**
	 * A save request made from the given versions.
	 *
	 * @param string|null $sourceBase The source version a copy editor's edit was made from
	 *
	 * @return ShareSaveRequest
	 */
	private function request(?string $sourceBase = null): ShareSaveRequest {
		$params = ['baseUpdatedAt' => self::BASE, 'patch' => ['key' => 'K']];
		if ($sourceBase !== null) {
			$params['sourceBaseUpdatedAt'] = $sourceBase;
		}

		return new ShareSaveRequest(params: $params);
	}//end request()

	/**
	 * The stale-row refusal the call throws.
	 *
	 * @param ShareSavePath    $path    The path
	 * @param ShareSaveRequest $request The request
	 *
	 * @return StaleWriteException
	 */
	private function staleRowOf(ShareSavePath $path, ShareSaveRequest $request): StaleWriteException {
		try {
			(new ShareSaveVersions())->assertBasesCurrent(path: $path, request: $request);
		} catch (StaleWriteException $stale) {
			return $stale;
		}

		$this->fail(message: 'a moved row must be refused as stale');
	}//end staleRowOf()

	/**
	 * The owner's row still at the edit's version passes.
	 *
	 * @return void
	 */
	public function testTheOwnersCurrentRowPasses(): void {
		$row = $this->row(id: 'src', updatedAt: self::BASE);

		(new ShareSaveVersions())->assertBasesCurrent(path: new ShareSavePath(row: $row, source: $row), request: $this->request());

		$this->addToAssertionCount(count: 1);
	}//end testTheOwnersCurrentRowPasses()

	/**
	 * The owner's moved row is refused, with the row as it is now and no source version.
	 *
	 * @return void
	 */
	public function testTheOwnersMovedRowIsStale(): void {
		$row = $this->row(id: 'src', updatedAt: self::LATER);

		$stale = $this->staleRowOf(path: new ShareSavePath(row: $row, source: $row), request: $this->request());

		$this->assertSame(expected: $row, actual: $stale->getCurrent());
		$this->assertNull(actual: $stale->getSourceUpdatedAt());
	}//end testTheOwnersMovedRowIsStale()

	/**
	 * A copy editor whose copy and source are both current passes.
	 *
	 * @return void
	 */
	public function testACopyEditorWithCurrentBasesPasses(): void {
		$path = new ShareSavePath(row: $this->row(id: 'c-bob', updatedAt: self::BASE), source: $this->row(id: 'src', updatedAt: self::SOURCE_BASE));

		(new ShareSaveVersions())->assertBasesCurrent(path: $path, request: $this->request(sourceBase: self::SOURCE_BASE));

		$this->addToAssertionCount(count: 1);
	}//end testACopyEditorWithCurrentBasesPasses()

	/**
	 * A moved copy whose source is at the copy's version names the source's current version.
	 *
	 * @return void
	 */
	public function testAMovedCopyNamesTheSourceWrittenWithIt(): void {
		$copy   = $this->row(id: 'c-bob', updatedAt: self::LATER);
		$source = $this->row(id: 'src', updatedAt: self::LATER);

		$stale = $this->staleRowOf(path: new ShareSavePath(row: $copy, source: $source), request: $this->request(sourceBase: self::SOURCE_BASE));

		$this->assertSame(expected: $copy, actual: $stale->getCurrent());
		$this->assertSame(expected: self::LATER, actual: $stale->getSourceUpdatedAt()?->format(DATE_ATOM));
	}//end testAMovedCopyNamesTheSourceWrittenWithIt()

	/**
	 * A moved copy whose source moved on its own names the edit's source base instead.
	 *
	 * @return void
	 */
	public function testAMovedCopyWithASourceThatMovedAloneNamesTheEditsSourceBase(): void {
		$copy   = $this->row(id: 'c-bob', updatedAt: self::LATER);
		$source = $this->row(id: 'src', updatedAt: '2026-03-03T10:00:00+00:00');

		$stale = $this->staleRowOf(path: new ShareSavePath(row: $copy, source: $source), request: $this->request(sourceBase: self::SOURCE_BASE));

		$this->assertSame(expected: self::SOURCE_BASE, actual: $stale->getSourceUpdatedAt()?->format(DATE_ATOM));
	}//end testAMovedCopyWithASourceThatMovedAloneNamesTheEditsSourceBase()

	/**
	 * A current copy whose source moved is refused as `stale_source`, 409, with the source's version.
	 *
	 * @return void
	 */
	public function testACurrentCopyWithAMovedSourceIsStaleSource(): void {
		$path = new ShareSavePath(row: $this->row(id: 'c-bob', updatedAt: self::BASE), source: $this->row(id: 'src', updatedAt: self::LATER));

		try {
			(new ShareSaveVersions())->assertBasesCurrent(path: $path, request: $this->request(sourceBase: self::SOURCE_BASE));
			$this->fail(message: 'a moved source must be refused');
		} catch (ShareSaveRefusal $refusal) {
			$this->assertSame(expected: 'stale_source', actual: $refusal->getError());
			$this->assertSame(expected: 409, actual: $refusal->getStatus());
			$this->assertSame(expected: self::LATER, actual: $refusal->getBody()['sourceUpdatedAt'] ?? null);
		}
	}//end testACurrentCopyWithAMovedSourceIsStaleSource()
}//end class
