<?php

/**
 * Unit tests for the site image templates the admin settings persist.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Service\SiteImageSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A template is trimmed and stored, '' clears it, and anything else must be an https address holding its placeholder.
 */
#[AllowMockObjectsWithoutExpectations]
class SiteImageSettingsRefusalTest extends TestCase {

	/**
	 * The settings and the writes they made.
	 *
	 * @param array<string,string> $writes Filled with each written key and value.
	 *
	 * @return SiteImageSettings
	 */
	private function settings(array &$writes): SiteImageSettings {
		$config = $this->createMock(IAppConfig::class);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use (&$writes): bool {
				$writes[$key] = $value;
				return true;
			}
		);

		return new SiteImageSettings($config);
	}//end settings()

	/**
	 * A good template is trimmed and stored, a blank one clears the setting.
	 *
	 * @return void
	 */
	public function testGoodTemplatesAreStoredAndBlankOnesClear(): void {
		$writes = [];
		$this->settings(writes: $writes)->update(
			['favicon_service_url' => '  https://icons.example/{domain}.png ', 'site_preview_service_url' => '   ']
		);

		$this->assertSame(['favicon_service_url' => 'https://icons.example/{domain}.png', 'site_preview_service_url' => ''], $writes);
	}//end testGoodTemplatesAreStoredAndBlankOnesClear()

	/**
	 * A template the settings refuse, with the refusal that names the setting.
	 *
	 * @return array<string,array{0:mixed,1:string}>
	 */
	public static function refusals(): array {
		return [
			'not text' => [5, 'favicon_service_url must be text'],
			'no placeholder' => ['https://icons.example/x.png', 'favicon_service_url must contain {domain} and be at most 2048 characters'],
			'too long' => ['https://icons.example/{domain}/'.str_repeat('a', 2048), 'favicon_service_url must contain {domain} and be at most 2048 characters'],
			'plain http' => ['http://icons.example/{domain}', 'favicon_service_url must be an https address'],
			'no host' => ['https:///{domain}', 'favicon_service_url must be an https address'],
		];
	}//end refusals()

	/**
	 * Each refused template throws its own message and nothing is written.
	 *
	 * @param mixed  $value   The input.
	 * @param string $message The refusal.
	 *
	 * @return void
	 */
	#[DataProvider('refusals')]
	public function testARefusedTemplateWritesNothing(mixed $value, string $message): void {
		$writes = [];
		$settings = $this->settings(writes: $writes);

		try {
			$settings->update(['favicon_service_url' => $value]);
			$this->fail('The template must be refused');
		} catch (InvalidArgumentException $refusal) {
			$this->assertSame($message, $refusal->getMessage());
		}

		$this->assertSame([], $writes);
	}//end testARefusedTemplateWritesNothing()
}//end class
