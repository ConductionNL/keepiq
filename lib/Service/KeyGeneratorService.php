<?php

/**
 * Keepiq Key Generator Service
 *
 * Stateless cryptographically-secure random key/password generation.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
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

namespace OCA\Keepiq\Service;

use InvalidArgumentException;
use OCA\Keepiq\Kernel\Contracts\KeyGeneratorServiceInterface;
use RuntimeException;

/**
 * Stateless service that produces cryptographically random strings.
 *
 * All randomness is derived from PHP's CSPRNG via random_int(); no non-CSPRNG
 * randomness source is used anywhere in this service.
 *
 * For a request without a regex, the character-set rules match src/generator/generator.js
 * draw for draw, pinned by tests/vectors/generator/cases.json.
 */
class KeyGeneratorService implements KeyGeneratorServiceInterface {
	/**
	 * Minimum permitted output length.
	 *
	 * @var int
	 */
	public const MIN_LENGTH = 8;

	/**
	 * Maximum permitted output length.
	 *
	 * @var int
	 */
	public const MAX_LENGTH = 128;

	/**
	 * Minimum number of distinct characters the resolved set must contain.
	 *
	 * @var int
	 */
	public const MIN_CHARSET_SIZE = 2;

	/**
	 * Maximum regex post-condition retries before giving up.
	 *
	 * @var int
	 */
	private const MAX_REGEX_ATTEMPTS = 3;

	/**
	 * Uppercase letters of the default character set.
	 *
	 * @var string
	 */
	private const UPPERCASE = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

	/**
	 * Lowercase letters of the default character set.
	 *
	 * @var string
	 */
	private const LOWERCASE = 'abcdefghijklmnopqrstuvwxyz';

	/**
	 * Digits of the default character set.
	 *
	 * @var string
	 */
	private const DIGITS = '0123456789';

	/**
	 * OWASP recommended special-character set.
	 *
	 * @var string
	 */
	private const SPECIAL = '!@#$%^&*()-_=+[]{}|;:,.<>?/';

	/**
	 * Constructor.
	 *
	 * @param KeyGeneratorRegexParser $regexParser The regex parser
	 * @param \OCP\IAppConfig|null $appConfig The app config (org policy clamp)
	 *
	 * @return void
	 */
	public function __construct(
		private KeyGeneratorRegexParser $regexParser = new KeyGeneratorRegexParser(),
		private ?\OCP\IAppConfig $appConfig = null,
	) {
	}//end __construct()

	/**
	 * The effective org generator policy (org-password-policies §2.1) —
	 * disabled (null) when the policy gate is off or no config is wired.
	 *
	 * @return array{minLength:int, requireUpper:bool, requireLower:bool, requireDigit:bool, requireSymbol:bool}|null
	 */
	private function policy(): ?array {
		if ($this->appConfig === null
			|| $this->appConfig->getValueBool('keepiq', 'policy_enabled', false) === false
		) {
			return null;
		}

		return [
			// The settings accept any floor of 8 or more; above MAX_LENGTH nothing could be generated.
			'minLength' => min(
				self::MAX_LENGTH,
				max(self::MIN_LENGTH, $this->appConfig->getValueInt('keepiq', 'generator_min_length', 12))
			),
			'requireUpper' => $this->appConfig->getValueBool('keepiq', 'generator_require_upper', false),
			'requireLower' => $this->appConfig->getValueBool('keepiq', 'generator_require_lower', false),
			'requireDigit' => $this->appConfig->getValueBool('keepiq', 'generator_require_digit', false),
			'requireSymbol' => $this->appConfig->getValueBool('keepiq', 'generator_require_symbol', false),
		];
	}//end policy()

	/**
	 * The character classes a policy requires, keyed by label.
	 *
	 * @param array<string,mixed> $policy The effective policy
	 *
	 * @return array<string,string> label => class character set
	 */
	private function requiredClasses(array $policy): array {
		$classes = [];
		if ($policy['requireUpper'] === true) {
			$classes['uppercase'] = self::UPPERCASE;
		}

		if ($policy['requireLower'] === true) {
			$classes['lowercase'] = self::LOWERCASE;
		}

		if ($policy['requireDigit'] === true) {
			$classes['digit'] = self::DIGITS;
		}

		if ($policy['requireSymbol'] === true) {
			$classes['symbol'] = self::SPECIAL;
		}

		return $classes;
	}//end requiredClasses()

