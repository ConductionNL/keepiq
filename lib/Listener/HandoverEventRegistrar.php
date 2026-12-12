<?php

/**
 * Keepiq HandoverEventRegistrar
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
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * Wires the client handover listeners.
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
 */
final class HandoverEventRegistrar {
	/**
	 * Register the listeners.
	 *
	 * @param IRegistrationContext $context The registration context
	 *
	 * @return void
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(PortalSubjectForgottenEvent::class, PortalSubjectForgottenListener::class);
	}//end register()
}//end class
