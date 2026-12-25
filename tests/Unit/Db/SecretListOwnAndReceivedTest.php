<?php

/**
 * Database-backed test that the vault list holds a user's own secrets and
 * the copies they received in the same list.
 *
 * A received share is a recipient copy owned by the recipient and linked by
 * a share-target row, so the owner query that backs GET /api/v1/secrets
 * returns it beside the user's own secrets; the sharer's source never
 * appears in the recipient's list.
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
 * @spec openspec/specs/secrets/spec.md#scenario-list-own-and-received-secrets
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretListFilter;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Tests\Support\ShareTargetDatabase;
use PHPUnit\Framework\TestCase;

class SecretListOwnAndReceivedTest extends TestCase {
	use ShareTargetDatabase;

	/**
	 * Open the database.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->openDatabase();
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
	 * Bob's list carries his own secret and the copy Alice shared with him,
	 * and the count agrees; Alice's source is not in it.
	 *
	 * @return void
	 */
	public function testTheListHoldsOwnAndReceivedSecrets(): void {
		$alice = $this->user('alice');
		$bob   = $this->user('bob');
		$at    = new DateTime('2026-10-01T10:00:00+00:00');

		$own    = $this->insertSecret(ownerId: $bob, createdAt: $at, name: 'Bob own');
		$source = $this->insertSecret(ownerId: $alice, createdAt: $at, name: 'Alice source');
		$copy   = $this->insertSecret(ownerId: $bob, createdAt: $at, name: 'Alice source');
		$this->insertShareTarget(
			sourceSecretId: $source->getId(),
			targetUserId: $bob,
			secretId: $copy->getId(),
			createdBy: $alice,
			createdAt: $at,
		);

		$mapper = new SecretMapper(db: $this->db);
		$listed = array_map(
			static fn (Secret $secret): string => $secret->getId(),
			$mapper->findByOwner(filter: new SecretListFilter(ownerType: 'user', ownerId: $bob, state: SecretMapper::STATE_LIVE))
		);
		sort($listed);
		$expected = [$own->getId(), $copy->getId()];
		sort($expected);

		$this->assertSame($expected, $listed);
		$this->assertNotContains($source->getId(), $listed);
		$this->assertSame(2, $mapper->countByOwner(new SecretListFilter(ownerType: 'user', ownerId: $bob, state: SecretMapper::STATE_LIVE)));
	}//end testTheListHoldsOwnAndReceivedSecrets()
}//end class
