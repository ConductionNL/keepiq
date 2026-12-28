<?php

/**
 * Keepiq Stage Key
 *
 * What a staged share-save chunk belongs to: the stage, the user who made
 * it, the row and the base versions it was made against.
 *
 * @category Service
 * @package  OCA\Keepiq\Service\ShareSave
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

namespace OCA\Keepiq\Service\ShareSave;

/**
 * The user, row and staged base versions of a ShareSaveStages::add() or load() call.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-a-large-share-save-is-staged-in-chunks
 */
final class StageKey {

	/**
	 * Capture the key.
	 *
	 * @param string     $userId   The caller
	 * @param string     $secretId The row, `{id}`
	 * @param StagedBase $staged   The stage and the base versions it was made against
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string $userId,
		public readonly string $secretId,
		public readonly StagedBase $staged,
	) {
	}//end __construct()
}//end class
