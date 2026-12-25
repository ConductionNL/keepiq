<?php

/**
 * Keepiq PassworkCallProxy
 *
 * The narrow Passwork call proxy of passwork-sync design D2: a sync owner's
 * browser asks for one Passwork read, integriq makes the call.
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Passwork
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service\Passwork;

use OCA\Keepiq\Exception\PassworkSyncException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;

/**
 * Checks a Passwork read and hands it to integriq.
 *
 * The order is fixed: the caller must be a sync owner, the sync must not be
 * stopped, the request must be a read (design D2), and integriq must be
 * installed; only then is `ConnectionCallRequestedEvent` sent. Nothing of the
 * request or the answer is logged except the path template and the status
 * (REQ-PWS-003).
 */
class PassworkCallProxy {

	/**
	 * Integriq's cross-app connection command.
	 */
	public const EVENT_CLASS = 'OCA\\Integriq\\Event\\ConnectionCallRequestedEvent';

	/**
	 * The connection key Keepiq declares in lib/Settings/connections.json.
	 */
	public const CONNECTION = 'passwork';

	/**
	 * The header integriq forwards for this connection (`passHeaders`).
	 */
	public const MASTER_KEY_HEADER = 'X-Master-Key-Hash';

	/**
	 * Constructor.
	 *
	 * @param PassworkSyncSettings $settings   Sync owners and the stop flag.
	 * @param PassworkReadPaths    $readPaths  The D2 read-path check.
	 * @param IEventDispatcher     $dispatcher Sends the command to integriq.
	 * @param LoggerInterface      $logger     Gets the path template and the status, nothing else.
	 * @param string               $eventClass The command class; integriq's, replaced only by tests.
	 */
	public function __construct(
		private PassworkSyncSettings $settings,
		private PassworkReadPaths $readPaths,
		private IEventDispatcher $dispatcher,
		private LoggerInterface $logger,
		private string $eventClass=self::EVENT_CLASS,
	) {
	}//end __construct()

	/**
	 * Make one Passwork read for a sync owner.
	 *
	 * @param string                    $uid     The signed-in user.
	 * @param array<string, mixed>      $request `method`, `path`, `query`, `body` and `masterKeyHash`.
	 *
	 * @return array{status: int, body: mixed}|array{code: string, reason: string} Passwork's
	 *         status and body, or integriq's refusal.
	 *
	 * @throws PassworkSyncException 403 not a sync owner, 409 stopped, 400 not a read, 503 no integriq.
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
	 */
	public function call(string $uid, array $request): array {
		if ($this->settings->isSyncOwner(uid: $uid) === false) {
			throw new PassworkSyncException(message: 'Only a Passwork sync owner may call Passwork', status: 403, check: 'forbidden');
		}

		if ($this->settings->isStopped() === true) {
			throw new PassworkSyncException(message: 'The Passwork sync was stopped by an administrator', status: 409, check: 'stopped');
		}

		$method   = strtoupper(trim((string) ($request['method'] ?? 'GET')));
		$path     = (string) ($request['path'] ?? '');
		$body     = ($request['body'] ?? null);
		$template = $this->readPaths->templateFor(method: $method, path: $path, body: $body);

		if (class_exists($this->eventClass) === false || is_subclass_of($this->eventClass, Event::class) === false) {
			throw new PassworkSyncException(message: 'Integriq is not installed, so Passwork cannot be reached', status: 503, check: 'not-available');
		}

		$event = $this->event(method: $method, path: $path, request: $request);
		$this->dispatcher->dispatchTyped($event);

		return $this->answer(event: $event, method: $method, template: $template);
	}//end call()

	/**
	 * Build the integriq command.
	 *
	 * Arguments are positional on purpose: the headers argument is the last
	 * one, and an integriq release without it ignores the extra argument
	 * instead of failing on an unknown name.
	 *
	 * @param string               $method  The method.
	 * @param string               $path    The checked path.
	 * @param array<string, mixed> $request The proxy request.
	 *
	 * @return Event The event.
	 */
	private function event(string $method, string $path, array $request): Event {
		$query = ($request['query'] ?? []);
		if (is_array($query) === false) {
			$query = [];
		}

		$body = null;
		if ($method === 'POST') {
			$body = ($request['body'] ?? null);
		}

		$headers = [];
		$hash    = trim((string) ($request['masterKeyHash'] ?? ''));
		if ($hash !== '') {
			$headers[self::MASTER_KEY_HEADER] = $hash;
		}

		$class = $this->eventClass;
		return new $class(AppIdentity::APP_ID, self::CONNECTION, $method, $path, $query, $body, '', $headers);
	}//end event()

	/**
	 * Integriq's answer, logged by template and status only.
	 *
	 * @param Event  $event    The dispatched event.
	 * @param string $method   The method.
	 * @param string $template The path template.
	 *
	 * @return array{status: int, body: mixed}|array{code: string, reason: string}
	 *
	 * @throws PassworkSyncException 503 when no integriq listener answered.
	 */
	private function answer(Event $event, string $method, string $template): array {
		$handled = (method_exists($event, 'isHandled') === true && $event->isHandled() === true);
		if ($handled === false) {
			$this->log(method: $method, template: $template, outcome: 'not-available');
			throw new PassworkSyncException(message: 'Integriq did not answer the Passwork call', status: 503, check: 'not-available');
		}

		$refusal = self::refusalOf(event: $event);
		if (is_array($refusal) === true) {
			$code = (string) ($refusal['code'] ?? 'refused');
			$this->log(method: $method, template: $template, outcome: $code);
			return ['code' => $code, 'reason' => (string) ($refusal['reason'] ?? '')];
		}

		$result = self::resultOf(event: $event);
		$status = (int) ($result['status'] ?? 0);
		$this->log(method: $method, template: $template, outcome: (string) $status);

		return ['status' => $status, 'body' => ($result['body'] ?? null)];
	}//end answer()

	/**
	 * Integriq's refusal on the event, null when it set none or the event cannot carry one.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return mixed The refusal, an array when integriq refused the call.
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
	 */
	private static function refusalOf(Event $event): mixed {
		if (method_exists($event, 'getRefusal') === false) {
			return null;
		}

		return $event->getRefusal();
	}//end refusalOf()

	/**
	 * Integriq's result on the event, empty when the event cannot carry one.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return array<array-key, mixed> The result, with `status` and `body` when Passwork answered.
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
	 */
	private static function resultOf(Event $event): array {
		if (method_exists($event, 'getResult') === false) {
			return [];
		}

		return (array) $event->getResult();
	}//end resultOf()

	/**
	 * Log one call: method, path template and outcome, never a body, header or id.
	 *
	 * @param string $method   The method.
	 * @param string $template The path template.
	 * @param string $outcome  Passwork's status, or integriq's refusal code.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-nothing-from-passwork-is-written-outside-keepiqs-mapping-req-pws-003
	 */
	private function log(string $method, string $template, string $outcome): void {
		$this->logger->info(
			'Keepiq Passwork sync call',
			['method' => $method, 'path' => $template, 'outcome' => $outcome]
		);
	}//end log()
}//end class
