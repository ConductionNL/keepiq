<?php

/**
 * Unit tests for CloudIdForm.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\CloudIdForm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the canonical form of federated cloud ids.
 */
#[CoversClass(CloudIdForm::class)]
class CloudIdFormTest extends TestCase {
	/**
	 * The shared cases in tests/vectors/cloud-id/canonical.json, which the web app and the browser extension also run.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function canonicalCases(): array {
		$vectors = json_decode(
			json: (string)file_get_contents(__DIR__ . '/../../vectors/cloud-id/canonical.json'),
			associative: true,
			flags: JSON_THROW_ON_ERROR
		);

		$cases = [];
		foreach ($vectors['cases'] as $case) {
			$cases[$case['name']] = [$case['input'], $case['canonical']];
		}

		return $cases;
	}

	#[DataProvider('canonicalCases')]
	public function testCanonical(string $input, string $expected): void {
		$this->assertSame($expected, (new CloudIdForm())->canonical($input));
	}

	public function testSameMatchesEquivalentForms(): void {
		$form = new CloudIdForm();

		$this->assertTrue($form->same('alice@https://Cloud.Example/', 'alice@cloud.example'));
	}

	public function testSameIsCaseSensitiveOnTheUserPart(): void {
		$this->assertFalse((new CloudIdForm())->same('Alice@cloud.example', 'alice@cloud.example'));
	}

	public function testSameFoldsOnlyTheCaseOfTheRemotesHost(): void {
		$form = new CloudIdForm();

		$this->assertTrue($form->same('bob@Cloud.Example:8443/NC', 'bob@cloud.example:8443/NC'));
		$this->assertFalse($form->same('bob@cloud.example/NC', 'bob@cloud.example/nc'));
		$this->assertFalse($form->same('Bob@cloud.example', 'bob@cloud.example'));
	}

	public function testSameNeverMovesTheSplitOfAnIdWithAScheme(): void {
		$this->assertFalse((new CloudIdForm())->same('a@http://b@c.example', 'a@b@c.example'));
	}

	public function testSameNeverMatchesIdsWithABackslash(): void {
		$this->assertFalse((new CloudIdForm())->same('bob@a.example\\x@B.example', 'bob@a.example\\x@b.example'));
	}

	public function testSameNeverMatchesTwoInvalidIds(): void {
		$this->assertFalse((new CloudIdForm())->same('alice', 'alice'));
		$this->assertFalse((new CloudIdForm())->same('', ''));
	}
}
