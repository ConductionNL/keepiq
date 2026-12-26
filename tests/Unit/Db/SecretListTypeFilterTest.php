<?php

/**
 * Database-backed test that items made before logins carried passkeys and
 * one-time codes stay in their type filters: a standalone passkey item is in
 * the Passkey filter (beside a login that now carries a passkey), and an
 * Authenticator item is in the Authenticator filter.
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
 * @spec openspec/specs/passkey-item-type/spec.md#scenario-an-existing-passkey-item-after-the-change
 * @spec openspec/specs/login-one-time-codes/spec.md#scenario-an-existing-authenticator-item
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretListFilter;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Tests\Support\ShareTargetDatabase;
use PHPUnit\Framework\TestCase;

class SecretListTypeFilterTest extends TestCase {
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
	 * The standalone passkey item for example.com is still listed by the
	 * Passkey filter, unchanged, beside a login carrying a passkey; a plain
	 * login is not.
	 *
	 * @return void
	 */
	public function testAStandalonePasskeyItemStaysInThePasskeyFilter(): void {
		$passkeyType = $this->typeId(name: 'passkey');
		$loginType   = $this->typeId(name: 'login');

		$item = $this->secretOfType(typeId: $passkeyType, name: 'example.com passkey', url: 'example.com');
		$withPasskey = $this->secretOfType(typeId: $loginType, name: 'Bank', url: 'https://bank.example');
		$withPasskey->setPasskeys('PASSKEYS-CIPHERTEXT');
		$this->mapper->update($withPasskey);
		$this->secretOfType(typeId: $loginType, name: 'Wiki', url: 'https://wiki.example');

		$listed = $this->listed(typeId: $passkeyType);

		$this->assertSame($this->ids(rows: [$item, $withPasskey]), $this->ids(rows: $listed));
		$kept = array_values(array_filter($listed, static fn (Secret $row): bool => $row->getId() === $item->getId()))[0];
		$this->assertSame($passkeyType, $kept->getTypeId());
		$this->assertSame('example.com', $kept->getUrl());
		$this->assertSame('CIPHERTEXT', $kept->getKey());
	}//end testAStandalonePasskeyItemStaysInThePasskeyFilter()

	/**
	 * An Authenticator item made before logins carried codes is listed by
	 * the Authenticator filter, and a login is not.
	 *
	 * @return void
	 */
	public function testAnAuthenticatorItemStaysInTheAuthenticatorFilter(): void {
		$totpType = $this->typeId(name: 'totp');
		$item     = $this->secretOfType(typeId: $totpType, name: 'GitHub 2FA', url: null);
		$this->secretOfType(typeId: $this->typeId(name: 'login'), name: 'GitHub', url: 'https://github.com');

		$this->assertSame($this->ids(rows: [$item]), $this->ids(rows: $this->listed(typeId: $totpType)));
	}//end testAnAuthenticatorItemStaysInTheAuthenticatorFilter()

	/**
	 * The id of a seeded system type.
	 *
	 * @param string $name The type name
	 *
	 * @return string
	 */
	private function typeId(string $name): string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('keepiq_secret_types')
			->where($qb->expr()->eq('name', $qb->createNamedParameter($name)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$id     = $result->fetchOne();
		$result->closeCursor();
		$this->assertIsString($id, 'the '.$name.' type is seeded');

		return $id;
	}//end typeId()

	/**
	 * A live secret of the owner of one type.
	 *
	 * @param string      $typeId The type
	 * @param string      $name   The name
	 * @param string|null $url    The plain url
	 *
	 * @return Secret
	 */
	private function secretOfType(string $typeId, string $name, ?string $url): Secret {
		$secret = $this->insertSecret(ownerId: $this->owner, createdAt: new DateTime('2026-10-01T10:00:00+00:00'), name: $name);
		$secret->setTypeId($typeId);
		$secret->setUrl($url);

		return $this->mapper->update($secret);
	}//end secretOfType()

	/**
	 * What the list query returns for a type filter.
	 *
	 * @param string $typeId The type filter
	 *
	 * @return list<Secret>
	 */
	private function listed(string $typeId): array {
		return $this->mapper->findByOwner(
			filter: new SecretListFilter(ownerType: 'user', ownerId: $this->owner, typeId: $typeId, state: SecretMapper::STATE_LIVE)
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
