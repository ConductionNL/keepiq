<?php

/**
 * Keepiq HandoverPermission
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Handover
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

namespace OCA\Keepiq\Service\Handover;

use OCA\Keepiq\Service\ShareAuthorizationService;
use OCP\IGroupManager;
use Throwable;

/**
 * Who may hand over (client-organisation-scope D6): handing over widens a
 * secret's audience, so the rule of link sharing applies (owner or active
 * delegate), and the staff member must be in a group an admin named as
 * handover staff. An empty setting means nobody.
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
 */
class HandoverPermission {
	/**
	 * Constructor.
	 *
	 * @param HandoverSettings          $settings  The handover settings
	 * @param IGroupManager             $groups    The group manager
	 * @param ShareAuthorizationService $shareAuth Who may re-share a secret
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverSettings $settings,
		private IGroupManager $groups,
		private ShareAuthorizationService $shareAuth,
	) {
	}//end __construct()

	/**
	 * Whether a user belongs to a handover staff group.
	 *
	 * @param string $uid The user
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
	 */
	public function isHandoverStaff(string $uid): bool {
		if ($uid === '') {
			return false;
		}

		foreach ($this->settings->staffGroups() as $group) {
			if ($this->groups->isInGroup($uid, $group) === true) {
				return true;
			}
		}

		return false;
	}//end isHandoverStaff()

	/**
	 * Whether a user may hand over one secret: handover staff, and allowed
	 * to create a link share for it.
	 *
	 * @param string $uid      The user
	 * @param string $secretId The secret
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
	 */
	public function canHandOver(string $uid, string $secretId): bool {
		if ($this->isHandoverStaff(uid: $uid) === false) {
			return false;
		}

		try {
			$this->shareAuth->assertMayReshare(secretId: $secretId, userId: $uid);
		} catch (Throwable) {
			// Not the owner or a delegate, or no such secret: the same answer.
			return false;
		}

		return true;
	}//end canHandOver()
}//end class
