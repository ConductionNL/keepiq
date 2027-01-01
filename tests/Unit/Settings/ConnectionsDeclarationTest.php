<?php

/**
 * The connection declaration integriq reads.
 *
 * `lib/Settings/connections.json` is static JSON that integriq turns into the
 * rows of Keepiq's Integrations page. Nothing in Keepiq reads it at runtime,
 * so a broken file fails nowhere in this repo: integriq skips it whole and the
 * page goes empty on some other instance. Every assertion here is a way that
 * file could go wrong without a sound.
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
 * @spec openspec/specs/admin-integrations/spec.md#requirement-req-keepiq-conn-001-keepiq-declares-its-outside-connections-in-one-static-file
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Settings;

use OCA\Keepiq\Service\Passwork\PassworkCallProxy;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Guards lib/Settings/connections.json against hydra connection-registry D2 and D12.
 */
#[CoversNothing]
class ConnectionsDeclarationTest extends TestCase {

	/**
	 * Integriq's schema, fetched with `gh api` from integriq `main` on
	 * 2026-12-14 at 9b78159b98e1c1665a969fe465535d16ca7f7dfc (integriq#4798,
	 * passwork-source 2.1). It carries amendments 1 to 9 (`reportedOnly`,
	 * `adapter.jsonPath`, `adapter.simulatedValues`, the `{configKey, jsonPath}`
	 * form of `requiredConfig`, and `switch` with `disabledMessage`), plus
	 * `residency`, `withholdBodies` and `passHeaders`.
	 *
	 * @var string
	 */
	private const SCHEMA = '/tests/fixtures/Integriq/connections.schema.json';

	/**
	 * The keys the file declares, in declared order.
	 *
	 * @var array<int, string>
	 */
	private const DECLARED_KEYS = ['hibp', 'siem', 'passwork'];

	/**
	 * Connections that link no admin section yet.
	 *
	 * Empty since the Passwork sync admin section landed (passwork-sync 4.2).
	 *
	 * @var array<int, string>
	 */
	private const WITHOUT_SECTION = [];

	/**
	 * Each linked anchor, and the settings section component that must carry it.
	 *
	 * @var array<string, string>
	 */
	private const ANCHOR_COMPONENTS = [
		'section-breach-check' => 'BreachCheckSection',
		'section-siem' => 'SiemSection',
		'section-passwork-sync' => 'PassworkSyncSection',
	];

	/**
	 * The repository root.
	 *
	 * @return string
	 */
	private function root(): string {
		return dirname(__DIR__, 3);
	}//end root()

	/**
	 * The contents of one repository file.
	 *
	 * @param string $path The path relative to the repository root.
	 *
	 * @return string
	 */
	private function read(string $path): string {
		$contents = file_get_contents($this->root() . '/' . $path);
		$this->assertIsString(actual: $contents, message: $path . ' must exist');

		return $contents;
	}//end read()

	/**
	 * The decoded declaration.
	 *
	 * @return array<string, mixed>
	 */
	private function declaration(): array {
		$decoded = json_decode($this->read(path: 'lib/Settings/connections.json'), true, 512, JSON_THROW_ON_ERROR);
		$this->assertIsArray(actual: $decoded);

		return $decoded;
	}//end declaration()

	/**
	 * The declared connections, keyed by connection key.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function connectionsByKey(): array {
		$byKey = [];
		foreach ($this->declaration()['connections'] as $connection) {
			$byKey[(string)$connection['key']] = $connection;
		}

		return $byKey;
	}//end connectionsByKey()

	/**
	 * The file validates against integriq's JSON Schema.
	 *
	 * @return void
	 */
	public function testTheFileValidatesAgainstIntegriqsSchema(): void {
		$result = (new Validator())->validate(
			json_decode($this->read(path: 'lib/Settings/connections.json')),
			$this->read(path: ltrim(self::SCHEMA, '/'))
		);

		$errors = [];
		if ($result->hasError() === true) {
			$errors = (new ErrorFormatter())->format($result->error());
		}

		$this->assertTrue(condition: $result->isValid(), message: (string)json_encode($errors, JSON_PRETTY_PRINT));
	}//end testTheFileValidatesAgainstIntegriqsSchema()

	/**
	 * The schema check can fail: a misspelled field and a bad key are refused.
	 *
	 * Without this control a validator that accepts everything would pass the
	 * test above as well.
	 *
	 * @return void
	 */
	public function testTheSchemaRefusesAMisspelledFieldAndABadKey(): void {
		$schema = $this->read(path: ltrim(self::SCHEMA, '/'));

		$misspelled = json_decode($this->read(path: 'lib/Settings/connections.json'));
		$misspelled->connections[0]->setingsUrl = '/settings/admin/keepiq#section-breach-check';
		$this->assertFalse(condition: (new Validator())->validate($misspelled, $schema)->isValid());

		$badKey = json_decode($this->read(path: 'lib/Settings/connections.json'));
		$badKey->connections[1]->key = 'SIEM export';
		$this->assertFalse(condition: (new Validator())->validate($badKey, $schema)->isValid());
	}//end testTheSchemaRefusesAMisspelledFieldAndABadKey()

