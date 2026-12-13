<?php

/**
 * Keepiq handover notification subjects
 *
 * Renders the staff notifications of client handovers: an item was shown or
 * confirmed, an item is still not confirmed after 48 hours, a reveal was
 * throttled, an item's key could not be opened, a client asked for rotation
 * or reported misuse, and the nightly reconciliation found a gap. They name
 * the client, the contact, the item label and the time; never a value.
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

use InvalidArgumentException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCP\IURLGenerator;

/**
 * The handover family of notification subjects.
 *
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-are-told-when-an-item-is-shown-and-when-it-is-confirmed-req-hst-003
 */
final class HandoverSubjects {
	/**
	 * Every subject this renderer owns.
	 *
	 * @var array<int, string>
	 */
	public const SUBJECTS = [
		'handover_shown',
		'handover_confirmed',
		'handover_unconfirmed',
		'handover_reveal_throttled',
		'handover_key_unavailable',
		'rotation_requested',
		'rotation_incident',
		'handover_audit_gap',
	];

	/**
	 * Constructor.
	 *
	 * @param IURLGenerator $url The URL generator
	 */
	public function __construct(
		private IURLGenerator $url,
	) {
	}//end __construct()

	/**
	 * Render the subject when it is a handover subject.
	 *
	 * @param SubjectRendering $r The notification, its subject, parameters and translator
	 *
	 * @return bool True when this renderer recognised the subject
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-are-told-when-an-item-is-shown-and-when-it-is-confirmed-req-hst-003
	 */
	public function render(SubjectRendering $r): bool {
		if (in_array($r->subject, self::SUBJECTS, true) === false) {
			return false;
		}

		$label   = (string)($r->params['label'] ?? '');
		$client  = (string)($r->params['client'] ?? '');
		$contact = (string)($r->params['contact'] ?? '');
		[$subject, $message, $path] = match ($r->subject) {
			'handover_shown' => [
				$r->l->t('A handover was shown'),
				$r->l->t('%1$s of %2$s showed "%3$s".', [$contact, $client, $label]),
				'handovers',
			],
			'handover_confirmed' => [
				$r->l->t('A handover was confirmed'),
				$r->l->t('%1$s of %2$s confirmed "%3$s".', [$contact, $client, $label]),
				'handovers',
			],
			'handover_unconfirmed' => [
				$r->l->t('A handover is not confirmed yet'),
				$r->l->t('%1$s of %2$s showed "%3$s" 48 hours ago and has not confirmed it.', [$contact, $client, $label]),
				'handovers',
			],
			'handover_reveal_throttled' => [
				$r->l->t('Repeated reveal attempts'),
				$r->l->t('"%1$s" for %2$s was tried too often. Check with the client and revoke it if needed.', [$label, $client]),
				'handovers',
			],
			'handover_key_unavailable' => [
				$r->l->t('A handover could not be opened'),
				$r->l->t('"%1$s" for %2$s could not be opened and has expired. Send it again from the vault.', [$label, $client]),
				'handovers',
			],
			'rotation_requested' => [
				$r->l->t('Rotation requested'),
				$r->l->t('%1$s of %2$s asks for a new "%3$s" (%4$s).', [$contact, $client, $label, (string)($r->params['reference'] ?? '')]),
				'handovers/rotation/' . $r->notification->getObjectId(),
			],
			'rotation_incident' => [
				$r->l->t('Suspected misuse reported'),
				$r->l->t(
					'%1$s of %2$s suspects misuse of "%3$s" (%4$s). Treat it as an incident.',
					[$contact, $client, $label, (string)($r->params['reference'] ?? '')]
				),
				'handovers/rotation/' . $r->notification->getObjectId(),
			],
			'handover_audit_gap' => [
				$r->l->t('Handover audit entries are missing'),
				$r->l->t(
					'%1$s handover item(s) changed without an audit entry: %2$s',
					[(string)($r->params['count'] ?? ''), (string)($r->params['itemIds'] ?? '')]
				),
				'handovers',
			],
		};

		$r->notification->setParsedSubject((string)$subject);
		$r->notification->setParsedMessage((string)$message);
		$this->link(r: $r, path: $path);

		return true;
	}//end render()

	/**
	 * Link to the staff page in keepiq.
	 *
	 * @param SubjectRendering $r    The rendering
	 * @param string           $path The SPA path
	 *
	 * @return void
	 */
	private function link(SubjectRendering $r, string $path): void {
		try {
			$route = $this->url->linkToRoute(AppIdentity::APP_ID . '.dashboard.page') . $path;
			$r->notification->setLink($this->url->getAbsoluteURL($route));
		} catch (InvalidArgumentException) {
			// The link is optional; the notification is useful without it.
		}
	}//end link()
}//end class
