<?php

/**
 * Keepiq Folder Move
 *
 * A secret's folder before and after an owner update.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

/**
 * Which folder a secret leaves and which it enters; the two are equal when it stays.
 *
 * @spec openspec/specs/team-folder-sharing/spec.md#scenario-add-fans-out-remove-revokes-only-derived-copies
 */
final class FolderMove {
	/**
	 * Constructor for FolderMove.
	 *
	 * @param string|null $from     The folder the secret was in
	 * @param string|null $to       The folder it is in after the update
	 * @param string      $secretId The secret
	 *
	 * @return void
	 */
	public function __construct(
		public readonly ?string $from,
		public readonly ?string $to,
		public readonly string $secretId,
	) {
	}//end __construct()

	/**
	 * Whether the update changes the folder away from one.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/team-folder-sharing/spec.md#scenario-add-fans-out-remove-revokes-only-derived-copies
	 */
	public function leavesAFolder(): bool {
		return $this->from !== null && $this->from !== '' && $this->from !== $this->to;
	}//end leavesAFolder()
}//end class