	/**
	 * The file names the app it ships in.
	 *
	 * Integriq refuses a file whose `app` differs from the app it was read
	 * from, and this app was renamed from doriath on 2026-08-21.
	 *
	 * @return void
	 */
	public function testTheFileNamesThisApp(): void {
		// Parse the string, not the file: Nextcloud's lib/base.php nulls libxml's
		// external entity loader, so simplexml_load_file() returns false in CI
		// for a well-formed file. See NextcloudFloorMatrixTest::declaredFloor().
		$infoXml = simplexml_load_string($this->read(path: 'appinfo/info.xml'));

		$this->assertNotFalse(condition: $infoXml);
		$this->assertSame(expected: 'keepiq', actual: (string)$infoXml->id);
		$this->assertSame(expected: (string)$infoXml->id, actual: $this->declaration()['app']);
	}//end testTheFileNamesThisApp()

	/**
	 * The keys are unique and in rising order.
	 *
	 * A row is keyed by app and key, so a second entry with the same key
	 * would overwrite the first.
	 *
	 * @return void
	 */
	public function testTheKeysAreUniqueAndOrdered(): void {
		$connections = $this->declaration()['connections'];
		$keys = array_column($connections, 'key');

		$this->assertSame(expected: array_values(array_unique($keys)), actual: $keys, message: 'a key is declared twice');
		$this->assertSame(expected: self::DECLARED_KEYS, actual: $keys);

		$orders = array_column($connections, 'order');
		$sorted = $orders;
		sort($sorted);
		$this->assertSame(expected: $sorted, actual: $orders);
		$this->assertCount(expectedCount: count($keys), haystack: array_unique($orders));
	}//end testTheKeysAreUniqueAndOrdered()

	/**
	 * No text a reader sees carries an em-dash, and every title is sentence case (voice rule 8).
	 *
	 * SIEM is an abbreviation, so an all-caps word counts as sentence case.
	 *
	 * @return void
	 */
	public function testNoTextBreaksTheVoiceRules(): void {
		$raw = $this->read(path: 'lib/Settings/connections.json');
		$this->assertStringNotContainsString(needle: "\u{2014}", haystack: $raw);
		$this->assertStringNotContainsString(needle: '--', haystack: $raw);

		foreach ($this->declaration()['connections'] as $connection) {
			foreach (array_slice(explode(' ', (string)$connection['title']), 1) as $word) {
				$this->assertTrue(
					condition: $word === mb_strtolower($word) || $word === mb_strtoupper($word),
					message: $connection['key'] . ' title is not sentence case: ' . $word
				);
			}
		}
	}//end testNoTextBreaksTheVoiceRules()

	/**
	 * Every settings link lands on a section that exists and is rendered.
	 *
	 * The admin section id is `keepiq`: info.xml names Sections\SettingsSection,
	 * and Keepiq's own navigation links to the same page. A link into a section
	 * that does not exist scrolls nowhere and logs nothing. An id on a component
	 * that no admin area renders is just as missing.
	 *
	 * @return void
	 */
	public function testEverySettingsLinkPointsAtARenderedSection(): void {
		$this->assertStringContainsString(
			needle: '<admin-section>OCA\Keepiq\Sections\SettingsSection</admin-section>',
			haystack: $this->read(path: 'appinfo/info.xml')
		);
		$this->assertStringContainsString(
			needle: "generateUrl('/settings/admin/keepiq')",
			haystack: $this->read(path: 'src/components/KeepiqAppNav/KeepiqAppNav.vue')
		);

		// Settings.vue renders the sections of one admin area, listed per area
		// in adminAreas.js (admin-scoped-roles D3).
		$settings = $this->read(path: 'src/views/settings/adminAreas.js');
		$linked = [];
		$unlinked = [];
		foreach ($this->declaration()['connections'] as $connection) {
			if (isset($connection['settingsUrl']) === false) {
				$unlinked[] = (string)$connection['key'];
				continue;
			}

			$url = (string)$connection['settingsUrl'];
			$this->assertMatchesRegularExpression(
				pattern: '~^/settings/admin/keepiq#section-[a-z0-9-]+$~',
				string: $url,
				message: $connection['key'] . ' links somewhere other than a Keepiq admin section'
			);

			$anchor = substr($url, ((int)strpos($url, '#') + 1));
			$this->assertArrayHasKey(key: $anchor, array: self::ANCHOR_COMPONENTS, message: $connection['key'] . ' links to an unknown anchor');
			$component = self::ANCHOR_COMPONENTS[$anchor];

			$this->assertMatchesRegularExpression(
				pattern: '/<template>\s*<CnSettingsSection\s+id="' . preg_quote($anchor, '/') . '"/',
				string: $this->read(path: 'src/components/settings/' . $component . '.vue'),
				message: $component . ' does not carry #' . $anchor . ' on its root section'
			);
			$this->assertStringContainsString(needle: "'" . $component . "'", haystack: $settings, message: $component . ' is not rendered in any admin area');

			$linked[] = $anchor;
		}

		$this->assertSame(expected: array_keys(self::ANCHOR_COMPONENTS), actual: $linked);
		$this->assertSame(
			expected: self::WITHOUT_SECTION,
			actual: $unlinked,
			message: 'only a connection whose section is not built yet may omit settingsUrl'
		);
	}//end testEverySettingsLinkPointsAtARenderedSection()

