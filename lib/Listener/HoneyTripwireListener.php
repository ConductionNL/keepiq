<?php

/**
 * Keepiq Honey Tripwire Listener
 *
 * The single central wiring point of the honey tripwire
 * (honey-credentials §3.1 / D1): subscribes to the typed AuditEvent
 * bus and checks every server-observable secret access — UI reveal,
 * machine-API retrieval, anonymous link access, and share-recipient
 * copy reads — against the honey flags. Fail-soft by contract: a
 * tripwire failure never blocks or delays the observed access.
 *
 * @category Listener
 * @package  OCA\Keepiq\Listener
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

namespace OCA\Keepiq\Listener;

use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Kernel\Contracts\HoneyTripwireServiceInterface;
use OCA\Keepiq\Kernel\Contracts\ShareRowJudgeInterface;
use OCA\Keepiq\Service\HoneyAccess;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Central honey tripwire on the typed audit stream.
 *
 * @implements IEventListener<AuditEvent>
 */
class HoneyTripwireListener implements IEventListener {
	/**
	 * Constructor for HoneyTripwireListener.
	 *
	 * @param HoneyTripwireServiceInterface $honeyService The honey tripwire service
	 * @param LinkShareMapper $linkShareMapper Link → secret resolution
	 * @param ShareRowJudgeInterface $rowJudge Judged share rows (ShareRowJudge); every lookup of a share row goes through it
	 * @param IRequest $request IP/user-agent source
	 * @param LoggerInterface $logger The logger
	 *
	 * @return void
	 */
	public function __construct(
		private HoneyTripwireServiceInterface $honeyService,
		private LinkShareMapper $linkShareMapper,
		private ShareRowJudgeInterface $rowJudge,
		private IRequest $request,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Inspect a dispatched audit event for honey hits (fail-soft).
	 *
	 * Channel derivation (D2): secret.read → ui (a share-recipient
	 * copy read pivots to the flagged SOURCE and reports share);
	 * application.secret_retrieved → machine_api;
	 * link_share.accessed → link (resolved through the link row).
	 *
	 * @param Event $event The dispatched event
	 *
	 * @return void
	 *
	 * @spec openspec/specs/honey-credentials/spec.md#requirement-any-access-to-a-honey-secret-raises-a-high-severity-alert
	 */
	public function handle(Event $event): void {
		if ($event instanceof AuditEvent === false) {
			return;
		}

		try {
			$this->trip(event: $event);
		} catch (Throwable $exception) {
			// Fail-soft: the tripwire never breaks the observed access.
			$this->logger->error(
				'Keepiq: honey tripwire failed: ' . $exception->getMessage(),
				['app' => 'keepiq']
			);
		}//end try
	}//end handle()

	/**
	 * Remote address of the observed access, or null when it is unavailable.
	 *
	 * @return string|null
	 */
	private function resolveRemoteIp(): ?string {
		$remoteAddress = $this->request->getRemoteAddress();
		if ($remoteAddress === '') {
			return null;
		}

		return $remoteAddress;
	}//end resolveRemoteIp()

	/**
	 * Truncated user agent of the observed access, or null when it is unavailable.
	 *
	 * @return string|null
	 */
	private function resolveUserAgent(): ?string {
		$userAgent = $this->request->getHeader('User-Agent');
		if ($userAgent === '') {
			return null;
		}

		return substr($userAgent, 0, 512);
	}//end resolveUserAgent()

	/**
	 * Route one audit event onto the honey channel it belongs to.
	 *
	 * @param AuditEvent $event The dispatched audit event
	 *
	 * @return void
	 */
	private function trip(AuditEvent $event): void {
		$route = $event->getEventType() . '|' . $event->getObjectType();

		match ($route) {
			AuditEventTypes::SECRET_READ . '|secret' => $this->tripSecretRead(event: $event),
			AuditEventTypes::APPLICATION_SECRET_RETRIEVED . '|secret' => $this->raise(
				event: $event,
				target: ['machine_api', (string)$event->getObjectId()]
			),
			AuditEventTypes::LINK_SHARE_ACCESSED . '|link_share' => $this->tripLinkAccess(event: $event),
			default => null,
		};
	}//end trip()

	/**
	 * A link-share access trips the wire of the secret the link resolves to.
	 *
	 * @param AuditEvent $event The access event
	 *
	 * @return void
	 */
	private function tripLinkAccess(AuditEvent $event): void {
		$linkShare = $this->linkShareMapper->findById((string)$event->getObjectId());
		$this->raise(event: $event, target: ['link', $linkShare->getSecretId()]);
	}//end tripLinkAccess()

	/**
	 * A UI secret read; an unflagged one may still be a share-recipient copy.
	 *
	 * @param AuditEvent $event The read event
	 *
	 * @return void
	 */
	private function tripSecretRead(AuditEvent $event): void {
		$secretId = (string)$event->getObjectId();
		if ($this->raise(event: $event, target: ['ui', $secretId]) === false) {
			// Not flagged directly: a copy read trips its flagged SOURCE.
			$this->tripSourceOfCopy(event: $event, copySecretId: $secretId);
		}
	}//end tripSecretRead()

	/**
	 * Raise the honey alert for one access.
	 *
	 * @param AuditEvent $event The audit event the access came from
	 * @param array{0: string, 1: string} $target Channel and the secret id to check
	 *
	 * @return bool Whether the secret was flagged
	 */
	private function raise(AuditEvent $event, array $target): bool {
		return $this->honeyService->raiseAlert(
			access: new HoneyAccess(
				secretId: $target[1],
				accessorType: $event->getActorType(),
				accessorId: $event->getActorId(),
				channel: $target[0],
				remoteIp: $this->resolveRemoteIp(),
				userAgent: $this->resolveUserAgent(),
			)
		);
	}//end raise()

	/**
	 * A read of a share-recipient COPY trips the wire of its flagged
	 * source secret (channel: share). Only a trusted share row
	 * (ShareRowJudge) makes the read secret a copy: a read of a secret a
	 * held-back row names trips nothing on that row's source.
	 *
	 * @param AuditEvent $event The read event
	 * @param string $copySecretId The read (possibly copy) secret id
	 *
	 * @return void
	 */
	private function tripSourceOfCopy(AuditEvent $event, string $copySecretId): void {
		$shareTarget = $this->rowJudge->forCopyId(copyId: $copySecretId)->trustedRow();
		if ($shareTarget === null) {
			return;
		}

		$this->raise(event: $event, target: ['share', $shareTarget->getSourceSecretId()]);
	}//end tripSourceOfCopy()
}//end class
