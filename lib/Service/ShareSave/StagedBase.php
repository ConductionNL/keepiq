<?php

/**
 * Keepiq Staged Base
 *
 * The stage a share-save chunk belongs to and the base versions of the
 * row (and, on the copy-editor path, of its source) it was made against.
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

use DateTime;

/**
 * The stage and base versions of a StageKey.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-a-large-share-save-is-staged-in-chunks
 */
final class StagedBase {

	/**
	 * Capture the stage and its base versions.
	 *
	 * @param string|null   $stageId    The stage, or null for a new one (add only)
	 * @param DateTime      $base       The row's base version
	 * @param DateTime|null $sourceBase The source's base version on the copy-editor path
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string|null $stageId,
		public readonly DateTime $base,
		public readonly DateTime|null $sourceBase,
	) {
	}//end __construct()
}//end class
