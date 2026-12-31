<?php

/**
 * Keepiq Key Generator Policy
 *
 * The organisation's generator policy, read from the app config.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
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

namespace OCA\Keepiq\Service;

use OCP\IAppConfig;

/**
 * The org generator policy (org-password-policies §2.1): whether it is on,
 * the length floor it sets and the character classes it requires.
 *
 * @spec openspec/specs/org-password-policies/spec.md#requirement-generator-locked-to-policy
 */
final class KeyGeneratorPolicy {

	/**
	 * Constructor.
	 *
	 * @param IAppConfig|null $appConfig The app config, or null when none is wired
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ?IAppConfig $appConfig = null,
	) {
	}//end __construct()

	/**
	 * The effective policy, or null when the policy gate is off or no config is wired.
	 *
	 * @return array{minLength:int, requireUpper:bool, requireLower:bool, requireDigit:bool, requireSymbol:bool}|null
	 *
	 * @spec openspec/specs/org-password-policies/spec.md#requirement-generator-locked-to-policy
	 */
	public function effective(): ?array {
		if ($this->appConfig === null
			|| $this->appConfig->getValueBool('keepiq', 'policy_enabled', false) === false
		) {
			return null;
		}

		return [
			'minLength' => $this->minLength(appConfig: $this->appConfig),
			'requireUpper' => $this->appConfig->getValueBool('keepiq', 'generator_require_upper', false),
			'requireLower' => $this->appConfig->getValueBool('keepiq', 'generator_require_lower', false),
			'requireDigit' => $this->appConfig->getValueBool('keepiq', 'generator_require_digit', false),
			'requireSymbol' => $this->appConfig->getValueBool('keepiq', 'generator_require_symbol', false),
		];
	}//end effective()

	/**
	 * The policy's length floor. The settings accept any floor of 8 or more;
	 * above MAX_LENGTH nothing could be generated, so it is capped there.
	 *
	 * @param IAppConfig $appConfig The app config
	 *
	 * @return int
	 *
	 * @spec openspec/specs/org-password-policies/spec.md#requirement-generator-locked-to-policy
	 */
	private function minLength(IAppConfig $appConfig): int {
		return min(
			KeyGeneratorService::MAX_LENGTH,
			max(KeyGeneratorService::MIN_LENGTH, $appConfig->getValueInt('keepiq', 'generator_min_length', 12))
		);
	}//end minLength()

	/**
	 * The length raised to the policy's floor, or as asked without a policy.
	 *
	 * @param array{minLength:int,requireUpper:bool,requireLower:bool,requireDigit:bool,requireSymbol:bool}|null $policy The effective policy, or null
	 * @param int                                                                                                $length The asked length
	 *
	 * @return int The length to generate
	 *
	 * @spec openspec/specs/org-password-policies/spec.md#requirement-generator-locked-to-policy
	 */
	public function length(?array $policy, int $length): int {
		if ($policy === null) {
			return $length;
		}

		return max($length, $policy['minLength']);
	}//end length()

	/**
	 * Whether the policy requires a symbol, which forces the special set in.
	 *
	 * @param array{minLength:int,requireUpper:bool,requireLower:bool,requireDigit:bool,requireSymbol:bool}|null $policy The effective policy, or null
	 *
	 * @return bool True when a symbol is required
	 *
	 * @spec openspec/specs/org-password-policies/spec.md#requirement-generator-locked-to-policy
	 */
	public function wantsSymbol(?array $policy): bool {
		return $policy !== null && $policy['requireSymbol'] === true;
	}//end wantsSymbol()
}//end class
