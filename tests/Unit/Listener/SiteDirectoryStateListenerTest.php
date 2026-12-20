<?php

/**
 * Tests for SiteDirectoryStateListener.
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
 * @spec openspec/specs/health-site-checks/spec.md#requirement-the-site-directory-is-fetched-whole-and-taught-nothing
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Listener;

use OCA\Keepiq\Listener\SiteDirectoryStateListener;
use OCA\Keepiq\Service\SiteDirectoryService;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\TestCase;

/**
 * Only the keepiq page of a logged-in user carries the site-directory switch.
 */
final class SiteDirectoryStateListenerTest extends TestCase {
	/**
	 * Run the listener on one page and return what it provided.
	 *
	 * @param string $app      The page's app
	 * @param bool   $loggedIn Whether a user is logged in
	 * @param bool   $enabled  Whether the site directory is switched on
	 *
	 * @return array<string, mixed> The provided state.
	 */
	private function provided(string $app, bool $loggedIn, bool $enabled): array {
		$provided     = [];
		$initialState = $this->createMock(originalClassName: IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(
			static function (string $key, mixed $data) use (&$provided): void {
				$provided[$key] = $data;
			}
		);
		$directory = $this->createMock(originalClassName: SiteDirectoryService::class);
		$directory->method('isEnabled')->willReturn($enabled);
		$response = $this->createMock(originalClassName: TemplateResponse::class);
		$response->method('getApp')->willReturn($app);
		$response->method('getTemplateName')->willReturn('index');
		$event = $this->createMock(originalClassName: BeforeTemplateRenderedEvent::class);
		$event->method('isLoggedIn')->willReturn($loggedIn);
		$event->method('getResponse')->willReturn($response);

		(new SiteDirectoryStateListener(initialState: $initialState, directory: $directory))->handle(event: $event);
		return $provided;
	}//end provided()

	/**
	 * The keepiq page says whether the site directory is on.
	 *
	 * @return void
	 */
	public function testTheKeepiqPageCarriesTheSwitch(): void {
		$this->assertSame(expected: ['siteDirectoryEnabled' => true], actual: $this->provided(app: 'keepiq', loggedIn: true, enabled: true));
		$this->assertSame(expected: ['siteDirectoryEnabled' => false], actual: $this->provided(app: 'keepiq', loggedIn: true, enabled: false));
	}//end testTheKeepiqPageCarriesTheSwitch()

	/**
	 * Another app's page and a public page get nothing.
	 *
	 * @return void
	 */
	public function testOtherPagesGetNothing(): void {
		$this->assertSame(expected: [], actual: $this->provided(app: 'files', loggedIn: true, enabled: true));
		$this->assertSame(expected: [], actual: $this->provided(app: 'keepiq', loggedIn: false, enabled: true));
	}//end testOtherPagesGetNothing()

	/**
	 * An unrelated event is ignored.
	 *
	 * @return void
	 */
	public function testAnotherEventIsIgnored(): void {
		$initialState = $this->createMock(originalClassName: IInitialState::class);
		$initialState->expects($this->never())->method('provideInitialState');
		(new SiteDirectoryStateListener(
			initialState: $initialState,
			directory: $this->createMock(originalClassName: SiteDirectoryService::class)
		))->handle(event: new Event());
	}//end testAnotherEventIsIgnored()
}//end class
