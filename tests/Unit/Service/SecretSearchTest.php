<?php

/**
 * Unit tests for SecretSearch.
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

use OCA\Keepiq\Service\SecretListQuery;
use OCA\Keepiq\Service\SecretSearch;
use PHPUnit\Framework\TestCase;

/**
 * The page arithmetic of a vault search.
 */
class SecretSearchTest extends TestCase {

	/**
	 * A search on the given page and limit.
	 *
	 * @param int $page  The 1-based page
	 * @param int $limit The page size
	 *
	 * @return SecretSearch
	 */
	private function search(int $page, int $limit): SecretSearch {
		return new SecretSearch(userId: 'alice', term: 'bank', query: new SecretListQuery(), page: $page, limit: $limit);
	}//end search()

	/**
	 * The target count covers the requested page and every page before it.
	 *
	 * @return void
	 */
	public function testTargetCountFillsEveryPageUpToTheRequestedOne(): void {
		$this->assertSame(expected: 1, actual: $this->search(page: 1, limit: 1)->targetCount());
		$this->assertSame(expected: 75, actual: $this->search(page: 3, limit: 25)->targetCount());
	}//end testTargetCountFillsEveryPageUpToTheRequestedOne()

	/**
	 * The page holds the hits from its offset, at most the limit, and none past the end.
	 *
	 * @return void
	 */
	public function testPageOfSlicesTheRequestedPage(): void {
		$hits = ['a', 'b', 'c', 'd', 'e'];

		$this->assertSame(expected: ['a', 'b'], actual: $this->search(page: 1, limit: 2)->pageOf(matched: $hits));
		$this->assertSame(expected: ['e'], actual: $this->search(page: 3, limit: 2)->pageOf(matched: $hits));
		$this->assertSame(expected: [], actual: $this->search(page: 4, limit: 2)->pageOf(matched: $hits));
	}//end testPageOfSlicesTheRequestedPage()
}//end class
