<?php

/**
 * The project licence is declared once, the same everywhere (distribution spec).
 *
 * The app store reads appinfo/info.xml, Packagist reads composer.json, npm
 * reads package.json and people read LICENSE and the README. Each must name
 * EUPL-1.2, and none may still carry the AGPL declaration the app started with.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\AppInfo
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/distribution/spec.md
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\AppInfo;

use PHPUnit\Framework\TestCase;

/**
 * Tests that every licence-of-record file names EUPL-1.2.
 */
class LicenceDeclarationTest extends TestCase {

	private const ROOT = __DIR__ . '/../../../';

	/**
	 * Read a file from the repository root.
	 *
	 * @param string $path The path relative to the root
	 *
	 * @return string
	 */
	private function read(string $path): string {
		$content = file_get_contents(filename: self::ROOT . $path);
		$this->assertIsString(actual: $content, message: $path);

		return $content;
	}//end read()

	/**
	 * The app manifest's licence reads EUPL-1.2 and matches LICENSE and composer.json.
	 *
	 * @spec openspec/specs/distribution/spec.md#scenario-manifest-matches-the-canonical-licence
	 *
	 * @return void
	 */
	public function testTheManifestMatchesTheCanonicalLicence(): void {
		$info = simplexml_load_string(data: $this->read(path: 'appinfo/info.xml'));
		$this->assertNotFalse(condition: $info);
		$licences = array_map(callback: 'strval', array: iterator_to_array(iterator: $info->licence, preserve_keys: false));
		$this->assertSame(expected: ['EUPL-1.2'], actual: $licences);

		$composer = json_decode(json: $this->read(path: 'composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);
		$this->assertSame(expected: 'EUPL-1.2', actual: $composer['license']);

		$this->assertStringStartsWith(prefix: 'EUROPEAN UNION PUBLIC LICENCE v. 1.2', string: $this->read(path: 'LICENSE'));
	}//end testTheManifestMatchesTheCanonicalLicence()

	/**
	 * No licence-of-record file declares another licence.
	 *
	 * @spec openspec/specs/distribution/spec.md#scenario-no-contradictory-licence-declaration-remains
	 *
	 * @return void
	 */
	public function testNoContradictoryLicenceDeclarationRemains(): void {
		$info = $this->read(path: 'appinfo/info.xml');
		$this->assertDoesNotMatchRegularExpression(pattern: '/agpl/i', string: $info);

		$package = json_decode(json: $this->read(path: 'package.json'), associative: true, flags: JSON_THROW_ON_ERROR);
		$this->assertSame(expected: 'EUPL-1.2', actual: $package['license']);

		// The README's own licence section, not its dependency allowlist.
		$readme = $this->read(path: 'README.md');
		$this->assertMatchesRegularExpression(pattern: '/^## License\n\nThis project is licensed under the \[EUPL-1\.2\]\(LICENSE\)\./m', string: $readme);
		$section = substr(string: $readme, offset: (int) strpos(haystack: $readme, needle: '## License'));
		$section = explode(separator: "\n### ", string: $section)[0];
		$this->assertDoesNotMatchRegularExpression(pattern: '/agpl|gpl-3/i', string: $section);
	}//end testNoContradictoryLicenceDeclarationRemains()
}//end class
