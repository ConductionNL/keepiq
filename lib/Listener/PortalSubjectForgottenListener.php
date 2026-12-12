<?php

/**
 * Keepiq PortalSubjectForgottenListener
 *
 * @category Listener
 * @package  OCA\Keepiq\Listener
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

namespace OCA\Keepiq\Listener;

use OCA\Keepiq\Event\Handover\PortalSubjectForgottenEvent;
use OCA\Keepiq\Service\Handover\HandoverRetention;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Anonymises a deleted portal account on handovers and in the audit.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
 */
class PortalSubjectForgottenListener implements IEventListener {
	/**
	 * Constructor.
	 *
	 * @param HandoverRetention $retention Forgets a subject
	 * @param LoggerInterface   $logger    The logger
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverRetention $retention,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Handle the event.
	 *
	 * @param Event $event The event
	 *
	 * @return void
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	public function handle(Event $event): void {
		if (($event instanceof PortalSubjectForgottenEvent) === false) {
			return;
		}

		try {
			$this->retention->forget(subjectRef: $event->getSubjectRef());
		} catch (Throwable $exception) {
			$this->logger->error('Keepiq: could not anonymise a deleted portal account on handovers', ['app' => 'keepiq', 'exception' => $exception]);
		}
	}//end handle()
}//end class