	/**
	 * The breach check declares the one switch that gates every lookup, and requires nothing.
	 *
	 * The switch is written as a boolean. Integriq reads a stored `false`, an
	 * unset key and `0` as empty, and a switch without `offValues` is off when
	 * empty, so a switched-off check reads `disabled` (hydra connection-registry
	 * D4 rule 2b, D12 item 9). The key stays out of `requiredConfig`: a filled
	 * switch says the check may run, not that Have I Been Pwned answered.
	 *
	 * @return void
	 */
	public function testTheBreachCheckDeclaresItsSwitch(): void {
		$hibp = $this->connectionsByKey()['hibp'];

		$this->assertSame(expected: ['configKey' => 'breach_check_enabled'], actual: $hibp['switch']);
		$this->assertArrayNotHasKey(key: 'requiredConfig', array: $hibp);
		$this->assertArrayNotHasKey(key: 'reportedOnly', array: $hibp);
		$this->assertArrayNotHasKey(key: 'adapter', array: $hibp);
		$this->assertStringContainsString(needle: 'switched off', haystack: $hibp['disabledMessage']);
		$this->assertStringStartsWith(prefix: 'Not checked yet.', string: $hibp['unconfiguredMessage']);

		$this->assertStringContainsString(
			needle: "getValueBool(Application::APP_ID, 'breach_check_enabled', false) === false",
			haystack: $this->read(path: 'lib/Controller/BreachProxyController.php')
		);
		$this->assertStringContainsString(
			needle: "setValueBool(\$appId, 'breach_check_enabled',",
			haystack: $this->read(path: 'lib/Service/AdminSettingsService.php')
		);
	}//end testTheBreachCheckDeclaresItsSwitch()

	/**
	 * SIEM is one reported-only row for every sink, and carries nothing for integriq to guess from.
	 *
	 * @return void
	 */
	public function testSiemIsOneReportedOnlyRow(): void {
		$siem = $this->connectionsByKey()['siem'];

		$this->assertTrue(condition: $siem['reportedOnly']);
		$this->assertArrayNotHasKey(key: 'requiredConfig', array: $siem);
		$this->assertArrayNotHasKey(key: 'adapter', array: $siem);
		$this->assertArrayNotHasKey(key: 'switch', array: $siem, message: 'sinks are records, so keepiq reports disabled itself');
		$this->assertStringStartsWith(prefix: 'Not checked yet.', string: $siem['unconfiguredMessage']);
	}//end testSiemIsOneReportedOnlyRow()

	/**
	 * Passwork withholds every body and passes only the master key hash (REQ-PWS-001, passwork-sync D3).
	 *
	 * The key and the header are the ones the call proxy sends, so the
	 * declaration and PassworkCallProxy cannot drift apart.
	 *
	 * @return void
	 */
	public function testPassworkWithholdsBodiesAndPassesOnlyTheMasterKeyHash(): void {
		$byKey = $this->connectionsByKey();
		$this->assertArrayHasKey(key: PassworkCallProxy::CONNECTION, array: $byKey);
		$passwork = $byKey[PassworkCallProxy::CONNECTION];

		$this->assertTrue(condition: $passwork['withholdBodies']);
		$this->assertSame(expected: 'passwork', actual: $passwork['sourceTemplate'], message: 'Add integration needs the template slug to link a Passwork source');
		$this->assertSame(expected: [PassworkCallProxy::MASTER_KEY_HEADER], actual: $passwork['passHeaders']);
		$this->assertArrayNotHasKey(key: 'reportedOnly', array: $passwork, message: 'integriq probes the linked Passwork source itself');
		$this->assertArrayNotHasKey(key: 'switch', array: $passwork, message: 'stopping the sync is a Keepiq setting, not a connection switch');
		$this->assertStringStartsWith(prefix: 'Not linked yet.', string: $passwork['unconfiguredMessage']);
		$this->assertStringContainsString(needle: 'Integriq', haystack: $passwork['unconfiguredMessage']);
	}//end testPassworkWithholdsBodiesAndPassesOnlyTheMasterKeyHash()

	/**
	 * The schema refuses a passed Authorization header, so the token pair can never leave integriq.
	 *
	 * @return void
	 */
	public function testTheSchemaRefusesAnAuthorizationPassHeader(): void {
		$schema = $this->read(path: ltrim(self::SCHEMA, '/'));

		$declaration = json_decode($this->read(path: 'lib/Settings/connections.json'));
		$declaration->connections[2]->passHeaders = ['X-Master-Key-Hash', 'Authorization'];
		$this->assertFalse(condition: (new Validator())->validate($declaration, $schema)->isValid());

		$declaration->connections[2]->passHeaders = ['X-Master-Key-Hash'];
		$this->assertTrue(condition: (new Validator())->validate($declaration, $schema)->isValid());
	}//end testTheSchemaRefusesAnAuthorizationPassHeader()
}//end class
