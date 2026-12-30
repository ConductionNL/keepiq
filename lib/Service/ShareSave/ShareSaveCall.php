<?php

/**
 * Keepiq Share Save Call
 *
 * One call to save a shared secret: the caller's row, the request and the
 * caller.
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
 * The row, request and caller of a ShareSaveService::save() call.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
 */
final class ShareSaveCall {

	/**
	 * Capture the call.
	 *
	 * @param string           $id      The caller's row, `{id}`
	 * @param ShareSaveRequest $request A one-call request or a stage's final call
	 * @param string           $userId  The caller
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string $id,
		public readonly ShareSaveRequest $request,
		public readonly string $userId,
	) {
	}//end __construct()
}//end class