	/**
	 * Generate a random string from the supplied configuration.
	 *
	 * When a non-empty regex is provided it overrides length,
	 * includeSpecialCharacters and excludedCharacters. The boolean
	 * includeSpecialCharacters flag is part of the public API contract.
	 *
	 * @param int $length Desired output length (default mode)
	 * @param bool $includeSpecialCharacters Whether to include the OWASP special set
	 * @param string $excludedCharacters Characters to remove from the resolved set
	 * @param string $regex Optional regex override
	 *
	 * @return string The generated key
	 *
	 * @throws InvalidArgumentException When validation fails
	 * @throws RuntimeException When generation cannot satisfy the regex
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) $includeSpecialCharacters mirrors the
	 *   optional request field of KeyGeneratorController::generate() one-for-one; this
	 *   method is the service half of that HTTP contract, so it carries the same
	 *   defaulted parameter. It is forwarded, never branched on, to generateFromCharset().
	 * @SuppressWarnings(PHPMD.LongVariable)        Same reason: the name is the wire field name
	 *   posted by src/dialogs/KeyGeneratorModal.vue and is called out above as part of
	 *   the public API contract, so it is not free to shorten.
	 *
	 * @spec openspec/specs/key-generator/spec.md#requirement-default-generation
	 */
	public function generate(
		int $length = 16,
		bool $includeSpecialCharacters = true,
		string $excludedCharacters = '',
		string $regex = '',
	): string {
		if ($regex !== '') {
			return $this->generateFromRegex(regex: $regex);
		}

		return $this->generateFromCharset(
			length: $length,
			includeSpecial: $includeSpecialCharacters,
			excludedCharacters: $excludedCharacters
		);
	}//end generate()

	/**
	 * Generate a string using the default/explicit character-set mode.
	 *
	 * A uniform draw from the set, topped up to one character of every chosen class, then shuffled.
	 *
	 * @param int $length Desired output length
	 * @param bool $includeSpecial Whether to include the OWASP special set
	 * @param string $excludedCharacters Characters to remove from the resolved set
	 *
	 * @return string The generated key
	 *
	 * @throws InvalidArgumentException When validation fails
	 */
	private function generateFromCharset(int $length, bool $includeSpecial, string $excludedCharacters): string {
		// Org policy clamp (org-password-policies §2.1): the server is
		// authoritative — length is raised to the floor and required
		// classes are forced into the resolved set AND the output.
		$policy = $this->policy();
		$length = $this->policyLength(policy: $policy, length: $length);
		$this->assertLengthInRange(length: $length);

		$classes = $this->chosenClasses(includeSpecial: $includeSpecial || $this->policyWantsSymbol(policy: $policy));
		$charset = $this->applyExclusions(charset: implode('', $classes), excludedCharacters: $excludedCharacters);
		$charset = $this->restoreRequiredClasses(charset: $charset, policy: $policy);
		$this->assertCharsetViable(charset: $charset);

		$key = $this->buildString(charset: $charset, length: $length);
		return $this->fisherYates(value: $this->includeClasses(value: $key, classes: $classes, charset: $charset));
	}//end generateFromCharset()

	/**
	 * The length raised to the policy's floor, or as asked without a policy.
	 *
	 * @param array{minLength:int,requireUpper:bool,requireLower:bool,requireDigit:bool,requireSymbol:bool}|null $policy The effective policy, or null
	 * @param int                                                                                                $length The asked length
	 *
	 * @return int The length to generate
	 */
	private function policyLength(?array $policy, int $length): int {
		if ($policy === null) {
			return $length;
		}

		return max($length, $policy['minLength']);
	}//end policyLength()

	/**
	 * Whether the policy requires a symbol, which forces the special set in.
	 *
	 * @param array{minLength:int,requireUpper:bool,requireLower:bool,requireDigit:bool,requireSymbol:bool}|null $policy The effective policy, or null
	 *
	 * @return bool True when a symbol is required
	 */
	private function policyWantsSymbol(?array $policy): bool {
		return $policy !== null && $policy['requireSymbol'] === true;
	}//end policyWantsSymbol()

	/**
	 * The character classes to draw from: upper, lower and digits, plus the special set when asked.
	 *
	 * @param bool $includeSpecial Whether to include the OWASP special set
	 *
	 * @return list<string> The class character sets
	 */
	private function chosenClasses(bool $includeSpecial): array {
		$classes = [self::UPPERCASE, self::LOWERCASE, self::DIGITS];
		if ($includeSpecial === true) {
			$classes[] = self::SPECIAL;
		}

		return $classes;
	}//end chosenClasses()

