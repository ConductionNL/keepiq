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

		[$subject, $message, $path] = $this->texts(r: $r);
		$r->notification->setParsedSubject((string)$subject);
		$r->notification->setParsedMessage((string)$message);
		$this->link(r: $r, path: $path);

		return true;
	}//end render()

	/**
	 * The subject, the message and the SPA path of one subject.
	 *
	 * @param SubjectRendering $r The rendering
	 *
	 * @return array{0: string, 1: string, 2: string} The subject, the message and the path
	 */
	private function texts(SubjectRendering $r): array {
		return match ($r->subject) {
			'handover_shown' => $this->shown(r: $r),
			'handover_confirmed' => $this->confirmed(r: $r),
			'handover_unconfirmed' => $this->unconfirmed(r: $r),
			'handover_reveal_throttled' => $this->revealThrottled(r: $r),
			'handover_key_unavailable' => $this->keyUnavailable(r: $r),
			'rotation_requested' => $this->rotationRequested(r: $r),
			'rotation_incident' => $this->rotationIncident(r: $r),
			'handover_audit_gap' => $this->auditGap(r: $r),
		};
	}//end texts()

	/**
	 * One text parameter of the notification, as a string.
	 *
	 * @param SubjectRendering $r   The rendering
	 * @param string           $key The parameter name
	 *
	 * @return string The parameter, or an empty string
	 */
	private function param(SubjectRendering $r, string $key): string {
		return (string)($r->params[$key] ?? '');
	}//end param()

	/**
	 * The contact, the client and the label of a handover, in message order.
	 *
	 * @param SubjectRendering $r The rendering
	 *
	 * @return array<int, string> The three parameters
	 */
	private function whoArgs(SubjectRendering $r): array {
		return [$this->param(r: $r, key: 'contact'), $this->param(r: $r, key: 'client'), $this->param(r: $r, key: 'label')];
	}//end whoArgs()

	/**
	 * The contact, the client, the label and the reference of a rotation, in message order.
	 *
	 * @param SubjectRendering $r The rendering
	 *
	 * @return array<int, string> The four parameters
	 */
	private function rotationArgs(SubjectRendering $r): array {
		return [...$this->whoArgs(r: $r), $this->param(r: $r, key: 'reference')];
	}//end rotationArgs()

	/**
	 * The label and the client of a handover, in message order.
	 *
	 * @param SubjectRendering $r The rendering
	 *
	 * @return array<int, string> The two parameters
	 */
	private function labelArgs(SubjectRendering $r): array {
		return [$this->param(r: $r, key: 'label'), $this->param(r: $r, key: 'client')];
	}//end labelArgs()

	/**
	 * The count and the item ids of an audit gap, in message order.
	 *
	 * @param SubjectRendering $r The rendering
	 *
	 * @return array<int, string> The two parameters
	 */
	private function gapArgs(SubjectRendering $r): array {
		return [$this->param(r: $r, key: 'count'), $this->param(r: $r, key: 'itemIds')];
	}//end gapArgs()

	/**
	 * A handover was shown.
	 *
	 * @param SubjectRendering $r The rendering
	 *
	 * @return array{0: string, 1: string, 2: string} The subject, the message and the path
	 */
	private function shown(SubjectRendering $r): array {
		return [
			(string)$r->l->t('A handover was shown'),
			(string)$r->l->t('%1$s of %2$s showed "%3$s".', $this->whoArgs(r: $r)),
			'handovers',
		];
	}//end shown()

	/**
	 * A handover was confirmed.
	 *
	 * @param SubjectRendering $r The rendering
	 *
	 * @return array{0: string, 1: string, 2: string} The subject, the message and the path
	 */
	private function confirmed(SubjectRendering $r): array {
		return [
			(string)$r->l->t('A handover was confirmed'),
			(string)$r->l->t('%1$s of %2$s confirmed "%3$s".', $this->whoArgs(r: $r)),
			'handovers',
		];
	}//end confirmed()

	/**
	 * A handover is not confirmed after 48 hours.
	 *
	 * @param SubjectRendering $r The rendering
	 *
	 * @return array{0: string, 1: string, 2: string} The subject, the message and the path
	 */
	private function unconfirmed(SubjectRendering $r): array {
		return [
			(string)$r->l->t('A handover is not confirmed yet'),
			(string)$r->l->t('%1$s of %2$s showed "%3$s" 48 hours ago and has not confirmed it.', $this->whoArgs(r: $r)),
			'handovers',
		];
	}//end unconfirmed()

	/**
	 * A handover was revealed too often.
	 *
	 * @param SubjectRendering $r The rendering
	 *
	 * @return array{0: string, 1: string, 2: string} The subject, the message and the path
	 */
	private function revealThrottled(SubjectRendering $r): array {
		return [
			(string)$r->l->t('Repeated reveal attempts'),
			(string)$r->l->t('"%1$s" for %2$s was tried too often. Check with the client and revoke it if needed.', $this->labelArgs(r: $r)),
			'handovers',
		];
	}//end revealThrottled()

	/**
	 * A handover could not be opened.
	 *
	 * @param SubjectRendering $r The rendering
	 *
	 * @return array{0: string, 1: string, 2: string} The subject, the message and the path
	 */
	private function keyUnavailable(SubjectRendering $r): array {
		return [
			(string)$r->l->t('A handover could not be opened'),
			(string)$r->l->t('"%1$s" for %2$s could not be opened and has expired. Send it again from the vault.', $this->labelArgs(r: $r)),
			'handovers',
		];
	}//end keyUnavailable()

	/**
	 * A client asks for a rotation.
	 *
	 * @param SubjectRendering $r The rendering
	 *
	 * @return array{0: string, 1: string, 2: string} The subject, the message and the path
	 */
	private function rotationRequested(SubjectRendering $r): array {
		return [
			(string)$r->l->t('Rotation requested'),
			(string)$r->l->t('%1$s of %2$s asks for a new "%3$s" (%4$s).', $this->rotationArgs(r: $r)),
			'handovers/rotation/' . $r->notification->getObjectId(),
		];
	}//end rotationRequested()

	/**
	 * A client reports suspected misuse.
	 *
	 * @param SubjectRendering $r The rendering
	 *
	 * @return array{0: string, 1: string, 2: string} The subject, the message and the path
	 */
	private function rotationIncident(SubjectRendering $r): array {
		return [
			(string)$r->l->t('Suspected misuse reported'),
			(string)$r->l->t('%1$s of %2$s suspects misuse of "%3$s" (%4$s). Treat it as an incident.', $this->rotationArgs(r: $r)),
			'handovers/rotation/' . $r->notification->getObjectId(),
		];
	}//end rotationIncident()

	/**
	 * Handover items changed without an audit entry.
	 *
	 * @param SubjectRendering $r The rendering
	 *
	 * @return array{0: string, 1: string, 2: string} The subject, the message and the path
	 */
	private function auditGap(SubjectRendering $r): array {
		return [
			(string)$r->l->t('Handover audit entries are missing'),
			(string)$r->l->t('%1$s handover item(s) changed without an audit entry: %2$s', $this->gapArgs(r: $r)),
			'handovers',
		];
	}//end auditGap()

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
