<?php

/**
 * Keepiq Reference Cache
 *
 * Drops every cached card of one Keepiq item, for every viewer, when the
 * item changes. One call per item, because every URL of an item shares one
 * cache prefix (KeepiqLink::cachePrefix()).
 *
 * @category Reference
 * @package  OCA\Keepiq\Reference
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Reference;

use OCP\Collaboration\Reference\IReferenceManager;

/**
 * Invalidates the reference cards of one item.
 *
 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
 */
class KeepiqReferenceCache {

	/**
	 * @param IReferenceManager $references Nextcloud's reference cache
	 */
	public function __construct(
		private IReferenceManager $references,
	) {
	}//end __construct()

	/**
	 * Forget every cached card of the item.
	 *
	 * @param string $kind One of the KeepiqLink::KIND_* item kinds
	 * @param string $id   The item id
	 *
	 * @return void
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function forget(string $kind, string $id): void {
		$this->references->invalidateCache((new KeepiqLink(kind: $kind, id: $id))->cachePrefix());
	}//end forget()
}//end class
