<?php

/**
 * Keepiq Link
 *
 * One Keepiq link as the reference provider reads it: what it points at
 * (secret, folder, application or a bearer token route) and the id or token.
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

/**
 * A parsed Keepiq link.
 *
 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
 */
final class KeepiqLink {

	public const KIND_SECRET = 'secret';
	public const KIND_FOLDER = 'folder';
	public const KIND_APPLICATION = 'application';
	public const KIND_BEARER = 'bearer';

	/**
	 * @param string $kind One of the KIND_* constants
	 * @param string $id The item id, or the token of a bearer route
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function __construct(
		public readonly string $kind,
		public readonly string $id,
	) {
	}//end __construct()

	/**
	 * Whether the link carries a bearer token that a preview must never open.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function isBearer(): bool {
		return $this->kind === self::KIND_BEARER;
	}//end isBearer()

	/**
	 * The cache prefix: one per item, shared by every URL of it.
	 *
	 * A bearer link shares one prefix without its token, so no token is
	 * written to the cache.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function cachePrefix(): string {
		if ($this->isBearer() === true) {
			return self::KIND_BEARER;
		}

		return $this->kind . '/' . $this->id;
	}//end cachePrefix()
}//end class
