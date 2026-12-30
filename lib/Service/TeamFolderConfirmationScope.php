<?php

/**
 * Keepiq Team Folder Confirmation Scope
 *
 * What a non-owner confirmer's rows are checked against: the team folder, the
 * secrets in its subtree, the targets that may receive a copy and the
 * confirmer.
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

use OCA\Keepiq\Db\TeamFolder;

/**
 * The team folder, subtree, eligible targets and confirmer of one confirmation call.
 *
 * @spec openspec/specs/team-folder-auto-confirm/spec.md#requirement-the-server-accepts-a-confirmers-row-only-when-it-is-safe
 */
final class TeamFolderConfirmationScope {

	/**
	 * Capture the scope.
	 *
	 * @param TeamFolder         $teamFolder The team folder
	 * @param array<string,bool> $subtreeIds The secret ids in the folder subtree, as keys
	 * @param array<string,bool> $eligible   The eligible targets, keyed by user id
	 * @param string             $userId     The confirmer
	 *
	 * @return void
	 */
	public function __construct(
		public readonly TeamFolder $teamFolder,
		public readonly array $subtreeIds,
		public readonly array $eligible,
		public readonly string $userId,
	) {
	}//end __construct()
}//end class
