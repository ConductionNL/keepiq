<?php

/**
 * Tests for PassworkSyncStateListener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/passwork-sync/tasks.md#4.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Listener;

use OCA\Keepiq\Listener\PassworkSyncStateListener;
use OCA\Keepiq\Service\Passwork\PassworkSyncSettings;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Only the keepiq page of a logged-in user carries the sync-owner flag.
 */
final class PassworkSyncStateListenerTest extends TestCase {
	/**
	 * Run the listener on one page and return what it provided.
	 *
	 * @param string $app      The page's app
	 * @param bool   $loggedIn Whether a user is logged in
	 * @param bool   $owner    Whether that user is a sync owner
	 *
	 * @return array<string, mixed> The provided state.
	 */
	private function provided(string $app, bool $loggedIn, bool $owner): array {
		$provided     = [];
		$initialState = $this->createMock(originalClassName: IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(
			static function (string $key, mixed $data) use (&$provided): void {
				$provided[$key] = $data;
			}
		);
		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$settings = $this->createMock(originalClassName: PassworkSyncSettings::class);
		$settings->method('isSyncOwner')->willReturnCallback(static fn (string $uid): bool => $owner && $uid === 'alice');
		$response = $this->createMock(originalClassName: TemplateResponse::class);
		$response->method('getApp')->willReturn($app);
		$response->method('getTemplateName')->willReturn('index');
		$event = $this->createMock(originalClassName: BeforeTemplateRenderedEvent::class);
		$event->method('isLoggedIn')->willReturn($loggedIn);
		$event->method('getResponse')->willReturn($response);

		(new PassworkSyncStateListener(initialState: $initialState, userSession: $session, settings: $settings))->handle(event: $event);
		return $provided;
	}//end provided()

	/**
	 * The keepiq page says whether the viewer is a sync owner.
	 *
	 * @return void
	 */
	public function testTheKeepiqPageCarriesTheFlag(): void {
		$this->assertSame(expected: ['passworkSyncOwner' => true], actual: $this->provided(app: 'keepiq', loggedIn: true, owner: true));
		$this->assertSame(expected: ['passworkSyncOwner' => false], actual: $this->provided(app: 'keepiq', loggedIn: true, owner: false));
	}//end testTheKeepiqPageCarriesTheFlag()

	/**
	 * Another app's page and a public page get nothing.
	 *
	 * @return void
	 */
	public function testOtherPagesGetNothing(): void {
		$this->assertSame(expected: [], actual: $this->provided(app: 'files', loggedIn: true, owner: true));
		$this->assertSame(expected: [], actual: $this->provided(app: 'keepiq', loggedIn: false, owner: true));
	}//end testOtherPagesGetNothing()

	/**
	 * An unrelated event is ignored.
	 *
	 * @return void
	 */
	public function testAnotherEventIsIgnored(): void {
		$initialState = $this->createMock(originalClassName: IInitialState::class);
		$initialState->expects($this->never())->method('provideInitialState');
		(new PassworkSyncStateListener(
			initialState: $initialState,
			userSession: $this->createMock(originalClassName: IUserSession::class),
			settings: $this->createMock(originalClassName: PassworkSyncSettings::class)
		))->handle(event: new Event());
	}//end testAnotherEventIsIgnored()
}//end class
