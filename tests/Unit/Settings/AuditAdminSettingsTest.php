<?php

/**
 * Unit tests for the audit admin area.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Settings;

use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Settings\AuditAdminSettings;
use OCP\AppFramework\Services\IInitialState;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * The audit and compliance area names itself, takes its place in the section and mounts its own form.
 *
 * @covers \OCA\Keepiq\Settings\AuditAdminSettings
 * @covers \OCA\Keepiq\Settings\AdminAreaSettings
 */
class AuditAdminSettingsTest extends TestCase {
	/**
	 * The area over a translator that marks what it translated.
	 *
	 * @param IInitialState $state The initial state provider
	 *
	 * @return AuditAdminSettings
	 */
	private function area(IInitialState $state): AuditAdminSettings {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => 'nl:' . $text);

		return new AuditAdminSettings(l10n: $l10n, initialState: $state);
	}//end area()

	/**
	 * The area key, translated name and priority.
	 *
	 * @return void
	 */
	public function testKeyNameAndPriority(): void {
		$area = $this->area($this->createMock(IInitialState::class));

		$this->assertSame(expected: 'audit', actual: $area->getArea());
		$this->assertSame(expected: 'nl:Audit and compliance', actual: $area->getName());
		$this->assertSame(expected: 14, actual: $area->getPriority());
	}//end testKeyNameAndPriority()

	/**
	 * It sits in the Keepiq section and delegates no app config.
	 *
	 * @return void
	 */
	public function testSectionAndNoDelegatedConfig(): void {
		$area = $this->area($this->createMock(IInitialState::class));

		$this->assertSame(expected: AppIdentity::APP_ID, actual: $area->getSection());
		$this->assertSame(expected: [], actual: $area->getAuthorizedAppConfig());
	}//end testSectionAndNoDelegatedConfig()

	/**
	 * The form flags its own area in the initial state and renders the shared admin template for it.
	 *
	 * @return void
	 */
	public function testFormMountsItsOwnArea(): void {
		$state = $this->createMock(IInitialState::class);
		$state->expects($this->once())->method('provideInitialState')->with('area-audit', true);

		$response = $this->area($state)->getForm();

		$this->assertSame(expected: AppIdentity::APP_ID, actual: $response->getApp());
		$this->assertSame(expected: 'settings/admin', actual: $response->getTemplateName());
		$this->assertSame(expected: ['area' => 'audit'], actual: $response->getParams());
	}//end testFormMountsItsOwnArea()
}//end class
