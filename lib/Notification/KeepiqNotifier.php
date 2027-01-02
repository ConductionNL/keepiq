<?php

/**
 * Keepiq Notifier
 *
 * INotifier implementation that renders Keepiq notification subjects
 * into a localised parsed payload (icon + subject + message + link).
 *
 * @category Notification
 * @package  OCA\Keepiq\Notification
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

namespace OCA\Keepiq\Notification;

use InvalidArgumentException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\NotificationServiceInterface;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Renders Keepiq notifications.
 *
 * The subject IDs here must match NotificationServiceInterface::SUBJECT_SETTING_MAP.
 * Each branch builds a short subject line, a longer message line and a
 * deep-link the user clicks to land on the affected secret / queue.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) 50 against a threshold of
 *   50. Nextcloud registers one INotifier per app, so every Keepiq subject
 *   renders here; the complexity is the sum of about twenty small branches,
 *   already split per subject group. The share-request and group-member
 *   approval actions (keepiq#747) pushed it to the threshold. Splitting the
 *   class would only move branches into a second class this one calls.
 * @SuppressWarnings(PHPMD.TooManyMethods) 27 against a threshold of 25, for
 *   the same reason: one small renderer per subject group; privileged access
 *   and the partner root renewal added one each.
 */
class KeepiqNotifier implements INotifier {
	/**
	 * Constructor for KeepiqNotifier.
	 *
	 * @param IFactory $l10nFactory The L10N factory
	 * @param IURLGenerator $url The URL generator
	 *
	 * @return void
	 */
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $url,
	) {
	}//end __construct()

	/**
	 * Identifier for the manager registration.
	 *
	 * @return string
	 */
	public function getID(): string {
		return AppIdentity::APP_ID;
	}//end getID()

	/**
	 * Human-readable name used by the Nextcloud notification settings.
	 *
	 * @return string
	 */
	public function getName(): string {
		return 'Keepiq';
	}//end getName()

	/**
	 * Prepare a notification for display.
	 *
	 * @param INotification $notification The notification instance
	 * @param string $languageCode The user's language code
	 *
	 * @return INotification
	 *
	 * @throws UnknownNotificationException
	 */
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== AppIdentity::APP_ID) {
			throw new UnknownNotificationException();
		}

		$subj = $notification->getSubject();
		if (array_key_exists($subj, NotificationServiceInterface::SUBJECT_SETTING_MAP) === false) {
			throw new UnknownNotificationException();
		}

		$l = $this->l10nFactory->get(app: AppIdentity::APP_ID, lang: $languageCode);
		$params = $notification->getSubjectParameters();

		$notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath(AppIdentity::APP_ID, 'app.svg')));

		$rendering = new SubjectRendering(notification: $notification, subject: $subj, params: $params, l: $l);

		// Each renderer owns one family of subjects and reports whether it
		// recognised this one. The first renderer that claims the subject wins.
		$renderers = [
			fn (): bool => $this->renderSharingSubject(r: $rendering),
			fn (): bool => $this->renderGroupMemberSubject(r: $rendering),
			fn (): bool => $this->renderSecretLifecycleSubject(r: $rendering),
			fn (): bool => $this->renderAdminSubject(r: $rendering),
			fn (): bool => $this->renderVaultAccessSubject(r: $rendering),
			fn (): bool => $this->renderEmergencySubject(r: $rendering),
			fn (): bool => $this->renderDeviceApprovalSubject(r: $rendering),
			fn (): bool => $this->renderRecoverySubject(r: $rendering),
			fn (): bool => $this->renderAccessEndSubject(r: $rendering),
			fn (): bool => (new HandoverSubjects(url: $this->url))->render(r: $rendering),
		];
		foreach ($renderers as $render) {
			if ($render() === true) {
				return $notification;
			}
		}

		throw new UnknownNotificationException();
	}//end prepare()

	/**
	 * Render the sharing-workflow subjects. All of them deep-link to a secret.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool True when this renderer recognised the subject.
	 */
	private function renderSharingSubject(SubjectRendering $r): bool {
		$render = match ($r->subject) {
			'secret_shared' => $this->renderSecretShared(...),
			'federated_share_received' => $this->renderFederatedShareReceived(...),
			'share_request' => $this->renderShareRequest(...),
			'share_request_result' => $this->renderShareRequestResult(...),
			'privileged_access_requested' => $this->renderPrivilegedAccessRequested(...),
			'privileged_access_result' => $this->renderPrivilegedAccessResult(...),
			default => null,
		};

		return $render !== null && $render($r);
	}//end renderSharingSubject()

	/**
	 * Render a secret shared with the user, deep-linked to it.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderSecretShared(SubjectRendering $r): bool {
		$secretName = (string)($r->params['secret_name'] ?? $r->l->t('a secret'));
		$sharedBy = (string)($r->params['shared_by'] ?? $r->l->t('a user'));
		$r->notification->setParsedSubject((string)$r->l->t('Secret shared with you'));
		$r->notification->setParsedMessage(
			(string)$r->l->t('%1$s shared the secret "%2$s" with you.', [$sharedBy, $secretName])
		);
		$this->withSecretLink(notification: $r->notification, params: $r->params);
		return true;
	}//end renderSecretShared()

	/**
	 * Render a secret shared from another organisation, linked to the incoming list.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderFederatedShareReceived(SubjectRendering $r): bool {
		$secretName = (string)($r->params['secret_name'] ?? $r->l->t('a secret'));
		$sharedBy = (string)($r->params['shared_by'] ?? $r->l->t('a user'));
		$r->notification->setParsedSubject((string)$r->l->t('A secret from another organisation'));
		$r->notification->setParsedMessage(
			(string)$r->l->t('%1$s shared "%2$s" with you. Accept it under Incoming from other organisations.', [$sharedBy, $secretName])
		);
		$this->withAppLink(notification: $r->notification, path: 'incoming');
		return true;
	}//end renderFederatedShareReceived()

	/**
	 * Render the subjects sent to the owner when someone joins a group their
	 * secret is shared with. Both deep-link to the owner's secret.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool True when this renderer recognised the subject.
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-new-group-member-owner-notification
	 */
	private function renderGroupMemberSubject(SubjectRendering $r): bool {
		$render = match ($r->subject) {
			'group_member_added' => $this->renderGroupMemberAdded(...),
			'group_member_gained_write' => $this->renderGroupMemberGainedWrite(...),
			default => null,
		};

		return $render !== null && $render($r);
	}//end renderGroupMemberSubject()

	/**
	 * Render a new member of a group the owner's secret is shared with, with Approve and Deny.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderGroupMemberAdded(SubjectRendering $r): bool {
		// Sent to the owner, so secretId is the owner's own secret.
		$params = self::normaliseParams(params: $r->params, aliases: []);
		$groupId = (string)($params['group_id'] ?? '');
		$secretName = (string)($params['secret_name'] ?? $r->l->t('a secret'));
		$r->notification->setParsedSubject((string)$r->l->t('Group member added'));
		$r->notification->setParsedMessage(
			(string)$r->l->t('A new member joined the group "%1$s" — approve to share "%2$s".', [$groupId, $secretName])
		);
		$this->withSecretLink(notification: $r->notification, params: $params);
		$this->withGroupMemberActions(r: $r, params: $params);
		return true;
	}//end renderGroupMemberAdded()

	/**
	 * Render a new group member who can now change the owner's secret for everyone.
	 * The member's copy already saves for everyone, so there is nothing to approve.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderGroupMemberGainedWrite(SubjectRendering $r): bool {
		$params = self::normaliseParams(params: $r->params, aliases: []);
		$newMemberId = (string)($params['new_member_id'] ?? $r->l->t('a user'));
		$groupId = (string)($params['group_id'] ?? '');
		$secretName = (string)($params['secret_name'] ?? $r->l->t('a secret'));
		$r->notification->setParsedSubject((string)$r->l->t('A group member can now change your secret'));
		$r->notification->setParsedMessage(
			(string)$r->l->t(
				'%1$s joined the group "%2$s" and can now change "%3$s" for everyone it is shared with. Revoke their share to stop this.',
				[$newMemberId, $groupId, $secretName]
			)
		);
		$this->withSecretLink(notification: $r->notification, params: $params);
		return true;
	}//end renderGroupMemberGainedWrite()

	/**
	 * Render the organisation account recovery subjects
	 * (crypto-organisation-account-recovery 5.2). All link to the app.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool True when this renderer recognised the subject.
	 *
	 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-a-recovery-request-carries-a-one-time-key-and-a-verification-phrase
	 */
	private function renderRecoverySubject(SubjectRendering $r): bool {
		$texts = [
			'recovery_officer_named' => (string)$r->l->t('You are now an account recovery officer'),
			'recovery_requested' => (string)$r->l->t(
				'%s asks to recover their account. Compare the words with them before you approve.',
				[(string)($r->params['user'] ?? $r->l->t('A user'))]
			),
			'recovery_declined' => (string)$r->l->t('Your account recovery request was declined'),
			'recovery_ready' => (string)$r->l->t('Your account recovery is ready. Open Keepiq in the browser you asked from.'),
		];
		if (isset($texts[$r->subject]) === false) {
			return false;
		}

		$r->notification->setParsedSubject($texts[$r->subject]);
		try {
			$r->notification->setLink(
				$this->url->getAbsoluteURL($this->url->linkToRoute(AppIdentity::APP_ID . '.dashboard.page'))
			);
		} catch (InvalidArgumentException) {
			// The link is optional; the notification still says what happened.
		}

		return true;
	}//end renderRecoverySubject()

	/**
	 * Render a new device's request to open the vault
	 * (crypto-new-device-approval D5). Links to the app, where the unlocked
	 * vault shows the approval dialog.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool True when this renderer recognised the subject.
	 *
	 * @spec openspec/specs/new-device-approval/spec.md#requirement-a-new-device-requests-approval-with-a-one-time-key
	 */
	private function renderDeviceApprovalSubject(SubjectRendering $r): bool {
		if ($r->subject !== 'device_approval_requested') {
			return false;
		}

		$label = (string)($r->params['device_label'] ?? '');
		if ($label === '') {
			$label = (string)$r->l->t('A device');
		}

		$r->notification->setParsedSubject((string)$r->l->t('A new device asks to open your vault'));
		$r->notification->setParsedMessage(
			(string)$r->l->t('%s asks to be approved. Only approve a device you are using right now.', [$label])
		);
		try {
			$r->notification->setLink(
				$this->url->getAbsoluteURL($this->url->linkToRoute(AppIdentity::APP_ID . '.dashboard.page'))
			);
		} catch (InvalidArgumentException) {
			// The link is optional; the notification still says what happened.
		}

		return true;
	}//end renderDeviceApprovalSubject()

	/**
	 * Render the end-of-access subjects of shares that end by themselves
	 * (sharing-use-only-and-expiring-shares D6).
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool True when this renderer recognised the subject.
	 *
	 * @spec openspec/specs/expiring-shares/spec.md#requirement-people-are-told-before-and-when-access-ends
	 */
	private function renderAccessEndSubject(SubjectRendering $r): bool {
		$secretName = (string)($r->params['secret_name'] ?? $r->l->t('a secret'));
		switch ($r->subject) {
			case 'share_access_ending':
				$r->notification->setParsedSubject((string)$r->l->t('Your access to "%s" ends tomorrow', [$secretName]));
				$this->withSecretLink(notification: $r->notification, params: $r->params);
				return true;
			case 'share_access_ended':
				$r->notification->setParsedSubject((string)$r->l->t('Your access to "%s" has ended', [$secretName]));
				return true;
			case 'share_access_ended_owner':
				$recipient = (string)($r->params['recipient'] ?? $r->l->t('a user'));
				$r->notification->setParsedSubject(
					(string)$r->l->t('%1$s no longer has access to "%2$s"', [$recipient, $secretName])
				);
				$message = (string)$r->l->t('%1$s could see this password. Rotate it if %1$s should no longer know it.', [$recipient]);
				if (($r->params['use_only'] ?? false) === true) {
					$message = (string)$r->l->t('%s could not view this password in Keepiq.', [$recipient]);
				}

				$r->notification->setParsedMessage($message);
				$this->withSecretLink(notification: $r->notification, params: $r->params);
				return true;
		}//end switch

		return false;
	}//end renderAccessEndSubject()

	/**
	 * Render the secret-lifecycle subjects. All of them deep-link to a secret.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool True when this renderer recognised the subject.
	 */
	private function renderSecretLifecycleSubject(SubjectRendering $r): bool {
		$render = match ($r->subject) {
			'secret_compromised' => $this->renderSecretCompromised(...),
			'shared_secret_compromised' => $this->renderSharedSecretCompromised(...),
			'request_fulfilled' => $this->renderRequestFulfilled(...),
			'secret_expiring' => $this->renderSecretExpiring(...),
			'secret_rotation_due' => $this->renderSecretRotationDue(...),
			default => null,
		};

		return $render !== null && $render(r: $r);
	}//end renderSecretLifecycleSubject()

	/**
	 * Render the notice that a secret request has been filled in.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject was rendered.
	 */
	private function renderRequestFulfilled(SubjectRendering $r): bool {
		$secretName = (string)($r->params['secret_name'] ?? $r->l->t('a secret'));
		$r->notification->setParsedSubject((string)$r->l->t('Secret request fulfilled'));
		$r->notification->setParsedMessage(
			(string)$r->l->t('Your request for "%s" has been filled in.', [$secretName])
		);
		$this->withSecretLink(notification: $r->notification, params: $r->params);
		return true;
	}//end renderRequestFulfilled()

	/**
	 * Render the administrator-facing subjects. All of them link to the admin section.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool True when this renderer recognised the subject.
	 */
	private function renderAdminSubject(SubjectRendering $r): bool {
		$render = match ($r->subject) {
			'app_pending' => $this->renderAppPending(...),
			'siem_dead_letter' => $this->renderSiemDeadLetter(...),
			'ca_root_expiring' => $this->renderRootExpiring(...),
			'partner_root_renewal', 'partner_root_renewal_reminder' => $this->renderPartnerRootRenewal(...),
			default => null,
		};

		return $render !== null && $render($r);
	}//end renderAdminSubject()

	/**
	 * Render a newly registered application awaiting approval, to the administrator.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderAppPending(SubjectRendering $r): bool {
		$appName = (string)($r->params['app_name'] ?? $r->l->t('an application'));
		$registeredBy = (string)($r->params['registered_by'] ?? $r->l->t('an external party'));
		$r->notification->setParsedSubject((string)$r->l->t('New application pending approval'));
		$r->notification->setParsedMessage(
			(string)$r->l->t('Application "%1$s" was registered by %2$s and is awaiting approval.', [$appName, $registeredBy])
		);
		$this->withAdminSectionLink(notification: $r->notification);
		return true;
	}//end renderAppPending()

	/**
	 * Render a SIEM sink whose audit events were dead-lettered, to the administrator.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderSiemDeadLetter(SubjectRendering $r): bool {
		$sinkName = (string)($r->params['sink_name'] ?? $r->l->t('a SIEM sink'));
		$r->notification->setParsedSubject((string)$r->l->t('SIEM delivery failing'));
		$r->notification->setParsedMessage(
			(string)$r->l->t(
				'Audit events for SIEM sink "%1$s" could not be delivered and were dead-lettered. Check the sink configuration.',
				[$sinkName]
			)
		);
		$this->withAdminSectionLink(notification: $r->notification);
		return true;
	}//end renderSiemDeadLetter()

	/**
	 * Render the vault-access subjects — team folders, decoys, certificates and
	 * emergency access. None of them carry a deep-link.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool True when this renderer recognised the subject.
	 */
	private function renderVaultAccessSubject(SubjectRendering $r): bool {
		$render = match ($r->subject) {
			'team_folder_shared', 'team_folder_join_request' => (new UnlinkedSubjects())->render(...),
			'team_folder_member_confirmed' => $this->renderTeamFolderMembersConfirmed(...),
			'honey_access' => $this->renderHoneyAccess(...),
			'certificate_expiring' => $this->renderCertificateExpiring(...),
			default => null,
		};

		return $render !== null && $render($r);
	}//end renderVaultAccessSubject()

	/**
	 * Render the emergency-access subjects: requests, grants that were used,
	 * cleared and compromised contacts. None of them carry a deep-link.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool True when this renderer recognised the subject.
	 *
	 * @spec openspec/specs/emergency-access/spec.md
	 */
	private function renderEmergencySubject(SubjectRendering $r): bool {
		$render = match ($r->subject) {
			'emergency_access_requested' => $this->renderEmergencyAccessRequested(...),
			'emergency_grantee_compromised', 'emergency_access_accessed' => (new UnlinkedSubjects())->render(...),
			'emergency_access_cleared' => $this->renderEmergencyAccessCleared(...),
			default => null,
		};

		return $render !== null && $render($r);
	}//end renderEmergencySubject()

	/**
	 * Render a share request to the owner, with Approve and Deny when it names everyone.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderShareRequest(SubjectRendering $r): bool {
		// Sent to the owner, so sourceSecretId is the owner's own secret.
		$params = self::normaliseParams(params: $r->params, aliases: ['requesterId' => 'requester', 'sourceSecretId' => 'secret_id']);
		$requester = (string)($params['requester'] ?? $r->l->t('a user'));
		$secretName = (string)($params['secret_name'] ?? $r->l->t('a secret'));
		$targetUserId = (string)($params['target_user_id'] ?? '');
		$r->notification->setParsedSubject((string)$r->l->t('Share request'));
		$message = (string)$r->l->t('%1$s requested access to the secret "%2$s".', [$requester, $secretName]);
		if ($targetUserId !== '' && $targetUserId !== $requester) {
			$message = (string)$r->l->t('%1$s asks you to share the secret "%2$s" with %3$s.', [$requester, $secretName, $targetUserId]);
		}

		$r->notification->setParsedMessage($message);
		$this->withSecretLink(notification: $r->notification, params: $params);
		$this->withShareRequestActions(r: $r, params: $params);
		return true;
	}//end renderShareRequest()

	/**
	 * Render the outcome of a share request, to the requester.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderShareRequestResult(SubjectRendering $r): bool {
		// The service sends camelCase keys (secretName); read them through the
		// same normalisation the owner's request uses, or the requester reads
		// "a secret" instead of the secret's name. sourceSecretId stays out of
		// the link: it is the owner's secret, not the requester's copy.
		$params = self::normaliseParams(params: $r->params, aliases: []);
		$secretName = (string)($params['secret_name'] ?? $r->l->t('a secret'));
		$result = (string)($params['result'] ?? 'denied');
		$r->notification->setParsedSubject((string)$r->l->t('Share request result'));
		$resultMessage = (string)$r->l->t('Your share request for "%s" was denied.', [$secretName]);
		if ($result === 'approved') {
			$resultMessage = (string)$r->l->t('Your share request for "%s" was approved.', [$secretName]);
		}

		$r->notification->setParsedMessage($resultMessage);
		$this->withSecretLink(notification: $r->notification, params: $params);
		return true;
	}//end renderShareRequestResult()

	/**
	 * Render a request for a time window on a privileged login, to its owner.
	 * It links to the secret.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-use-of-a-privileged-login-needs-an-approved-time-window
	 */
	private function renderPrivilegedAccessRequested(SubjectRendering $r): bool {
		$secretName = $r->text(key: 'secret_name', fallback: 'a secret');
		$requester  = $r->text(key: 'requester', fallback: 'a user');
		$window     = [$r->text(key: 'starts_at'), $r->text(key: 'ends_at'), $r->text(key: 'reason')];
		$r->notification->setParsedSubject(
			(string)$r->l->t('%1$s asks for access to "%2$s"', [$requester, $secretName])
		);
		$r->notification->setParsedMessage(
			(string)$r->l->t('From %1$s to %2$s. Reason: %3$s', $window)
		);
		$this->withSecretLink(notification: $r->notification, params: $r->params);
		return true;
	}//end renderPrivilegedAccessRequested()

	/**
	 * Render the owner's answer to a request for a time window on a privileged
	 * login, to the requester. It links to the secret.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-use-of-a-privileged-login-needs-an-approved-time-window
	 */
	private function renderPrivilegedAccessResult(SubjectRendering $r): bool {
		$secretName = $r->text(key: 'secret_name', fallback: 'a secret');
		$r->notification->setParsedSubject((string)$r->l->t('Your access request for "%s" was denied', [$secretName]));
		if ($r->text(key: 'result') === 'approved') {
			$window = [$r->text(key: 'starts_at'), $r->text(key: 'ends_at')];
			$r->notification->setParsedSubject((string)$r->l->t('Your access request for "%s" was approved', [$secretName]));
			$r->notification->setParsedMessage((string)$r->l->t('You may use it from %1$s to %2$s.', $window));
		}

		$this->withSecretLink(notification: $r->notification, params: $r->params);
		return true;
	}//end renderPrivilegedAccessResult()

	/**
	 * Render a possibly compromised secret, to its owner.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderSecretCompromised(SubjectRendering $r): bool {
		$secretName = (string)($r->params['secret_name'] ?? $r->l->t('a secret'));
		$otherCount = (int)($r->params['other_count'] ?? 0);
		$r->notification->setParsedSubject((string)$r->l->t('Secret may be compromised'));
		// One notice per owner, so it says how many secrets it covers:
		// a single name read as "only this one" (keepiq#875).
		$message = $r->l->t('Your secret "%s" may be compromised and requires migration.', [$secretName]);
		if ($otherCount > 0) {
			$message = $r->l->t(
				'Your secret "%1$s" and %2$d other secret(s) may be compromised and require migration.',
				[$secretName, $otherCount]
			);
		}

		$r->notification->setParsedMessage((string)$message);
		$this->withSecretLink(notification: $r->notification, params: $r->params);
		return true;
	}//end renderSecretCompromised()

	/**
	 * Render a possibly compromised secret, to a recipient of a copy.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderSharedSecretCompromised(SubjectRendering $r): bool {
		$secretName = (string)($r->params['secret_name'] ?? $r->l->t('a secret'));
		$otherCount = (int)($r->params['other_count'] ?? 0);
		$r->notification->setParsedSubject((string)$r->l->t('Shared secret may be compromised'));
		$message = $r->l->t('The secret "%s" shared with you may be compromised. Change it where it is used.', [$secretName]);
		if ($otherCount > 0) {
			$message = $r->l->t(
				'The secret "%1$s" and %2$d other secret(s) shared with you may be compromised. Change them where they are used.',
				[$secretName, $otherCount]
			);
		}

		$r->notification->setParsedMessage((string)$message);
		$this->withSecretLink(notification: $r->notification, params: $r->params);
		return true;
	}//end renderSharedSecretCompromised()

	/**
	 * Render a secret that expires soon.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderSecretExpiring(SubjectRendering $r): bool {
		$secretName = (string)($r->params['secret_name'] ?? $r->l->t('a secret'));
		$daysLeft = (int)($r->params['days_left'] ?? 0);
		$r->notification->setParsedSubject((string)$r->l->t('Secret expiring soon'));
		$r->notification->setParsedMessage(
			(string)$r->l->t('Your secret "%1$s" expires in %2$d day(s). Rotate it before then.', [$secretName, $daysLeft])
		);
		$this->withSecretLink(notification: $r->notification, params: $r->params);
		return true;
	}//end renderSecretExpiring()

	/**
	 * Render a secret past its expiry.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderSecretRotationDue(SubjectRendering $r): bool {
		$secretName = (string)($r->params['secret_name'] ?? $r->l->t('a secret'));
		$r->notification->setParsedSubject((string)$r->l->t('Secret rotation due'));
		$r->notification->setParsedMessage(
			(string)$r->l->t('Your secret "%s" is past its expiry and has been flagged for rotation.', [$secretName])
		);
		$this->withSecretLink(notification: $r->notification, params: $r->params);
		return true;
	}//end renderSecretRotationDue()

	/**
	 * Render a vault root certificate that expires soon.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderRootExpiring(SubjectRendering $r): bool {
		$rootDaysLeft = (int)($r->params['days_left'] ?? 0);
		$r->notification->setParsedSubject((string)$r->l->t('Root certificate expiring soon'));
		$r->notification->setParsedMessage(
			(string)$r->l->t(
				'The vault root certificate expires in %1$d day(s). Renew it before then. Renewing re-signs every encryption suite.',
				[$rootDaysLeft]
			)
		);
		$this->withAdminSectionLink(notification: $r->notification);
		return true;
	}//end renderRootExpiring()

	/**
	 * Render a partner's verified root renewal that waits for an administrator, or a reminder of it. Both link to the
	 * partner in the federation admin settings.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderPartnerRootRenewal(SubjectRendering $r): bool {
		$partner = (string)($r->params['partner'] ?? '');
		$daysLeft = (int)($r->params['days_left'] ?? 0);
		if ($r->subject === 'partner_root_renewal') {
			$r->notification->setParsedSubject((string)$r->l->t('A partner renewed its root certificate'));
			$r->notification->setParsedMessage(
				(string)$r->l->t(
					// phpcs:ignore Generic.Files.LineLength.MaxExceeded -- one literal, so l10n extraction reads the whole string.
					'%1$s renewed its Keepiq root certificate, and its previous root signed the new one. Accept the renewed certificate in the partner settings within %2$d day(s).',
					[$partner, $daysLeft]
				)
			);
		}

		if ($r->subject === 'partner_root_renewal_reminder') {
			$r->notification->setParsedSubject((string)$r->l->t('Renewed partner certificate not accepted yet'));
			$r->notification->setParsedMessage(
				(string)$r->l->t(
					// phpcs:ignore Generic.Files.LineLength.MaxExceeded -- one literal, so l10n extraction reads the whole string.
					'The renewed certificate of %1$s can be accepted for %2$d more day(s). After that, it can only be re-pinned by hand after comparing its fingerprint with the partner\'s administrator.',
					[$partner, $daysLeft]
				)
			);
		}

		$partnerId = (string)($r->params['partner_id'] ?? '');
		$fragment = '';
		if ($partnerId !== '') {
			$fragment = 'federation-partner-' . $partnerId;
		}

		$this->withAdminSectionLink(notification: $r->notification, fragment: $fragment);
		return true;
	}//end renderPartnerRootRenewal()

	/**
	 * Render an access to a decoy secret.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderHoneyAccess(SubjectRendering $r): bool {
		$honeyChannel = (string)($r->params['channel'] ?? $r->l->t('unknown channel'));
		$honeyAccessor = (string)($r->params['accessor'] ?? $r->l->t('an unknown accessor'));
		$r->notification->setParsedSubject((string)$r->l->t('Honey credential accessed'));
		$r->notification->setParsedMessage(
			(string)$r->l->t(
				'A decoy secret was accessed by %1$s via %2$s. Review the honey alerts now — this may indicate a compromise.',
				[$honeyAccessor, $honeyChannel]
			)
		);
		return true;
	}//end renderHoneyAccess()

	/**
	 * Render a vault certificate that expires soon.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderCertificateExpiring(SubjectRendering $r): bool {
		$certDaysLeft = (int)($r->params['days_left'] ?? 0);
		$r->notification->setParsedSubject((string)$r->l->t('Vault certificate expiring soon'));
		$r->notification->setParsedMessage(
			(string)$r->l->t(
				'Your vault encryption certificate expires in %1$d day(s). Re-issue it from the certificate inventory before it expires.',
				[$certDaysLeft]
			)
		);
		return true;
	}//end renderCertificateExpiring()

	/**
	 * Render new team folder members a member confirmed.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderTeamFolderMembersConfirmed(SubjectRendering $r): bool {
		$confirmedBy = (string)($r->params['confirmedBy'] ?? $r->l->t('a member'));
		$confirmedMembers = implode(', ', array_map('strval', (array)($r->params['memberIds'] ?? [])));
		$r->notification->setParsedSubject((string)$r->l->t('New team folder members confirmed'));
		$r->notification->setParsedMessage(
			(string)$r->l->t('%1$s gave %2$s access to your team folder.', [$confirmedBy, $confirmedMembers])
		);
		return true;
	}//end renderTeamFolderMembersConfirmed()

	/**
	 * Render a request for emergency access, to the grantor.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderEmergencyAccessRequested(SubjectRendering $r): bool {
		$granteeName = (string)($r->params['grantee_name'] ?? $r->params['granteeUserId'] ?? $r->l->t('a trusted contact'));
		$waitDays = (int)($r->params['waitPeriodDays'] ?? 7);
		$r->notification->setParsedSubject((string)$r->l->t('Emergency access requested'));
		$r->notification->setParsedMessage(
			(string)$r->l->t(
				'%1$s requested emergency access to your vault. It will be granted in %2$d day(s) unless you decline.',
				[$granteeName, $waitDays]
			)
		);
		$this->withDeclineAction(r: $r, contactId: (string)$r->notification->getObjectId());
		return true;
	}//end renderEmergencyAccessRequested()

	/**
	 * A Decline action that rejects an emergency access request from the notification itself.
	 *
	 * @param SubjectRendering $r The notification being prepared and its translator
	 * @param string $contactId The emergency contact the request is for; none adds no action
	 *
	 * @return void
	 *
	 * @spec openspec/specs/emergency-access/spec.md
	 */
	private function withDeclineAction(SubjectRendering $r, string $contactId): void {
		$link = $this->declineLink(contactId: $contactId);
		if ($link === null) {
			return;
		}

		$decline = $r->notification->createAction();
		$decline->setLabel('decline')
			->setParsedLabel((string)$r->l->t('Decline'))
			->setLink($link, 'POST')
			->setPrimary(true);
		$r->notification->addParsedAction($decline);
	}//end withDeclineAction()

	/**
	 * The absolute URL that declines one emergency contact's access request.
	 *
	 * @param string $contactId The emergency contact the request is for
	 *
	 * @return string|null The URL, or null without a contact id or an app route
	 */
	private function declineLink(string $contactId): ?string {
		if ($contactId === '') {
			return null;
		}

		try {
			$appRoot = $this->url->linkToRoute(AppIdentity::APP_ID . '.dashboard.page');
		} catch (InvalidArgumentException) {
			return null;
		}

		return $this->url->getAbsoluteURL($appRoot . 'api/v1/emergency-access/contacts/' . rawurlencode($contactId) . '/decline');
	}//end declineLink()

	/**
	 * Render emergency contacts an administrator removed.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool Always true: the subject is recognised.
	 */
	private function renderEmergencyAccessCleared(SubjectRendering $r): bool {
		$clearedCount = (int)($r->params['count'] ?? 0);
		$r->notification->setParsedSubject((string)$r->l->t('Emergency access removed'));
		$r->notification->setParsedMessage(
			(string)$r->l->t(
				'An administrator revoked your vault key and deleted %d emergency contact(s). Add them again once your vault is set up.',
				[$clearedCount]
			)
		);
		return true;
	}//end renderEmergencyAccessCleared()

	/**
	 * Accept the parameter names the services actually send.
	 *
	 * The share-request and group-member services notify with camelCase keys
	 * (`secretName`, `requesterId`, `sourceSecretId`, `groupId`), while the
	 * renderers read snake_case. Both notifications therefore showed "a user"
	 * and "a secret" and carried no link (#747). Each camelCase key gains its
	 * snake_case twin, and a key whose meaning differs is mapped by name. A
	 * key already present is never overwritten. Applied per subject, because
	 * only where the recipient is the owner does a secret id name a secret
	 * in the recipient's own vault.
	 *
	 * @param array<string,mixed>  $params  The raw subject parameters
	 * @param array<string,string> $aliases camelCase key => snake_case key, where they differ
	 *
	 * @return array<string,mixed> The parameters with both spellings
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-share-request-recipient-initiated
	 */
	private static function normaliseParams(array $params, array $aliases): array {
		foreach ($params as $key => $value) {
			$snake = $aliases[$key] ?? strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', (string)$key));
			if ($snake !== $key && array_key_exists($snake, $params) === false) {
				$params[$snake] = $value;
			}
		}

		return $params;
	}//end normaliseParams()

	/**
	 * Approve and deny actions on a share request.
	 *
	 * Approving needs the owner's unlocked vault, because the browser
	 * encrypts the copy for the new recipient, so Approve opens the approval
	 * page in Keepiq. Denying needs no key, so Deny calls the API directly.
	 *
	 * @param SubjectRendering $r The notification being prepared and its translator
	 * @param array<string,mixed> $params The normalised subject parameters
	 *
	 * @return void
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-share-request-recipient-initiated
	 */
	private function withShareRequestActions(SubjectRendering $r, array $params): void {
		$query = [
			'sourceSecretId' => (string)($params['secret_id'] ?? ''),
			'requesterId' => (string)($params['requester'] ?? ''),
			'targetUserId' => (string)($params['target_user_id'] ?? ''),
		];
		if (in_array('', $query, true) === true) {
			return;
		}

		$this->addActions(
			notification: $r->notification,
			l: $r->l,
			approvePage: 'approvals/share-request?' . http_build_query($query),
			denyApi: 'api/v1/share-requests/deny?' . http_build_query($query),
		);
	}//end withShareRequestActions()

	/**
	 * Approve and deny actions on a new group member of a group share.
	 *
	 * @param SubjectRendering $r The notification being prepared and its translator
	 * @param array<string,mixed> $params The normalised subject parameters
	 *
	 * @return void
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-new-group-member-owner-notification
	 */
	private function withGroupMemberActions(SubjectRendering $r, array $params): void {
		$groupShareId = (string)($params['group_share_id'] ?? '');
		$newMemberId = (string)($params['new_member_id'] ?? '');
		$secretId = (string)($params['secret_id'] ?? '');
		if ($groupShareId === '' || $newMemberId === '' || $secretId === '') {
			return;
		}

		$this->addActions(
			notification: $r->notification,
			l: $r->l,
			approvePage: 'approvals/group-member?' . http_build_query(
				['groupShareId' => $groupShareId, 'newMemberId' => $newMemberId, 'secretId' => $secretId]
			),
			denyApi: 'api/v1/group-shares/' . rawurlencode($groupShareId) . '/deny-new-member?'
				. http_build_query(['newMemberId' => $newMemberId]),
		);
	}//end withGroupMemberActions()

	/**
	 * Add a primary Approve action (a Keepiq page) and a Deny action (a POST).
	 *
	 * @param INotification $notification The notification to mutate
	 * @param IL10N $l The localisation helper
	 * @param string $approvePage The SPA path and query, relative to the app root
	 * @param string $denyApi The API path and query, relative to the app root
	 *
	 * @return void
	 */
	private function addActions(INotification $notification, IL10N $l, string $approvePage, string $denyApi): void {
		try {
			$appRoot = $this->url->linkToRoute(AppIdentity::APP_ID . '.dashboard.page');
		} catch (InvalidArgumentException) {
			return;
		}

		$approve = $notification->createAction();
		$approve->setLabel('approve')
			->setParsedLabel((string)$l->t('Approve'))
			->setLink($this->url->getAbsoluteURL($appRoot . $approvePage), 'WEB')
			->setPrimary(true);
		$notification->addParsedAction($approve);

		$deny = $notification->createAction();
		$deny->setLabel('deny')
			->setParsedLabel((string)$l->t('Deny'))
			->setLink($this->url->getAbsoluteURL($appRoot . $denyApi), 'POST')
			->setPrimary(false);
		$notification->addParsedAction($deny);
	}//end addActions()

	/**
	 * Link a notification to a page of the app.
	 *
	 * @param INotification $notification The notification to mutate
	 * @param string $path The app path, without a leading slash
	 *
	 * @return void
	 */
	private function withAppLink(INotification $notification, string $path): void {
		try {
			$route = $this->url->linkToRoute(AppIdentity::APP_ID . '.dashboard.page') . $path;
			$notification->setLink($this->url->getAbsoluteURL($route));
		} catch (InvalidArgumentException) {
			// The link is optional; the notification still says what happened.
		}
	}//end withAppLink()

	/**
	 * Attach a deep-link to the affected secret, when the params include one.
	 *
	 * @param INotification $notification The notification to mutate
	 * @param array<string,mixed> $params The subject parameters
	 *
	 * @return void
	 */
	private function withSecretLink(INotification $notification, array $params): void {
		$secretId = (string)($params['secret_id'] ?? '');
		if ($secretId === '') {
			return;
		}

		try {
			/* Route names are namespaced by the app id, so this must be built
			   FROM the id rather than spelled out. It read
			   'keepiq.dashboard.page' as a literal, which is correct only
			   for as long as APP_ID happens to equal 'keepiq' — the next
			   rename would move the route and leave the literal behind. The
			   catch below then swallows the resulting exception, so every
			   secret deep-link would quietly stop appearing with nothing
			   logged: exactly the silent-failure shape this app id rename
			   was full of. */
			/* A path, not the retired '#/secrets/' hash form — the SPA's
			   createWebHistory router never reads the fragment. The route is
			   gated, so the click lands on the lock screen with this path as
			   returnUrl and resumes here after unlock. */
			$route = $this->url->linkToRoute(AppIdentity::APP_ID . '.dashboard.page')
				. 'secrets/' . $secretId;
			$notification->setLink($this->url->getAbsoluteURL($route));
		} catch (InvalidArgumentException) {
			/* Deliberately swallowed: the link is optional and a notification
			   without one is still useful. Worth knowing that this catch is
			   what made the hardcoded route above dangerous — an unresolvable
			   route produced no link, no error and no log. Deriving the name
			   from APP_ID removes the way that actually happened; if a
			   further failure mode turns up, this is where to add logging,
			   which needs a logger injected into the constructor. */
		}
	}//end withSecretLink()

	/**
	 * Attach a link to the Keepiq section of the Nextcloud admin settings, at an element of it when given.
	 *
	 * @param INotification $notification The notification to mutate
	 * @param string $fragment The id of the element to land on, or '' for the top
	 *
	 * @return void
	 */
	private function withAdminSectionLink(INotification $notification, string $fragment = ''): void {
		$link = $this->url->getAbsoluteURL(
			$this->url->linkToRoute('settings.AdminSettings.index', ['section' => AppIdentity::APP_ID])
		);
		if ($fragment !== '') {
			$link .= '#' . rawurlencode($fragment);
		}

		$notification->setLink($link);
	}//end withAdminSectionLink()
}//end class
