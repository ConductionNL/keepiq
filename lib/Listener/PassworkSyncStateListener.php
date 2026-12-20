<?php

/**
 * Keepiq Passwork Sync State Listener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tells the keepiq SPA page whether the viewer is a Passwork sync owner, so
 * only an owner sees Sync Passwork without a request on every page load.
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

use OCA\Keepiq\Service\Passwork\PassworkSyncSettings;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserSession;

/**
 * Provides the `passworkSyncOwner` initial state on the keepiq index page.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
 */
class PassworkSyncStateListener implements IEventListener {
	/**
	 * Constructor.
	 *
	 * @param IInitialState        $initialState The initial state service
	 * @param IUserSession         $userSession  The user session
	 * @param PassworkSyncSettings $settings     Who may run the Passwork sync
	 */
	public function __construct(
		private readonly IInitialState $initialState,
		private readonly IUserSession $userSession,
		private readonly PassworkSyncSettings $settings,
	) {
	}//end __construct()

	/**
	 * Provide the flag on the keepiq index page of a logged-in user.
	 *
	 * @param Event $event The event
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
	 */
	public function handle(Event $event): void {
		if ((new KeepiqPage())->isRendered(event: $event) === true) {
			$this->provideOwnerFlag();
		}
	}//end handle()

	/**
	 * Whether the caller is a sync owner, as the `passworkSyncOwner` initial state.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
	 */
	private function provideOwnerFlag(): void {
		$uid = (string) $this->userSession->getUser()?->getUID();
		$this->initialState->provideInitialState('passworkSyncOwner', $this->settings->isSyncOwner(uid: $uid));
	}//end provideOwnerFlag()
}//end class
