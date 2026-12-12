<?php

/**
 * Keepiq HandoverNotices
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

use DateTime;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Event\Handover\PortalHandoverNoticeEvent;
use OCA\Keepiq\Kernel\AppIdentity;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Notification\IManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Notices about handovers. Clients get a portal notice (portaliq mails
 * them): it says that something waits, never what. Staff get Nextcloud
 * notifications naming the client, the contact, the label and the time,
 * never a value. A notice is fail-soft: it never undoes the change it reports.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-notices-say-that-something-waits-never-what-req-pho-010
 */
class HandoverNotices {
	public const OBJECT_ITEM = 'handover_item';
	public const OBJECT_REQUEST = 'rotation_request';

	/**
	 * Constructor.
	 *
	 * @param IEventDispatcher $dispatcher    The event dispatcher
	 * @param IManager         $notifications The notification manager
	 * @param LoggerInterface  $logger        The logger
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private IEventDispatcher $dispatcher,
		private IManager $notifications,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Tell the client portal that items wait for a handover's recipients.
	 *
	 * @param string             $kind     A PortalHandoverNoticeEvent kind
	 * @param Handover           $handover The handover
	 * @param integer            $waiting  The number of waiting items
	 * @param array<int, string> $refs     The subjects to tell, or [] for every recipient
	 *
	 * @return boolean Whether portaliq took the notice
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-notices-say-that-something-waits-never-what-req-pho-010
	 */
	public function portal(string $kind, Handover $handover, int $waiting, array $refs = []): bool {
		if ($refs === []) {
			$refs = array_values(array_filter(array_map(static fn (array $r): string => (string)($r['subjectRef'] ?? ''), $handover->getRecipientsList())));
		}

		$event = new PortalHandoverNoticeEvent(
			kind: $kind,
			clientOrganisationId: $handover->getClientOrganisationId(),
			environmentLabel: $handover->getEnvironmentLabel(),
			recipientRefs: $refs,
			waitingCount: $waiting,
			portalPath: 'credentials?environmentRef=' . rawurlencode($handover->getEnvironmentRef()),
		);
		try {
			$this->dispatcher->dispatchTyped($event);
		} catch (Throwable $exception) {
			$this->logger->warning('Keepiq: handover notice failed in a listener', ['app' => 'keepiq', 'exception' => $exception]);
			return false;
		}

		if ($event->isAcknowledged() === false) {
			$this->logger->warning('Keepiq: nobody delivered the handover notice ' . $kind . ' for handover ' . $handover->getId(), ['app' => 'keepiq']);
		}

		return $event->isAcknowledged();
	}//end portal()

	/**
	 * Send a staff member a Nextcloud notification.
	 *
	 * @param string               $uid      The staff uid
	 * @param string               $subject  The subject (rendered by HandoverNotifier)
	 * @param array<string, mixed> $params   Names, label and time; never a value
	 * @param string               $objectId The item or request id
	 * @param string               $object   self::OBJECT_ITEM or self::OBJECT_REQUEST
	 *
	 * @return void
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-are-told-when-an-item-is-shown-and-when-it-is-confirmed-req-hst-003
	 */
	public function staff(string $uid, string $subject, array $params, string $objectId, string $object = self::OBJECT_ITEM): void {
		if ($uid === '') {
			return;
		}

		try {
			$notification = $this->notifications->createNotification();
			$notification->setApp(AppIdentity::APP_ID)
				->setUser($uid)
				->setDateTime(new DateTime())
				->setObject($object, $objectId)
				->setSubject($subject, $params);
			$this->notifications->notify($notification);
		} catch (Throwable $exception) {
			$this->logger->warning('Keepiq: handover notification ' . $subject . ' not sent', ['app' => 'keepiq', 'exception' => $exception]);
		}
	}//end staff()
}//end class
