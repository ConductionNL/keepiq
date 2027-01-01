<?php

/**
 * Keepiq Secret List Filter
 *
 * The owner and optional filters of one secrets listing.
 *
 * @category Db
 * @package  OCA\Keepiq\Db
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

namespace OCA\Keepiq\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * The owner and the optional filters a secrets listing and its count share:
 * folder, type, trash/archive state, favourite and tag.
 *
 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-archiving-a-secret
 */
final class SecretListFilter {
	/**
	 * Constructor for SecretListFilter.
	 *
	 * @param string $ownerType The owner type
	 * @param string $ownerId The owner ID
	 * @param string|null $folderId Filter by folder ID (null = no folder filter)
	 * @param string|null $typeId Filter by secret-type ID (null = all types)
	 * @param string|null $state One of the SecretMapper::STATE_* constants; null = every row
	 * @param bool|null $favourite Only the holder's starred rows when true
	 * @param string|null $tag Only rows the holder tagged with this tag
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string $ownerType,
		public readonly string $ownerId,
		public readonly string|null $folderId=null,
		public readonly string|null $typeId=null,
		public readonly string|null $state=null,
		public readonly bool|null $favourite=null,
		public readonly string|null $tag=null,
	) {
	}//end __construct()

	/**
	 * The same filter for another state and tag.
	 *
	 * @param string|null $state The state to list
	 * @param string|null $tag   The tag to list
	 *
	 * @return self
	 */
	public function inStateTagged(?string $state, ?string $tag): self {
		return new self(
			ownerType: $this->ownerType,
			ownerId: $this->ownerId,
			folderId: $this->folderId,
			typeId: $this->typeId,
			state: $state,
			favourite: $this->favourite,
			tag: $tag
		);
	}//end inStateTagged()

	/**
	 * Narrow a secrets query to the owner, then the folder and type when
	 * given, then the trash/archive state.
	 *
	 * @param IQueryBuilder $qb The query to narrow
	 * @param SecretTypeMatch|null $types The type condition; null matches the type id alone
	 *
	 * @return void
	 *
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-archiving-a-secret
	 * @spec openspec/specs/login-one-time-codes/spec.md#requirement-the-passkey-type-filter-also-finds-logins-with-passkeys
	 */
	public function narrow(IQueryBuilder $qb, ?SecretTypeMatch $types=null): void {
		$qb->where($qb->expr()->eq('owner_type', $qb->createNamedParameter($this->ownerType)))
			->andWhere($qb->expr()->eq('owner_id', $qb->createNamedParameter($this->ownerId)));

		if ($this->folderId !== null) {
			$qb->andWhere($qb->expr()->eq('folder_id', $qb->createNamedParameter($this->folderId)));
		}

		$this->narrowType(qb: $qb, types: $types);

		(new SecretStateFilter())->apply(qb: $qb, state: $this->state);
	}//end narrow()

	/**
	 * Narrow a secrets query to the type when one is given: through the type
	 * condition when there is one, else on the type id alone.
	 *
	 * @param IQueryBuilder        $qb    The query to narrow
	 * @param SecretTypeMatch|null $types The type condition; null matches the type id alone
	 *
	 * @return void
	 *
	 * @spec openspec/specs/login-one-time-codes/spec.md#requirement-the-passkey-type-filter-also-finds-logins-with-passkeys
	 */
	private function narrowType(IQueryBuilder $qb, ?SecretTypeMatch $types): void {
		if ($this->typeId === null) {
			return;
		}

		if ($types !== null) {
			$types->narrow(qb: $qb, typeId: $this->typeId);
			return;
		}

		$qb->andWhere($qb->expr()->eq('type_id', $qb->createNamedParameter($this->typeId)));
	}//end narrowType()

	/**
	 * Narrow a secrets query to the holder's favourite and tag, and answer
	 * the organisation that orders the listing.
	 *
	 * @param IQueryBuilder $qb The query to narrow
	 *
	 * @return SecretListOrganisation
	 *
	 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-tags-per-holder
	 */
	public function organise(IQueryBuilder $qb): SecretListOrganisation {
		$organisation = new SecretListOrganisation();
		$organisation->apply(qb: $qb, ownerId: $this->ownerId, favourite: $this->favourite, tag: $this->tag);

		return $organisation;
	}//end organise()
}//end class