	/**
	 * Put back every class the policy requires that the exclusions emptied.
	 *
	 * An exclusion list may not hollow out a required class: any class emptied
	 * by exclusions is restored wholesale.
	 *
	 * @param string                                                                                             $charset The set after exclusions
	 * @param array{minLength:int,requireUpper:bool,requireLower:bool,requireDigit:bool,requireSymbol:bool}|null $policy  The effective policy, or null
	 *
	 * @return string The set with every required class present
	 */
	private function restoreRequiredClasses(string $charset, ?array $policy): string {
		if ($policy === null) {
			return $charset;
		}

		foreach ($this->requiredClasses(policy: $policy) as $classSet) {
			if (strpbrk($charset, $classSet) === false) {
				$charset .= $classSet;
			}
		}

		return $charset;
	}//end restoreRequiredClasses()

	/**
	 * Add each class the value misses, by replacing a character at a random position.
	 *
	 * One character of every class is reserved, so adding a class never removes another.
	 * A class without characters in the set is skipped.
	 *
	 * @param string $value The generated string, longer than the number of classes
	 * @param array<string> $classes The class character sets
	 * @param string $charset The resolved character set
	 *
	 * @return string
	 */
	private function includeClasses(string $value, array $classes, string $charset): string {
		$reserved = [];
		foreach ($classes as $classSet) {
			$allowed = array_values(array_intersect(str_split($classSet), str_split($charset)));
			if ($allowed === []) {
				continue;
			}

			$position = strcspn($value, $classSet);
			if ($position === strlen($value)) {
				$free = array_values(array_diff(range(0, (strlen($value) - 1)), $reserved));
				$position = $free[$this->randomInt(min: 0, max: (count($free) - 1))];
				$value[$position] = $allowed[$this->randomInt(min: 0, max: (count($allowed) - 1))];
			}

			$reserved[] = $position;
		}

		return $value;
	}//end includeClasses()

	/**
	 * Fisher-Yates shuffle: every arrangement is equally likely.
	 *
	 * @param string $value The string to shuffle
	 *
	 * @return string
	 */
	private function fisherYates(string $value): string {
		for ($index = (strlen($value) - 1); $index > 0; $index--) {
			$other = $this->randomInt(min: 0, max: $index);
			$swap = $value[$index];
			$value[$index] = $value[$other];
			$value[$other] = $swap;
		}

		return $value;
	}//end fisherYates()

	/**
	 * A uniform random integer from the CSPRNG; tests override this with a seeded source.
	 *
	 * @param int $min Lowest value, inclusive
	 * @param int $max Highest value, inclusive
	 *
	 * @return int
	 *
	 * @spec exclude Random primitive; behaviour covered through generate().
	 */
	protected function randomInt(int $min, int $max): int {
		return random_int(min: $min, max: $max);
	}//end randomInt()

	/**
	 * Assert that an explicit length is within the permitted range.
	 *
	 * @param int $length The requested length
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the length is out of range
	 */
	private function assertLengthInRange(int $length): void {
		if ($length < self::MIN_LENGTH) {
			throw new InvalidArgumentException(
				message: sprintf('Length must be at least %d characters', self::MIN_LENGTH)
			);
		}

		if ($length > self::MAX_LENGTH) {
			throw new InvalidArgumentException(
				message: sprintf('Length must not exceed %d characters', self::MAX_LENGTH)
			);
		}
	}//end assertLengthInRange()

	/**
	 * Remove excluded characters from a character set and return the unique remainder.
	 *
	 * @param string $charset The base character set
	 * @param string $excludedCharacters Characters to remove
	 *
	 * @return string The resolved character set (each char unique)
	 */
	private function applyExclusions(string $charset, string $excludedCharacters): string {
		$excluded = array_flip(str_split($excludedCharacters));

		$resolved = '';
		$seen = [];
		foreach (str_split($charset) as $char) {
			if (isset($excluded[$char]) === true || isset($seen[$char]) === true) {
				continue;
			}

			$seen[$char] = true;
			$resolved .= $char;
		}

		return $resolved;
	}//end applyExclusions()

	/**
	 * Assert that a resolved character set has at least the minimum size.
	 *
	 * @param string $charset The resolved character set
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the set is empty or too small
	 */
	private function assertCharsetViable(string $charset): void {
		$size = strlen($charset);
		if ($size === 0) {
			throw new InvalidArgumentException(message: 'The character set is empty after exclusions');
		}

		if ($size < self::MIN_CHARSET_SIZE) {
			throw new InvalidArgumentException(
				message: sprintf(
					'The character set must contain at least %d distinct characters',
					self::MIN_CHARSET_SIZE
				)
			);
		}
	}//end assertCharsetViable()

