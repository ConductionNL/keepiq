<?php

/**
 * Keepiq Handover Permission
 *
 * Who may hand a secret over to a client through the portal: a staff member
 * who may create a link share for it (owner or active delegate, the link
 * sharing rule) AND who is in a group listed in the admin setting
 * `handover_staff_groups`. An empty or unreadable setting means nobody may.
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
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service\Handover;

use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Service\ShareAuthorizationService;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use Throwable;

/**
 * Decides whether a staff member may hand a secret over (REQ-COS-006, design D6).
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
 */
class HandoverPermission {

	/**
	 * The app config key: a JSON list of Nextcloud group ids.
	 *
	 * @var string
	 */
	public const CONFIG_KEY = 'handover_staff_groups';

	/**
	 * Constructor.
	 *
	 * @param ShareAuthorizationService $shareAuth    Who may re-share a secret (the link sharing rule).
	 * @param IAppConfig                $appConfig    Where the handover staff groups are kept.
	 * @param IUserManager              $userManager  Looks up the staff member.
	 * @param IGroupManager             $groupManager Answers group membership.
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private ShareAuthorizationService $shareAuth,
		private IAppConfig $appConfig,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
	) {
	}//end __construct()

	/**
	 * Whether the user may hand this secret over.
	 *
	 * The group check runs first and needs no secret read, so a user outside
	 * the handover groups learns nothing about the secret. Every refusal is
	 * the same false, which the caller answers as an unknown secret (404).
	 *
	 * @param string $uid      The staff member's user id.
	 * @param string $secretId The secret (source or received copy) id.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
	 */
	public function canHandOver(string $uid, string $secretId): bool {
		if ($uid === '' || $secretId === '' || $this->isHandoverStaff(uid: $uid) === false) {
			return false;
		}

		try {
			$this->shareAuth->assertMayReshare(secretId: $secretId, userId: $uid);
		} catch (Throwable) {
			// Not owner or delegate, a use-only or foreign copy, a pending scan: all refuse alike.
			return false;
		}

		return true;
	}//end canHandOver()

	/**
	 * Whether the user is in one of the handover staff groups.
	 *
	 * @param string $uid The user id.
	 *
	 * @return bool False when the setting is empty, so nobody may hand over.
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
	 */
	public function isHandoverStaff(string $uid): bool {
		$groups = $this->staffGroups();
		if ($groups === []) {
			return false;
		}

		$user = $this->userManager->get($uid);
		if ($user === null) {
			return false;
		}

		foreach ($groups as $group) {
			if ($this->groupManager->isInGroup($user->getUID(), $group) === true) {
				return true;
			}
		}

		return false;
	}//end isHandoverStaff()

	/**
	 * The configured handover staff groups; anything but a list of non-empty strings reads as none.
	 *
	 * @return string[]
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
	 */
	public function staffGroups(): array {
		return self::parseGroups(stored: $this->appConfig->getValueString(AppIdentity::APP_ID, self::CONFIG_KEY, '[]'));
	}//end staffGroups()

	/**
	 * Parse the stored value; anything but a list of non-empty strings reads as none.
	 *
	 * @param string $stored The stored JSON.
	 *
	 * @return string[] The trimmed, unique group ids.
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
	 */
	public static function parseGroups(string $stored): array {
		$decoded = json_decode($stored, true);
		if (is_array($decoded) === false || array_is_list($decoded) === false) {
			return [];
		}

		$groups = [];
		foreach ($decoded as $group) {
			if (is_string($group) === true && trim($group) !== '') {
				$groups[] = trim($group);
			}
		}

		return array_values(array_unique($groups));
	}//end parseGroups()
}//end class
