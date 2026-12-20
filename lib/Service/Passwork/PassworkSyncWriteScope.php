<?php

/**
 * Keepiq Passwork Sync Write Scope
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Passwork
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

namespace OCA\Keepiq\Service\Passwork;

use OCP\IRequest;
use OCP\IUserSession;

/**
 * Tells whether the current request is a write of the Passwork sync run.
 *
 * The browser runner writes through Keepiq's ordinary secret and attachment
 * routes and marks those requests with the `X-Keepiq-Sync: passwork` header.
 * The mark counts only for a sync owner, so nobody else can use it to keep a
 * name out of the audit trail. The audit service records such a write without
 * the object name: an item name from Passwork never reaches an audit entry.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-nothing-from-passwork-is-written-outside-keepiqs-mapping-req-pws-003
 */
class PassworkSyncWriteScope {
	public const HEADER = 'X-Keepiq-Sync';
	public const VALUE  = 'passwork';

	/**
	 * The answer for this request, worked out once.
	 *
	 * @var boolean|null
	 */
	private ?bool $syncWrite = null;

	/**
	 * Constructor.
	 *
	 * @param IRequest             $request  The current request
	 * @param IUserSession         $session  The user session
	 * @param PassworkSyncSettings $settings The sync owners
	 */
	public function __construct(
		private IRequest $request,
		private IUserSession $session,
		private PassworkSyncSettings $settings,
	) {
	}//end __construct()

	/**
	 * Whether this request is a sync owner's marked sync write.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-nothing-from-passwork-is-written-outside-keepiqs-mapping-req-pws-003
	 */
	public function isSyncWrite(): bool {
		if ($this->syncWrite === null) {
			$this->syncWrite = $this->marked() === true && $this->settings->isSyncOwner(uid: $this->uid()) === true;
		}

		return $this->syncWrite;
	}//end isSyncWrite()

	/**
	 * Whether the request carries the sync mark.
	 *
	 * @return bool
	 */
	private function marked(): bool {
		return strtolower(trim($this->request->getHeader(self::HEADER))) === self::VALUE;
	}//end marked()

	/**
	 * The signed-in user's id, or '' when nobody is signed in.
	 *
	 * @return string
	 */
	private function uid(): string {
		$user = $this->session->getUser();
		if ($user === null) {
			return '';
		}

		return $user->getUID();
	}//end uid()
}//end class
