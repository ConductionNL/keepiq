<?php

/**
 * Keepiq HandoverNotifier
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

use OCA\Keepiq\Kernel\AppIdentity;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Renders the staff notifications about client handovers: shown, confirmed,
 * not confirmed after 48 hours, key unavailable, throttled reveals, rotation
 * requests and incidents, and audit gaps. Names, labels and times only.
 *
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-are-told-when-an-item-is-shown-and-when-it-is-confirmed-req-hst-003
 */
class HandoverNotifier implements INotifier {
	/**
	 * Subject => [English source with %1$s.. placeholders, parameter keys, route].
	 *
	 * @var array<string, array{0: string, 1: array<int, string>, 2: string}>
	 */
	public const SUBJECTS = [
		'handover_shown' => ['%1$s of %2$s showed "%3$s".', ['contact', 'client', 'label'], 'handovers'],
		'handover_confirmed' => ['%1$s of %2$s confirmed "%3$s" is stored.', ['contact', 'client', 'label'], 'handovers'],
		'handover_unconfirmed' => ['"%1$s" for %2$s was shown 48 hours ago and is not confirmed yet.', ['label', 'client'], 'handovers'],
		'handover_key_unavailable' => ['"%1$s" for %2$s can no longer be opened. Send it again.', ['label', 'client'], 'handovers'],
		'handover_reveal_throttled' => ['Repeated attempts to show "%1$s" for %2$s were stopped.', ['label', 'client'], 'handovers'],
		'rotation_requested' => ['%1$s of %2$s asks for a new "%3$s" (%4$s).', ['contact', 'client', 'label', 'reference'], 'rotation-requests'],
		'rotation_incident' => ['Incident: %1$s of %2$s suspects misuse of "%3$s" (%4$s).', ['contact', 'client', 'label', 'reference'], 'rotation-requests'],
		'handover_audit_gap' => ['%1$s handover item(s) miss an audit entry: %2$s', ['count', 'items'], 'handovers'],
	];

	/**
	 * Constructor.
	 *
	 * @param IFactory      $l10nFactory The translator factory
	 * @param IURLGenerator $url         The URL generator
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $url,
	) {
	}//end __construct()

	/**
	 * The notifier id.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-are-told-when-an-item-is-shown-and-when-it-is-confirmed-req-hst-003
	 */
	public function getID(): string {
		return AppIdentity::APP_ID . '_handover';
	}//end getID()

	/**
	 * The notifier name.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-are-told-when-an-item-is-shown-and-when-it-is-confirmed-req-hst-003
	 */
	public function getName(): string {
		return $this->l10nFactory->get(AppIdentity::APP_ID)->t('Client handovers');
	}//end getName()

	/**
	 * Render a handover notification.
	 *
	 * @param INotification $notification The notification
	 * @param string        $languageCode The language
	 *
	 * @return INotification
	 *
	 * @throws UnknownNotificationException For any other notification
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-are-told-when-an-item-is-shown-and-when-it-is-confirmed-req-hst-003
	 */
	public function prepare(INotification $notification, string $languageCode): INotification {
		$subject = $notification->getSubject();
		if ($notification->getApp() !== AppIdentity::APP_ID || isset(self::SUBJECTS[$subject]) === false) {
			throw new UnknownNotificationException();
		}

		[$text, $keys, $route] = self::SUBJECTS[$subject];
		$params = $notification->getSubjectParameters();
		$values = array_map(static fn (string $key): string => (string)($params[$key] ?? ''), $keys);
		$l10n   = $this->l10nFactory->get(AppIdentity::APP_ID, $languageCode);

		$notification->setParsedSubject($l10n->t($text, $values));
		$notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath(AppIdentity::APP_ID, 'app.svg')));
		$notification->setLink($this->url->linkToRouteAbsolute('keepiq.dashboard.page') . $route);

		return $notification;
	}//end prepare()
}//end class