	/**
	 * Build a random string of the given length from a character set using the CSPRNG.
	 *
	 * @param string $charset The resolved character set
	 * @param int $length The output length
	 *
	 * @return string The generated string
	 */
	private function buildString(string $charset, int $length): string {
		$max = (strlen($charset) - 1);
		$result = '';
		for ($index = 0; $index < $length; $index++) {
			$result .= $charset[$this->randomInt(min: 0, max: $max)];
		}

		return $result;
	}//end buildString()

	/**
	 * Apply the org policy gate to a regex override (org-password-policies §2.2).
	 *
	 * A provable maximum below the floor, or a charset that excludes a required
	 * class, is rejected, never silently weakened.
	 *
	 * @param string                    $charset The charset the regex can draw from
	 * @param array{min: int, max: int} $window  The regex minimum and maximum length
	 *
	 * @return array{0: array<string, string>, 1: int} Required classes and the raised minimum length
	 *
	 * @throws InvalidArgumentException When the regex cannot satisfy the policy
	 */
	private function applyRegexPolicy(string $charset, array $window): array {
		$policy = $this->policy();
		if ($policy === null) {
			return [[], $window['min']];
		}

		$this->assertReachesFloor(maxLength: $window['max'], floor: $policy['minLength']);
		$required = $this->requiredClasses(policy: $policy);
		$this->assertCharsetCovers(charset: $charset, required: $required);

		// Raise the generated length window to the floor where the quantifier allows it.
		return [$required, max($window['min'], min($policy['minLength'], $window['max']))];
	}//end applyRegexPolicy()

	/**
	 * Refuse a regex whose provable maximum length is below the org policy floor.
	 *
	 * @param int $maxLength The regex maximum length
	 * @param int $floor     The org policy minimum length
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the maximum is below the floor
	 */
	private function assertReachesFloor(int $maxLength, int $floor): void {
		if ($maxLength < $floor) {
			throw new InvalidArgumentException(
				message: sprintf('The regex cannot reach the org policy minimum length of %d characters', $floor)
			);
		}
	}//end assertReachesFloor()

	/**
	 * Refuse a regex whose charset excludes a character class the org policy requires.
	 *
	 * @param string                $charset  The charset the regex can draw from
	 * @param array<string, string> $required The required classes by label
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a required class is excluded
	 */
	private function assertCharsetCovers(string $charset, array $required): void {
		foreach ($required as $label => $classSet) {
			if (strpbrk($charset, $classSet) === false) {
				throw new InvalidArgumentException(
					message: sprintf('The regex excludes the %s characters the org policy requires', $label)
				);
			}
		}
	}//end assertCharsetCovers()

	/**
	 * Generate a string from a regex override.
	 *
	 * @param string $regex The regex pattern
	 *
	 * @return string The generated key
	 *
	 * @throws InvalidArgumentException When the regex is invalid for generation
	 * @throws RuntimeException When generation cannot satisfy the regex
	 */
	private function generateFromRegex(string $regex): string {
		$delimited = $this->regexParser->delimit(pattern: $regex);
		$this->regexParser->assertValid(delimited: $delimited);

		[$minLength, $maxLength] = $this->regexParser->extractLength(regex: $regex);
		$charset = $this->regexParser->extractCharset(regex: $regex);

		if ($minLength < self::MIN_LENGTH) {
			throw new InvalidArgumentException(
				message: sprintf('The regex length must be at least %d characters', self::MIN_LENGTH)
			);
		}

		[$required, $minLength] = $this->applyRegexPolicy(charset: $charset, window: ['min' => $minLength, 'max' => $maxLength]);

		$this->assertCharsetViable(charset: $charset);

		// Generate a length within the quantifier range, then validate against
		// the original regex as a post-condition (catches parser mismatches).
		for ($attempt = 0; $attempt < self::MAX_REGEX_ATTEMPTS; $attempt++) {
			$length = $this->randomInt(min: $minLength, max: $maxLength);
			$drawn = $this->buildString(charset: $charset, length: $length);
			$candidate = $this->includeClasses(value: $drawn, classes: $required, charset: $charset);
			if ($candidate !== $drawn) {
				$candidate = $this->fisherYates(value: $candidate);
			}

			if (preg_match($delimited, $candidate) === 1) {
				return $candidate;
			}
		}

		throw new RuntimeException(message: 'Unable to generate a value matching the supplied regex');
	}//end generateFromRegex()
}//end class
