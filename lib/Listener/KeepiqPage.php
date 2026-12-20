<?php

/**
 * Keepiq Page.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tells whether a template event renders the keepiq SPA page for a logged-in
 * user, the page the initial-state listeners hand their state to.
 *
 * @category Listener
 * @package  OCA\Keepiq\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
 */

declare(strict_types=1);

namespace OCA\Keepiq\Listener;

use OCA\Keepiq\Kernel\AppIdentity;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\EventDispatcher\Event;

/**
 * The keepiq index page check shared by the initial-state listeners.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
 */
final class KeepiqPage {
	/**
	 * Whether the event renders keepiq's index page for a logged-in user.
	 *
	 * @param Event $event The event
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
	 */
	public function isRendered(Event $event): bool {
		if (($event instanceof BeforeTemplateRenderedEvent) === false || $event->isLoggedIn() === false) {
			return false;
		}

		$response = $event->getResponse();
		return $response->getApp() === AppIdentity::APP_ID && $response->getTemplateName() === 'index';
	}//end isRendered()
}//end class
