<?php

/**
 * Unit tests for SecretListQuery: the list route's parameters as a query and as one user's filter.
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

use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Kernel\Contracts\SecretServiceInterface;
use OCA\Keepiq\Service\SecretListFilters;
use OCA\Keepiq\Service\SecretListQuery;
use OCA\Keepiq\Service\SecretListWindow;
use PHPUnit\Framework\TestCase;

/**
 * Asserts the route's strings become the right filters, window and state.
 *
 * @spec openspec/specs/vault-list-organisation/spec.md
 */
class SecretListQueryTest extends TestCase {

	/**
	 * An empty route asks for the live secrets, unfiltered, in the default order and window.
	 *
	 * @return void
	 */
	public function testAnEmptyRouteIsTheDefaultLiveList(): void {
		$query = (new SecretListQuery())->ofRoute(route: []);

		$this->assertNull(actual: $query->filters->folderId);
		$this->assertNull(actual: $query->filters->typeId);
		$this->assertFalse(condition: $query->filters->favourite);
		$this->assertNull(actual: $query->filters->tag);
		$this->assertNull(actual: $query->window->sort);
		$this->assertSame(expected: 'asc', actual: $query->window->direction);
		$this->assertSame(expected: 1, actual: $query->window->page);
		$this->assertSame(expected: SecretServiceInterface::DEFAULT_LIMIT, actual: $query->window->limit);
		$this->assertSame(expected: SecretMapper::STATE_LIVE, actual: $query->state);
	}//end testAnEmptyRouteIsTheDefaultLiveList()

	/**
	 * Every route parameter lands in its field, with the numbers cast from their strings.
	 *
	 * @return void
	 */
	public function testEveryRouteParameterLandsInItsField(): void {
		$query = (new SecretListQuery())->ofRoute(
			route: [
				'folderId'  => 'folder-1',
				'typeId'    => 'login',
				'tag'       => 'prod',
				'sort'      => 'name',
				'direction' => 'desc',
				'page'      => '3',
				'limit'     => '25',
				'state'     => SecretMapper::STATE_TRASHED,
				'favourite' => '1',
			]
		);

		$this->assertSame(expected: 'folder-1', actual: $query->filters->folderId);
		$this->assertSame(expected: 'login', actual: $query->filters->typeId);
		$this->assertSame(expected: 'prod', actual: $query->filters->tag);
		$this->assertTrue(condition: $query->filters->favourite);
		$this->assertSame(expected: 'name', actual: $query->window->sort);
		$this->assertSame(expected: 'desc', actual: $query->window->direction);
		$this->assertSame(expected: 3, actual: $query->window->page);
		$this->assertSame(expected: 25, actual: $query->window->limit);
		$this->assertSame(expected: SecretMapper::STATE_TRASHED, actual: $query->state);
	}//end testEveryRouteParameterLandsInItsField()

	/**
	 * Only the strings 1 and true, in any case, ask for starred secrets.
	 *
	 * @return void
	 */
	public function testOnlyOneAndTrueAskForStarredSecrets(): void {
		$base = new SecretListQuery();

		$this->assertTrue(condition: $base->ofRoute(route: ['favourite' => 'true'])->filters->favourite);
		$this->assertTrue(condition: $base->ofRoute(route: ['favourite' => 'TRUE'])->filters->favourite);
		$this->assertTrue(condition: $base->ofRoute(route: ['favourite' => '1'])->filters->favourite);
		$this->assertFalse(condition: $base->ofRoute(route: ['favourite' => '0'])->filters->favourite);
		$this->assertFalse(condition: $base->ofRoute(route: ['favourite' => 'yes'])->filters->favourite);
		$this->assertFalse(condition: $base->ofRoute(route: ['favourite' => ''])->filters->favourite);
	}//end testOnlyOneAndTrueAskForStarredSecrets()

	/**
	 * A numeric route value stays a string, and a missing one stays null.
	 *
	 * @return void
	 */
	public function testAnOptionalValueIsAStringOrNull(): void {
		$query = (new SecretListQuery())->ofRoute(route: ['folderId' => 42, 'tag' => null]);

		$this->assertSame(expected: '42', actual: $query->filters->folderId);
		$this->assertNull(actual: $query->filters->tag);
	}//end testAnOptionalValueIsAStringOrNull()

	/**
	 * The query becomes one user's filter, owned by that user, carrying its filters and state.
	 *
	 * @return void
	 */
	public function testTheQueryBecomesTheFilterOfOneUser(): void {
		$query = new SecretListQuery(
			filters: new SecretListFilters(folderId: 'f1', typeId: 'note', favourite: true, tag: 'work'),
			window: new SecretListWindow(),
			state: SecretMapper::STATE_ARCHIVED
		);

		$filter = $query->filterFor(userId: 'alice');

		$this->assertSame(expected: 'user', actual: $filter->ownerType);
		$this->assertSame(expected: 'alice', actual: $filter->ownerId);
		$this->assertSame(expected: 'f1', actual: $filter->folderId);
		$this->assertSame(expected: 'note', actual: $filter->typeId);
		$this->assertSame(expected: SecretMapper::STATE_ARCHIVED, actual: $filter->state);
		$this->assertTrue(condition: $filter->favourite);
		$this->assertSame(expected: 'work', actual: $filter->tag);
	}//end testTheQueryBecomesTheFilterOfOneUser()
}//end class
