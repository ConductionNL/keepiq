<?php

/**
 * Database-backed test of the favourites and tag filters of the vault list:
 * the real owner query with `favourite` or `tag` set returns exactly the
 * starred or tagged rows, across folders, and the count agrees.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/vault-list-organisation/spec.md#scenario-a-vault-user-stars-a-login-and-filters-on-favourites
 * @spec openspec/specs/vault-list-organisation/spec.md#scenario-a-vault-user-labels-items-across-folders-and-filters-by-tag
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretListFilter;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Tests\Support\ShareTargetDatabase;
use PHPUnit\Framework\TestCase;

class SecretListFavouritesAndTagsTest extends TestCase {
	use ShareTargetDatabase;

	private SecretMapper $mapper;

	private string $owner;

	/**
	 * Open the database.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->openDatabase();
		$this->mapper = new SecretMapper(db: $this->db);
		$this->owner  = $this->user('anna');
	}//end setUp()

	/**
	 * Roll back.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$this->closeDatabase();
		parent::tearDown();
	}//end tearDown()

	/**
	 * Of many secrets, the two starred ones are what Favourites lists.
	 *
	 * @return void
	 */
	public function testFavouritesListsExactlyTheStarredSecrets(): void {
		$rows = [];
		for ($i = 0; $i < 12; $i++) {
			$rows[] = $this->secretIn(folderId: null, name: 'item '.$i);
		}

		$starred = [$rows[3], $rows[9]];
		foreach ($starred as $row) {
			$row->setIsFavourite(true);
			$this->mapper->update($row);
		}

		$this->assertSame($this->ids(rows: $starred), $this->listed(favourite: true, tag: null));
		$this->assertSame(2, $this->mapper->countByOwner(new SecretListFilter(ownerType: 'user', ownerId: $this->owner, state: SecretMapper::STATE_LIVE, favourite: true)));
		$this->assertCount(12, $this->listed(favourite: null, tag: null));
	}//end testFavouritesListsExactlyTheStarredSecrets()

	/**
	 * One secret in each of three folders tagged `on call` is what the tag
	 * filter lists; an untagged secret, and another holder's tag, are not.
	 *
	 * @return void
	 */
	public function testATagListsItsSecretsAcrossFolders(): void {
		$tagged = [
			$this->secretIn(folderId: 'folder-a', name: 'pager'),
			$this->secretIn(folderId: 'folder-b', name: 'vpn'),
			$this->secretIn(folderId: 'folder-c', name: 'runbook'),
		];
		$this->secretIn(folderId: 'folder-a', name: 'untagged');
		$elsewhere = $this->secretIn(folderId: 'folder-b', name: 'someone else tagged it');

		foreach ($tagged as $row) {
			$this->tag(secretId: $row->getId(), ownerId: $this->owner, tag: 'on call');
		}

		$this->tag(secretId: $elsewhere->getId(), ownerId: $this->user('bob'), tag: 'on call');

		$this->assertSame($this->ids(rows: $tagged), $this->listed(favourite: null, tag: 'on call'));
		$this->assertSame(3, $this->mapper->countByOwner(new SecretListFilter(ownerType: 'user', ownerId: $this->owner, state: SecretMapper::STATE_LIVE, tag: 'on call')));
	}//end testATagListsItsSecretsAcrossFolders()

	/**
	 * A live secret of the owner in a folder.
	 *
	 * @param string|null $folderId The folder
	 * @param string      $name     The name
	 *
	 * @return Secret
	 */
	private function secretIn(?string $folderId, string $name): Secret {
		$secret = $this->insertSecret(ownerId: $this->owner, createdAt: new DateTime('2026-10-01T10:00:00+00:00'), name: $name);
		$secret->setFolderId($folderId);

		return $this->mapper->update($secret);
	}//end secretIn()

	/**
	 * Store one tag of one holder on a secret.
	 *
	 * @param string $secretId The secret
	 * @param string $ownerId  The holder
	 * @param string $tag      The tag
	 *
	 * @return void
	 */
	private function tag(string $secretId, string $ownerId, string $tag): void {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('keepiq_secret_tags')
			->values(
				[
					'secret_id' => $qb->createNamedParameter($secretId),
					'owner_id' => $qb->createNamedParameter($ownerId),
					'tag' => $qb->createNamedParameter($tag),
				]
			)
			->executeStatement();
	}//end tag()

	/**
	 * The ids the list query returns, sorted.
	 *
	 * @param bool|null   $favourite The favourites filter
	 * @param string|null $tag       The tag filter
	 *
	 * @return list<string>
	 */
	private function listed(?bool $favourite, ?string $tag): array {
		return $this->ids(
			rows: $this->mapper->findByOwner(
				filter: new SecretListFilter(
					ownerType: 'user',
					ownerId: $this->owner,
					state: SecretMapper::STATE_LIVE,
					favourite: $favourite,
					tag: $tag
				)
			)
		);
	}//end listed()

	/**
	 * Sorted ids of rows.
	 *
	 * @param list<Secret> $rows The rows
	 *
	 * @return list<string>
	 */
	private function ids(array $rows): array {
		$ids = array_map(static fn (Secret $row): string => $row->getId(), $rows);
		sort($ids);

		return $ids;
	}//end ids()
}//end class
