<?php

/**
 * Keepiq PortalSubjectForgottenListener
 *
 * When portaliq deletes a portal account it dispatches
 * PortalSubjectForgottenEvent; keepiq then anonymises that subject's names
 * on handovers, items and rotation requests (handover-hardening D4).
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
 * Anonymises a deleted portal account on handover rows.
 *
 * @template-implements IEventListener<PortalSubjectForgottenEvent>
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
 */
class PortalSubjectForgottenListener implements IEventListener {
	/**
	 * Constructor.
	 *
	 * @param HandoverRetention $retention The retention service
	 * @param LoggerInterface   $logger    The logger
	 */
	public function __construct(
		private HandoverRetention $retention,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Anonymise the subject. Never throws into the dispatching app.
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
			$this->retention->anonymise(subjectRef: $event->getSubjectRef());
		} catch (Throwable $exception) {
			$this->logger->error('Keepiq: anonymising a forgotten portal subject failed', ['app' => 'keepiq', 'exception' => $exception]);
		}
	}//end handle()
}//end class
