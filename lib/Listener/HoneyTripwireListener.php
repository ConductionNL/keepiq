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
			$this->trip(event: $event, origin: ['remoteIp' => $this->resolveRemoteIp(), 'userAgent' => $this->resolveUserAgent()]);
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
	 * @param AuditEvent                                       $event  The dispatched audit event
	 * @param array{remoteIp: string|null, userAgent: string|null} $origin Remote address and user agent of the access
	 *
	 * @return void
	 */
	private function trip(AuditEvent $event, array $origin): void {
		match ($this->channelOf(event: $event)) {
			'ui' => $this->tripRead(event: $event, origin: $origin),
			'machine_api' => $this->honeyService->raiseAlert(
				access: $this->accessFrom(event: $event, facts: ['secretId' => (string)$event->getObjectId(), 'channel' => 'machine_api'] + $origin)
			),
			'link' => $this->honeyService->raiseAlert(
				access: $this->accessFrom(event: $event, facts: ['secretId' => $this->linkSecretId(event: $event), 'channel' => 'link'] + $origin)
			),
			default => null,
		};
	}//end trip()

	/**
	 * The secret behind the link share an event names.
	 *
	 * @param AuditEvent $event The link-share access event
	 *
	 * @return string|null
	 */
	private function linkSecretId(AuditEvent $event): ?string {
		return $this->linkShareMapper->findById((string)$event->getObjectId())->getSecretId();
	}//end linkSecretId()

	/**
	 * The honey channel an event belongs to, or null when it is none.
	 *
	 * @param AuditEvent $event The dispatched audit event
	 *
	 * @return string|null
	 */
	private function channelOf(AuditEvent $event): ?string {
		$channels = [
			AuditEventTypes::SECRET_READ => ['secret', 'ui'],
			AuditEventTypes::APPLICATION_SECRET_RETRIEVED => ['secret', 'machine_api'],
			AuditEventTypes::LINK_SHARE_ACCESSED => ['link_share', 'link'],
		];
		[$objectType, $channel] = ($channels[$event->getEventType()] ?? [null, null]);
		if ($objectType !== $event->getObjectType()) {
			return null;
		}

		return $channel;
	}//end channelOf()

	/**
	 * A direct secret read; a share-copy read trips its flagged source.
	 *
	 * @param AuditEvent $event  The read event
	 * @param array      $origin Remote address and user agent
	 *
	 * @return void
	 */
	private function tripRead(AuditEvent $event, array $origin): void {
		$secretId = (string)$event->getObjectId();
		$hit = $this->honeyService->raiseAlert(
			access: $this->accessFrom(event: $event, facts: ['secretId' => $secretId, 'channel' => 'ui'] + $origin)
		);
		if ($hit === false) {
			// Not flagged directly: a share-recipient copy read
			// trips the wire of its flagged SOURCE secret.
			$this->tripSourceOfCopy(event: $event, copySecretId: $secretId, remoteIp: $origin['remoteIp'], userAgent: $origin['userAgent']);
		}
	}//end tripRead()

	/**
	 * The observed access of an event, for the secret and channel in facts.
	 *
	 * @param AuditEvent $event The audit event naming the accessor
	 * @param array      $facts secretId, channel, remoteIp and userAgent
	 *
	 * @return HoneyAccess
	 */
	private function accessFrom(AuditEvent $event, array $facts): HoneyAccess {
		return new HoneyAccess(
			secretId: $facts['secretId'],
			accessorType: $event->getActorType(),
			accessorId: $event->getActorId(),
			channel: $facts['channel'],
			remoteIp: $facts['remoteIp'],
			userAgent: $facts['userAgent'],
		);
	}//end accessFrom()

	/**
	 * A read of a share-recipient COPY trips the wire of its flagged
	 * source secret (channel: share). Only a trusted share row
	 * (ShareRowJudge) makes the read secret a copy: a read of a secret a
	 * held-back row names trips nothing on that row's source.
	 *
	 * @param AuditEvent $event The read event
	 * @param string $copySecretId The read (possibly copy) secret id
	 * @param string|null $remoteIp Remote address
	 * @param string|null $userAgent User agent
	 *
	 * @return void
	 */
	private function tripSourceOfCopy(AuditEvent $event, string $copySecretId, ?string $remoteIp, ?string $userAgent): void {
		$shareTarget = $this->rowJudge->forCopyId(copyId: $copySecretId)->trustedRow();
		if ($shareTarget === null) {
			return;
		}

		$this->honeyService->raiseAlert(
			access: new HoneyAccess(
				secretId: $shareTarget->getSourceSecretId(),
				accessorType: $event->getActorType(),
				accessorId: $event->getActorId(),
				channel: 'share',
				remoteIp: $remoteIp,
				userAgent: $userAgent,
			)
		);
	}//end tripSourceOfCopy()
}//end class
