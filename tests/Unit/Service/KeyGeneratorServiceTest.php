<?php

/**
 * Unit tests for KeyGeneratorService.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Service\KeyGeneratorService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for KeyGeneratorService.
 */
#[AllowMockObjectsWithoutExpectations]
class KeyGeneratorServiceTest extends TestCase {

	/**
	 * A policy at the lowest floor that requires all four character classes.
	 *
	 * @var array<string,int|bool>
	 */
	private const ALL_CLASSES_POLICY = [
		'policy_enabled' => true,
		'generator_min_length' => 8,
		'generator_require_upper' => true,
		'generator_require_lower' => true,
		'generator_require_digit' => true,
		'generator_require_symbol' => true,
	];

	/**
	 * One pattern per character class the policy can require.
	 *
	 * @var array<string,string>
	 */
	private const CLASS_PATTERNS = [
		'generator_require_upper' => '/[A-Z]/',
		'generator_require_lower' => '/[a-z]/',
		'generator_require_digit' => '/[0-9]/',
		'generator_require_symbol' => '/[!@#$%^&*()\-_=+\[\]{}|;:,.<>?\/]/',
	];

	/**
	 * The service under test.
	 *
	 * @var KeyGeneratorService
	 */
	private KeyGeneratorService $service;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->service = new KeyGeneratorService();
	}//end setUp()

	/**
	 * Default mode produces a 16-character string from the full set.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/key-generator/spec.md#requirement-configuration-fields
	 */
	public function testDefaultLengthAndCharset(): void {
		$key = $this->service->generate();

		$this->assertSame(16, strlen($key));
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9!@#$%^&*()\-_=+\[\]{}|;:,.<>?\/]{16}$/', $key);
	}//end testDefaultLengthAndCharset()

	/**
	 * Custom length is honoured.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/key-generator/spec.md#requirement-configuration-fields
	 */
	public function testCustomLength(): void {
		$key = $this->service->generate(length: 24);
		$this->assertSame(24, strlen($key));
	}//end testCustomLength()

	/**
	 * Exact minimum length is accepted.
	 *
	 * @return void
	 */
	public function testMinimumLengthAccepted(): void {
		$key = $this->service->generate(length: 8);
		$this->assertSame(8, strlen($key));
	}//end testMinimumLengthAccepted()

	/**
	 * Disabling special characters yields an alphanumeric-only key.
	 *
	 * @return void
	 */
	public function testNoSpecialCharacters(): void {
		$key = $this->service->generate(length: 32, includeSpecialCharacters: false);
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', $key);
	}//end testNoSpecialCharacters()

	/**
	 * With special characters on, every OWASP symbol can appear in the output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/key-generator/spec.md#requirement-special-characters-definition
	 */
	public function testEveryOwaspSymbolCanAppear(): void {
		$seen = '';
		for ($i = 0; $i < 60; $i++) {
			$seen .= $this->service->generate(length: 128, includeSpecialCharacters: true);
		}

		foreach (str_split('!@#$%^&*()-_=+[]{}|;:,.<>?/') as $symbol) {
			$this->assertStringContainsString($symbol, $seen, 'Symbol never generated: ' . $symbol);
		}
	}//end testEveryOwaspSymbolCanAppear()

	/**
	 * Excluded characters never appear in the output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/key-generator/spec.md#requirement-character-exclusion
	 */
	public function testCharacterExclusion(): void {
		// Generate many keys to make accidental absence unlikely.
		for ($i = 0; $i < 50; $i++) {
			$key = $this->service->generate(
				length: 32,
				includeSpecialCharacters: false,
				excludedCharacters: '0Ol1I'
			);
			$this->assertSame(0, preg_match('/[0Ol1I]/', $key), 'Excluded char appeared: ' . $key);
		}
	}//end testCharacterExclusion()

	/**
	 * Exclusion works alongside special characters.
	 *
	 * @return void
	 */
	public function testExclusionWithSpecialCharacters(): void {
		for ($i = 0; $i < 50; $i++) {
			$key = $this->service->generate(
				length: 32,
				includeSpecialCharacters: true,
				excludedCharacters: '{}[]'
			);
			$this->assertSame(0, preg_match('/[{}\[\]]/', $key), 'Excluded special appeared: ' . $key);
		}
	}//end testExclusionWithSpecialCharacters()

	/**
	 * Length below the minimum is rejected.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/key-generator/spec.md#requirement-minimum-length
	 */
	public function testLengthTooShortRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->service->generate(length: 6);
	}//end testLengthTooShortRejected()

	/**
	 * A character set reduced below 2 distinct characters is rejected.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/key-generator/spec.md#requirement-minimum-viable-character-set
	 */
	public function testCharsetTooSmallRejected(): void {
		// Exclude all but one character from the alphanumeric set.
		$allButOne = 'BCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
		$this->expectException(InvalidArgumentException::class);
		$this->service->generate(
			length: 16,
			includeSpecialCharacters: false,
			excludedCharacters: $allButOne
		);
	}//end testCharsetTooSmallRejected()

	/**
	 * A fully exhausted character set is rejected.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/key-generator/spec.md#requirement-minimum-viable-character-set
	 */
	public function testCharsetEmptyRejected(): void {
		$all = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
		$this->expectException(InvalidArgumentException::class);
		$this->service->generate(
			length: 16,
			includeSpecialCharacters: false,
			excludedCharacters: $all
		);
	}//end testCharsetEmptyRejected()

	/**
	 * Exactly two characters remaining is valid.
	 *
	 * @return void
	 */
	public function testTwoCharactersValid(): void {
		// Leave only 'A' and 'B'.
		$exclude = 'CDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
		$key = $this->service->generate(
			length: 16,
			includeSpecialCharacters: false,
			excludedCharacters: $exclude
		);
		$this->assertSame(16, strlen($key));
		$this->assertMatchesRegularExpression('/^[AB]{16}$/', $key);
	}//end testTwoCharactersValid()

	/**
	 * Regex with exact length generates a matching key.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/key-generator/spec.md#requirement-regex-override
	 */
	public function testRegexExactLength(): void {
		$regex = '^[a-zA-Z0-9!@#]{16}$';
		$key = $this->service->generate(regex: $regex);
		$this->assertSame(16, strlen($key));
		$this->assertSame(1, preg_match('/' . $regex . '/', $key));
	}//end testRegexExactLength()

	/**
	 * Regex with a length range generates a key in-range.
	 *
	 * @return void
	 */
	public function testRegexLengthRange(): void {
		$regex = '^[a-zA-Z0-9]{8,16}$';
		$key = $this->service->generate(regex: $regex);
		$this->assertGreaterThanOrEqual(8, strlen($key));
		$this->assertLessThanOrEqual(16, strlen($key));
		$this->assertSame(1, preg_match('/' . $regex . '/', $key));
	}//end testRegexLengthRange()

	/**
	 * Negated character class excludes the forbidden characters.
	 *
	 * @return void
	 */
	public function testRegexNegatedClass(): void {
		$regex = '^[^\s<>]{16}$';
		for ($i = 0; $i < 20; $i++) {
			$key = $this->service->generate(regex: $regex);
			$this->assertSame(16, strlen($key));
			$this->assertSame(0, preg_match('/[\s<>]/', $key), 'Forbidden char appeared: ' . $key);
		}
	}//end testRegexNegatedClass()

	/**
	 * Regex overrides the other configuration fields.
	 *
	 * @return void
	 */
	public function testRegexOverridesOtherFields(): void {
		$key = $this->service->generate(
			length: 10,
			includeSpecialCharacters: true,
			excludedCharacters: 'abc',
			regex: '^[a-z]{20}$'
		);
		$this->assertSame(20, strlen($key));
		$this->assertMatchesRegularExpression('/^[a-z]{20}$/', $key);
	}//end testRegexOverridesOtherFields()

	/**
	 * Regex with no length quantifier is rejected.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/key-generator/spec.md#requirement-regex-override
	 */
	public function testRegexMissingQuantifierRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->service->generate(regex: '^[a-zA-Z0-9]$');
	}//end testRegexMissingQuantifierRejected()

	/**
	 * Syntactically invalid regex is rejected.
	 *
	 * @return void
	 */
	public function testRegexInvalidSyntaxRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->service->generate(regex: '^[a-z');
	}//end testRegexInvalidSyntaxRejected()

	/**
	 * Regex with a quantifier length below the minimum is rejected.
	 *
	 * @return void
	 */
	public function testRegexLengthTooShortRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->service->generate(regex: '^[a-zA-Z]{5}$');
	}//end testRegexLengthTooShortRejected()

	/**
	 * Regex resolving to fewer than 2 distinct characters is rejected.
	 *
	 * @return void
	 */
	public function testRegexCharsetTooSmallRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->service->generate(regex: '^[a]{16}$');
	}//end testRegexCharsetTooSmallRejected()

	/**
	 * The service relies solely on random_int() — verify statistical spread,
	 * which would not hold for a fixed/biased non-CSPRNG source.
	 *
	 * @return void
	 */
	public function testUsesCsprngSpread(): void {
		$seen = [];
		for ($i = 0; $i < 200; $i++) {
			$seen[$this->service->generate(length: 16)] = true;
		}

		// 200 16-char keys must be effectively all unique under a CSPRNG.
		$this->assertGreaterThan(190, count($seen));
	}//end testUsesCsprngSpread()

	/**
	 * The service source must not call non-CSPRNG randomness functions.
	 *
	 * @return void
	 */
	public function testSourceUsesNoWeakRandomness(): void {
		$source = file_get_contents(__DIR__ . '/../../../lib/Service/KeyGeneratorService.php');
		$this->assertStringContainsString('random_int(', $source);
		$this->assertSame(0, preg_match('/\bmt_rand\s*\(/', $source));
		$this->assertSame(0, preg_match('/\brand\s*\(/', $source));
		$this->assertSame(0, preg_match('/\barray_rand\s*\(/', $source));
		$this->assertSame(0, preg_match('/\b(str_)?shuffle\s*\(/', $source));
		$this->assertSame(0, preg_match('/\bmt_srand\s*\(/', $source));
		$this->assertSame(0, preg_match('/\blcg_value\s*\(/', $source));
	}//end testSourceUsesNoWeakRandomness()

	/**
	 * Build a service wired to an org policy (org-password-policies §2.1).
	 *
	 * @param array<string,int|bool> $policyValues Policy config values
	 *
	 * @return KeyGeneratorService
	 */
	private function policyService(array $policyValues): KeyGeneratorService {
		return new KeyGeneratorService(appConfig: $this->policyConfig(policyValues: $policyValues));
	}//end policyService()

	/**
	 * An app config that returns the given policy values.
	 *
	 * @param array<string,int|string|bool> $policyValues Policy config values
	 *
	 * @return \OCP\IAppConfig
	 */
	private function policyConfig(array $policyValues): \OCP\IAppConfig {
		$appConfig = $this->createMock(\OCP\IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(
			static fn (string $app, string $key, bool $default = false): bool => (bool)($policyValues[$key] ?? $default)
		);
		$appConfig->method('getValueInt')->willReturnCallback(
			static fn (string $app, string $key, int $default = 0): int => (int)($policyValues[$key] ?? $default)
		);

		return $appConfig;
	}//end policyConfig()

	/**
	 * Build a service that draws from a PHP copy of tests/vectors/seeded-random.mjs (xorshift32).
	 *
	 * @param int $seed A non-zero 32-bit seed
	 * @param array<string,int|string|bool> $policyValues Policy config values
	 *
	 * @return KeyGeneratorService
	 */
	private function seededService(int $seed, array $policyValues): KeyGeneratorService {
		return new class($seed, $this->policyConfig(policyValues: $policyValues)) extends KeyGeneratorService {
			/**
			 * Constructor.
			 *
			 * @param int $state The generator state, starting at the seed
			 * @param \OCP\IAppConfig $appConfig The app config
			 */
			public function __construct(
				private int $state,
				\OCP\IAppConfig $appConfig,
			) {
				parent::__construct(appConfig: $appConfig);
			}//end __construct()

			/**
			 * The next seeded integer in [min, max].
			 *
			 * @param int $min Lowest value, inclusive
			 * @param int $max Highest value, inclusive
			 *
			 * @return int
			 */
			protected function randomInt(int $min, int $max): int {
				$this->state ^= (($this->state << 13) & 0xFFFFFFFF);
				$this->state ^= ($this->state >> 17);
				$this->state ^= (($this->state << 5) & 0xFFFFFFFF);

				return ($min + ($this->state % ($max - $min + 1)));
			}//end randomInt()
		};
	}//end seededService()

	/**
	 * Assert that a value holds every class the policy requires.
	 *
	 * @param array<string,int|bool> $policyValues Policy config values
	 * @param string $generated The generated value
	 *
	 * @return void
	 */
	private function assertHoldsRequiredClasses(array $policyValues, string $generated): void {
		foreach (self::CLASS_PATTERNS as $key => $pattern) {
			if (($policyValues[$key] ?? false) === true) {
				$this->assertMatchesRegularExpression($pattern, $generated);
			}
		}
	}//end assertHoldsRequiredClasses()

	/**
	 * §2.1: the generator clamps a below-floor request up to the policy
	 * minimum length and forces required classes into the output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/org-password-policies/spec.md#requirement-generator-locked-to-policy
	 */
	public function testPolicyClampRaisesLengthAndForcesClasses(): void {
		$service = $this->policyService(
			[
				'policy_enabled' => true,
				'generator_min_length' => 20,
				'generator_require_digit' => true,
				'generator_require_symbol' => true,
			]
		);

		for ($i = 0; $i < 20; $i++) {
			$generated = $service->generate(length: 8, includeSpecialCharacters: false);
			$this->assertSame(20, strlen($generated));
			$this->assertMatchesRegularExpression('/[0-9]/', $generated);
			$this->assertMatchesRegularExpression('/[!@#$%^&*()\-_=+\[\]{}|;:,.<>?\/]/', $generated);
		}
	}//end testPolicyClampRaisesLengthAndForcesClasses()

	/**
	 * §2.1: exclusions cannot hollow out a required class — the class is
	 * restored into the charset.
	 *
	 * @return void
	 */
	public function testPolicyRestoresExcludedRequiredClass(): void {
		$service = $this->policyService(
			[
				'policy_enabled' => true,
				'generator_min_length' => 12,
				'generator_require_digit' => true,
			]
		);

		$generated = $service->generate(length: 12, excludedCharacters: '0123456789');
		$this->assertMatchesRegularExpression('/[0-9]/', $generated);
	}//end testPolicyRestoresExcludedRequiredClass()

	/**
	 * §2.1: a required class the random draw left out is written into the
	 * output. With one digit left in a 53-character set, most 12-character
	 * draws miss it, so over 40 draws the forcing step runs many times.
	 *
	 * @return void
	 */
	public function testPolicyForcesAMissingClassIntoTheOutput(): void {
		$service = $this->policyService(
			[
				'policy_enabled' => true,
				'generator_min_length' => 12,
				'generator_require_digit' => true,
			]
		);

		for ($i = 0; $i < 40; $i++) {
			$generated = $service->generate(length: 12, includeSpecialCharacters: false, excludedCharacters: '012345689');
			$this->assertSame(12, strlen($generated));
			$this->assertStringContainsString('7', $generated);
			$this->assertMatchesRegularExpression('/^[A-Za-z7]{12}$/', $generated);
		}
	}//end testPolicyForcesAMissingClassIntoTheOutput()

	/**
	 * §2.2: a regex whose provable maximum is below the floor, or that
	 * excludes a required class, is rejected — never silently weakened.
	 *
	 * @return void
	 */
	public function testPolicyRejectsNonCompliantRegex(): void {
		$service = $this->policyService(
			[
				'policy_enabled' => true,
				'generator_min_length' => 16,
				'generator_require_digit' => true,
			]
		);

		try {
			$service->generate(regex: '[a-z]{8,10}');
			$this->fail('Below-floor regex must be rejected');
		} catch (InvalidArgumentException $exception) {
			$this->assertStringContainsString('policy minimum length', $exception->getMessage());
		}

		try {
			$service->generate(regex: '[a-z]{16,32}');
			$this->fail('Digit-less regex must be rejected under require_digit');
		} catch (InvalidArgumentException $exception) {
			$this->assertStringContainsString('digit', $exception->getMessage());
		}
	}//end testPolicyRejectsNonCompliantRegex()

	/**
	 * With the policy gate OFF the generator behaves exactly as before.
	 *
	 * @return void
	 */
	public function testPolicyOffLeavesGeneratorUnchanged(): void {
		$service = $this->policyService(['policy_enabled' => false, 'generator_min_length' => 64]);

		$generated = $service->generate(length: 8);
		$this->assertSame(8, strlen($generated));
	}//end testPolicyOffLeavesGeneratorUnchanged()
	/**
	 * A length above the maximum is rejected.
	 *
	 * @return void
	 */
	public function testLengthTooLongRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Length must not exceed 128 characters');

		$this->service->generate(length: 129);
	}//end testLengthTooLongRejected()

	/**
	 * A regex the parser accepts but no candidate from its charset can match
	 * (a lookahead for a character outside the class) fails after its attempts.
	 *
	 * @return void
	 */
	public function testRegexThatNoCandidateMatchesFails(): void {
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Unable to generate a value matching the supplied regex');

		$this->service->generate(regex: '(?=.*Z)[a-z]{8}');
	}//end testRegexThatNoCandidateMatchesFails()

	/**
	 * §2.2: under a policy requiring upper and lower case, a compliant regex
	 * whose range starts below the floor is generated at or above the floor.
	 *
	 * @return void
	 */
	public function testPolicyRaisesRegexLengthToTheFloor(): void {
		$service = $this->policyService(
			[
				'policy_enabled' => true,
				'generator_min_length' => 18,
				'generator_require_upper' => true,
				'generator_require_lower' => true,
			]
		);

		for ($i = 0; $i < 10; $i++) {
			$generated = $service->generate(regex: '[A-Za-z]{10,20}');
			$this->assertGreaterThanOrEqual(18, strlen($generated));
			$this->assertLessThanOrEqual(20, strlen($generated));
		}

		try {
			$service->generate(regex: '[a-z]{18,20}');
			$this->fail('Upper-less regex must be rejected under require_upper');
		} catch (InvalidArgumentException $exception) {
			$this->assertStringContainsString('uppercase', $exception->getMessage());
		}

		try {
			$service->generate(regex: '[A-Z]{18,20}');
			$this->fail('Lower-less regex must be rejected under require_lower');
		} catch (InvalidArgumentException $exception) {
			$this->assertStringContainsString('lowercase', $exception->getMessage());
		}
	}//end testPolicyRaisesRegexLengthToTheFloor()

	/**
	 * The shared generator cases that use only the options the server has.
	 *
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public static function sharedCases(): array {
		$vectors = json_decode(
			json: (string)file_get_contents(__DIR__ . '/../../vectors/generator/cases.json'),
			associative: true,
			flags: JSON_THROW_ON_ERROR
		);
		$supported = ['length', 'includeSpecialCharacters', 'excludedCharacters', 'regex'];

		$cases = [];
		foreach ($vectors['cases'] as $case) {
			if ($case['kind'] === 'password' && array_diff(array_keys($case['options']), $supported) === []) {
				$cases[$case['name'] . ' (seed ' . $case['seed'] . ')'] = [$case];
			}
		}

		return $cases;
	}//end sharedCases()

	/**
	 * The filter on the shared cases selects values and refusals, for both modes.
	 *
	 * @return void
	 */
	public function testSharedCasesCoverTheServer(): void {
		$cases = array_column(self::sharedCases(), 0);

		$this->assertGreaterThanOrEqual(100, count($cases));
		foreach (['expected', 'error'] as $outcome) {
			$withOutcome = array_filter($cases, static fn (array $case): bool => isset($case[$outcome]));
			$regexCases = array_filter($withOutcome, static fn (array $case): bool => isset($case['options']['regex']));
			$this->assertNotEmpty($regexCases);
			$this->assertGreaterThan(count($regexCases), count($withOutcome));
		}
	}//end testSharedCasesCoverTheServer()

	/**
	 * The server gives the same result as the web generator for the same draws.
	 *
	 * @param array<string,mixed> $case The shared case
	 *
	 * @return void
	 *
	 * @spec openspec/specs/key-generator/spec.md#requirement-default-generation
	 */
	#[DataProvider('sharedCases')]
	public function testSharedCase(array $case): void {
		$service = $this->seededService(seed: $case['seed'], policyValues: ($case['policy'] ?? []));
		if (isset($case['error']) === true) {
			$this->expectException(InvalidArgumentException::class);
			$this->expectExceptionMessage($case['error']);
		}

		$this->assertSame($case['expected'] ?? null, $service->generate(...$case['options']));
	}//end testSharedCase()

	/**
	 * Every chosen kind appears without a policy too.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/key-generator/spec.md#requirement-api-values-hold-every-chosen-kind
	 */
	public function testEveryChosenKindAppearsWithoutAPolicy(): void {
		for ($i = 0; $i < 200; $i++) {
			$this->assertHoldsRequiredClasses(
				policyValues: self::ALL_CLASSES_POLICY,
				generated: $this->service->generate(length: 8)
			);
		}
	}//end testEveryChosenKindAppearsWithoutAPolicy()

	/**
	 * §2.1: at the shortest length every output holds all four required classes.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/org-password-policies/spec.md#requirement-generator-locked-to-policy
	 */
	public function testPolicyGuaranteesAllFourClassesAtTheShortestLength(): void {
		$service = $this->policyService(self::ALL_CLASSES_POLICY);

		for ($i = 0; $i < 1000; $i++) {
			$generated = $service->generate(length: 8);
			$this->assertSame(8, strlen($generated));
			$this->assertHoldsRequiredClasses(policyValues: self::ALL_CLASSES_POLICY, generated: $generated);
		}
	}//end testPolicyGuaranteesAllFourClassesAtTheShortestLength()

	/**
	 * Seeds that replace the named character when it is not reserved, with the web generator's output.
	 *
	 * @return array<string,array{0:int,1:string}>
	 */
	public static function singleCharacterSeeds(): array {
		return [
			'the only lower-case letter' => [54, 'bX]C9.D,'],
			'the only upper-case letter' => [72, '*Y>q:;;1'],
		];
	}//end singleCharacterSeeds()

	/**
	 * §2.1: adding a missing class keeps the only character of another required class.
	 *
	 * @param int $seed The seed
	 * @param string $expected The web generator's output
	 *
	 * @return void
	 */
	#[DataProvider('singleCharacterSeeds')]
	public function testAddingAClassKeepsTheOthers(int $seed, string $expected): void {
		$this->assertHoldsRequiredClasses(policyValues: self::ALL_CLASSES_POLICY, generated: $expected);

		$service = $this->seededService(seed: $seed, policyValues: self::ALL_CLASSES_POLICY);
		$this->assertSame($expected, $service->generate(length: 8));
	}//end testAddingAClassKeepsTheOthers()

	/**
	 * Patterns with the classes the policy requires of them.
	 *
	 * @return array<string,array{0:string,1:array<int,string>}>
	 */
	public static function policyPatterns(): array {
		return [
			'upper and digit' => ['^[a-zA-Z0-9]{8}$', ['upper', 'digit']],
			'all four' => ['^[a-zA-Z0-9!@#]{8}$', ['upper', 'lower', 'digit', 'symbol']],
			'one digit among letters' => ['^[a-z7]{8}$', ['lower', 'digit']],
			'one character of three classes' => ['^[a-zA7!]{8,10}$', ['upper', 'lower', 'digit', 'symbol']],
		];
	}//end policyPatterns()

	/**
	 * §2.2: a value from a pattern holds every required class and matches the pattern.
	 *
	 * @param string $regex The pattern
	 * @param array<int,string> $required The required classes
	 *
	 * @return void
	 *
	 * @spec openspec/specs/org-password-policies/spec.md#requirement-generator-locked-to-policy
	 */
	#[DataProvider('policyPatterns')]
	public function testPolicyGuaranteesRequiredClassesInPatternOutput(string $regex, array $required): void {
		$policyValues = ['policy_enabled' => true, 'generator_min_length' => 8];
		foreach ($required as $class) {
			$policyValues['generator_require_' . $class] = true;
		}

		$service = $this->policyService($policyValues);
		for ($i = 0; $i < 200; $i++) {
			$generated = $service->generate(regex: $regex);
			$this->assertMatchesRegularExpression('/' . $regex . '/', $generated);
			$this->assertHoldsRequiredClasses(policyValues: $policyValues, generated: $generated);
		}
	}//end testPolicyGuaranteesRequiredClassesInPatternOutput()

	/**
	 * §2.2: a class added to a pattern's value can land on the first position, which only the shuffle allows.
	 *
	 * @return void
	 */
	public function testPolicyShufflesAnAddedClassIntoPatternOutput(): void {
		$service = $this->seededService(
			seed: 11,
			policyValues: [
				'policy_enabled' => true,
				'generator_min_length' => 8,
				'generator_require_lower' => true,
				'generator_require_digit' => true,
			]
		);

		// Seed 11 draws 'xskbgtmn', without a digit.
		$this->assertSame('7kbnsxgt', $service->generate(regex: '^[a-z7]{8}$'));
	}//end testPolicyShufflesAnAddedClassIntoPatternOutput()

	/**
	 * §2.2: a pattern whose set has a required class but that never matches it gives no value.
	 *
	 * @return void
	 */
	public function testPolicyRefusesPatternThatForbidsARequiredClass(): void {
		$service = $this->policyService(
			[
				'policy_enabled' => true,
				'generator_min_length' => 8,
				'generator_require_digit' => true,
			]
		);

		for ($i = 0; $i < 100; $i++) {
			try {
				$generated = $service->generate(regex: '^(?!.*\d)[a-z0-9]{8}$');
				$this->fail('The policy requires a digit, got: ' . $generated);
			} catch (\RuntimeException $exception) {
				$this->assertSame('Unable to generate a value matching the supplied regex', $exception->getMessage());
			}
		}
	}//end testPolicyRefusesPatternThatForbidsARequiredClass()

	/**
	 * A floor above the maximum length counts as the maximum.
	 *
	 * @return void
	 */
	public function testPolicyFloorIsCappedAtTheMaximumLength(): void {
		$service = $this->policyService(['policy_enabled' => true, 'generator_min_length' => 200]);

		$this->assertSame(128, strlen($service->generate(length: 16)));
		$this->assertMatchesRegularExpression('/^[a-z0-9]{128}$/', $service->generate(regex: '^[a-z0-9]{128}$'));
	}//end testPolicyFloorIsCappedAtTheMaximumLength()
}//end class
