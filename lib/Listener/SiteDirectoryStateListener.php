<?php

/**
 * Keepiq Site Directory State Listener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tells the keepiq SPA page whether the administrator switched the site
 * directory on, so the password health report asks for the directory copy
 * only when there is one, instead of answering every user a 404 while it is
 * off (the default).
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
 * @spec openspec/specs/health-site-checks/spec.md#requirement-the-site-directory-is-fetched-whole-and-taught-nothing
 */

declare(strict_types=1);

namespace OCA\Keepiq\Listener;

use OCA\Keepiq\Service\SiteDirectoryService;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Provides the `siteDirectoryEnabled` initial state on the keepiq page.
 *
 * @template-implements IEventListener<Event>
 */
class SiteDirectoryStateListener implements IEventListener {
	/**
	 * Constructor.
	 *
	 * @param IInitialState        $initialState The initial state service
	 * @param SiteDirectoryService $directory    The site directory switch
	 */
	public function __construct(
		private readonly IInitialState $initialState,
		private readonly SiteDirectoryService $directory,
	) {
	}//end __construct()

	/**
	 * Provide the switch on the keepiq index page of a logged-in user.
	 *
	 * @param Event $event The event
	 *
	 * @return void
	 *
	 * @spec openspec/specs/health-site-checks/spec.md#requirement-the-site-directory-is-fetched-whole-and-taught-nothing
	 */
	public function handle(Event $event): void {
		if ((new KeepiqPage())->isRendered(event: $event) === true) {
			$this->initialState->provideInitialState('siteDirectoryEnabled', $this->directory->isEnabled());
		}
	}//end handle()
}//end class
