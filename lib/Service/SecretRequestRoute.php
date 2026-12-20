<?php

/**
 * Keepiq Secret Request Route
 *
 * Which creation path a new secret request takes and what that path needs
 * besides the request itself: the requesting user, the owning application of
 * an application's request, and what a FRESH request's created Secret is made
 * from.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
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

namespace OCA\Keepiq\Service;

/**
 * The path and context of a secret request's creation.
 */
final class SecretRequestRoute {

	/**
	 * Constructor.
	 *
	 * @param string $mode          The creation path (plain, re_request, application or fresh)
	 * @param string $userId        The requesting user
	 * @param string $applicationId The owning application ID ('' unless the path is application)
	 * @param array{name: ?string, folderId: ?string, typeId: ?string} $placeholder What a FRESH request's created
	 *        Secret is made from; unused by the other paths
	 */
	public function __construct(
		public readonly string $mode,
		public readonly string $userId,
		public readonly string $applicationId,
		public readonly array $placeholder,
	) {
	}//end __construct()
}//end class
