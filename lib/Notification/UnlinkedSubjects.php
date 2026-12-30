<?php

/**
 * Keepiq Unlinked Subjects
 *
 * Renders the notification subjects that carry no link: a team folder shared
 * or waiting to be shared, and an emergency contact that was compromised or
 * used its access.
 *
 * @category Notification
 * @package  OCA\Keepiq\Notification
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

namespace OCA\Keepiq\Notification;

/**
 * The subjects KeepiqNotifier renders without a link, so they need neither
 * the URL generator nor the notifier's link helpers.
 *
 * @spec openspec/specs/emergency-access/spec.md
 */
final class UnlinkedSubjects {
	/**
	 * Render the subject when it is one of these.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool True when the subject is recognised and rendered.
	 *
	 * @spec openspec/specs/emergency-access/spec.md
	 */
	public function render(SubjectRendering $r): bool {
		$render = match ($r->subject) {
			'team_folder_shared' => $this->teamFolderShared(...),
			'team_folder_join_request' => $this->teamFolderJoinRequest(...),
			'emergency_grantee_compromised' => $this->granteeCompromised(...),
			'emergency_access_accessed' => $this->emergencyAccessUsed(...),
			default => null,
		};

		return $render !== null && $render($r);
	}//end render()

	/**
	 * Render a team folder shared with the user.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function teamFolderShared(SubjectRendering $r): bool {
		$sharedBy = (string)($r->params['sharedBy'] ?? $r->l->t('a user'));
		$r->notification->setParsedSubject((string)$r->l->t('Team folder shared with you'));
		$r->notification->setParsedMessage(
			(string)$r->l->t('%s shared a team folder with you. Its secrets are now in your vault.', [$sharedBy])
		);
		return true;
	}//end teamFolderShared()

	/**
	 * Render a group member who joined and waits for the team folder, to its owner.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function teamFolderJoinRequest(SubjectRendering $r): bool {
		$newMemberId = (string)($r->params['newMemberId'] ?? $r->l->t('a user'));
		$joinGroupId = (string)($r->params['groupId'] ?? '');
		$r->notification->setParsedSubject((string)$r->l->t('Team folder join request'));
		$r->notification->setParsedMessage(
			(string)$r->l->t('%1$s joined the group "%2$s" — approve to share your team folder with them.', [$newMemberId, $joinGroupId])
		);
		return true;
	}//end teamFolderJoinRequest()

	/**
	 * Render an emergency contact whose key was revoked as compromised, to the vault owner.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function granteeCompromised(SubjectRendering $r): bool {
		$granteeName = (string)($r->params['grantee_name'] ?? $r->params['granteeUserId'] ?? $r->l->t('a trusted contact'));
		$r->notification->setParsedSubject((string)$r->l->t('Emergency contact compromised'));
		$r->notification->setParsedMessage(
			(string)$r->l->t(
				'%s had approved emergency access to your vault. Their encryption key was revoked as compromised, so start a key rotation.',
				[$granteeName]
			)
		);
		return true;
	}//end granteeCompromised()

	/**
	 * Render emergency access that was used, to the vault owner.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function emergencyAccessUsed(SubjectRendering $r): bool {
		$granteeName = (string)($r->params['grantee_name'] ?? $r->params['granteeUserId'] ?? $r->l->t('a trusted contact'));
		$r->notification->setParsedSubject((string)$r->l->t('Emergency access used'));
		$r->notification->setParsedMessage(
			(string)$r->l->t('%s accessed your vault through emergency access.', [$granteeName])
		);
		return true;
	}//end emergencyAccessUsed()
}//end class
