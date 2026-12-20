<?php

/**
 * No Keepiq register declaration carries an integration leaf.
 *
 * Keepiq keeps no vault data in OpenRegister, so no register schema may
 * declare `linkedTypes` or `mailObjectTemplate`. This guard scans every JSON
 * declaration Keepiq ships for those two keys, at any depth.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/integration-boundary/spec.md#requirement-no-integration-leaf-is-declared
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * Guards the integration-boundary rule that no schema declares a leaf.
 */
class RegisterLeafGuardTest extends TestCase {

	private const FORBIDDEN = ['linkedTypes', 'mailObjectTemplate'];

	/**
	 * Every register declaration file under lib/Settings.
	 *
	 * @return string[]
	 */
	private function declarations(): array {
		$root  = dirname(__DIR__, 3) . '/lib/Settings';
		$files = [];
		$it    = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
		foreach ($it as $file) {
			if ($file->isFile() === true && $file->getExtension() === 'json') {
				$files[] = $file->getPathname();
			}
		}

		return $files;
	}//end declarations()

	/**
	 * The forbidden keys found anywhere in a decoded document.
	 *
	 * @param mixed $node The decoded JSON node
	 *
	 * @return string[]
	 */
	public static function leafKeys(mixed $node): array {
		$found = [];
		if (is_array($node) === false) {
			return $found;
		}

		foreach ($node as $key => $child) {
			if (in_array($key, self::FORBIDDEN, true) === true) {
				$found[] = (string)$key;
			}

			$found = array_merge($found, self::leafKeys($child));
		}

		return $found;
	}//end leafKeys()

	/**
	 * No shipped declaration carries linkedTypes or mailObjectTemplate.
	 *
	 * @return void
	 */
	public function testNoShippedDeclarationCarriesAnIntegrationLeaf(): void {
		$files = $this->declarations();
		$this->assertNotEmpty($files);
		foreach ($files as $file) {
			$decoded = json_decode((string)file_get_contents($file), true);
			$this->assertIsArray($decoded, $file . ' is not a JSON object');
			$this->assertSame([], self::leafKeys($decoded), $file . ' declares an integration leaf');
		}
	}//end testNoShippedDeclarationCarriesAnIntegrationLeaf()

	/**
	 * The guard refuses a fragment that adds either key, nested or not.
	 *
	 * @return void
	 */
	public function testTheGuardRefusesALeafBearingFragment(): void {
		$fragment = ['components' => ['schemas' => ['Secret' => ['configuration' => ['linkedTypes' => ['mail']]]]]];
		$this->assertSame(['linkedTypes'], self::leafKeys($fragment));
		$this->assertSame(['mailObjectTemplate'], self::leafKeys(['configuration' => ['mailObjectTemplate' => 'x']]));
		$this->assertSame([], self::leafKeys(['configuration' => ['archive' => true]]));
	}//end testTheGuardRefusesALeafBearingFragment()
}//end class
