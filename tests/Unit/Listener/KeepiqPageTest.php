<?php

/**
 * Unit tests for KeepiqPage.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Listener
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

namespace OCA\Keepiq\Tests\Unit\Listener;

use OCA\Keepiq\Listener\KeepiqPage;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * KeepiqPage recognises the logged-in render of keepiq's own index page and nothing else.
 */
#[CoversClass(KeepiqPage::class)]
class KeepiqPageTest extends TestCase {
	/**
	 * Build a template event.
	 *
	 * @param bool $loggedIn Whether the user is logged in.
	 * @param string $app The response's app.
	 * @param string $template The response's template name.
	 *
	 * @return BeforeTemplateRenderedEvent
	 */
	private function event(bool $loggedIn, string $app, string $template): BeforeTemplateRenderedEvent {
		return new BeforeTemplateRenderedEvent($loggedIn, new TemplateResponse($app, $template));
	}//end event()

	/**
	 * The logged-in keepiq index page counts.
	 *
	 * @return void
	 */
	public function testTheLoggedInIndexPageOfKeepiqIsRendered(): void {
		$this->assertTrue((new KeepiqPage())->isRendered($this->event(true, 'keepiq', 'index')));
	}//end testTheLoggedInIndexPageOfKeepiqIsRendered()

	/**
	 * A public (not logged-in) render, another template, another app and another event do not count.
	 *
	 * @return void
	 */
	public function testOtherRendersDoNotCount(): void {
		$page = new KeepiqPage();

		$this->assertFalse($page->isRendered($this->event(false, 'keepiq', 'index')));
		$this->assertFalse($page->isRendered($this->event(true, 'keepiq', 'public')));
		$this->assertFalse($page->isRendered($this->event(true, 'files', 'index')));
		$this->assertFalse($page->isRendered(new Event()));
	}//end testOtherRendersDoNotCount()
}//end class
