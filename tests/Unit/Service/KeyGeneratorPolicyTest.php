<?php

/**
 * Tests for KeyGeneratorPolicy.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\KeyGeneratorPolicy;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The org generator policy: off without config or gate, a clamped floor, the
 * required classes, and how it raises a length and forces a symbol.
 */
#[CoversClass(KeyGeneratorPolicy::class)]
final class KeyGeneratorPolicyTest extends TestCase {

	/**
	 * Without an app config there is no policy.
	 *
	 * @return void
	 */
	public function testWithoutConfigThereIsNoPolicy(): void {
		$this->assertNull(actual: (new KeyGeneratorPolicy())->effective());
	}//end testWithoutConfigThereIsNoPolicy()

	/**
	 * With the gate off there is no policy.
	 *
	 * @return void
	 */
	public function testWithTheGateOffThereIsNoPolicy(): void {
		$this->assertNull(actual: (new KeyGeneratorPolicy(appConfig: $this->config(ints: [], bools: ['policy_enabled' => false])))->effective());
	}//end testWithTheGateOffThereIsNoPolicy()

	/**
	 * With the gate on, the floor is clamped to the generator's range and the
	 * classes are read as configured.
	 *
	 * @return void
	 */
	public function testTheFloorIsClampedAndTheClassesRead(): void {
		$config = $this->config(
			ints: ['generator_min_length' => 500],
			bools: ['policy_enabled' => true, 'generator_require_upper' => true, 'generator_require_symbol' => true]
		);

		$this->assertSame(
			expected: ['minLength' => 128, 'requireUpper' => true, 'requireLower' => false, 'requireDigit' => false, 'requireSymbol' => true],
			actual: (new KeyGeneratorPolicy(appConfig: $config))->effective()
		);

		$low = $this->config(ints: ['generator_min_length' => 3], bools: ['policy_enabled' => true]);
		$this->assertSame(expected: 8, actual: (new KeyGeneratorPolicy(appConfig: $low))->effective()['minLength']);
	}//end testTheFloorIsClampedAndTheClassesRead()

	/**
	 * A policy raises a shorter length to its floor and keeps a longer one;
	 * no policy keeps the length as asked.
	 *
	 * @return void
	 */
	public function testTheLengthIsRaisedToTheFloor(): void {
		$rules  = new KeyGeneratorPolicy();
		$policy = ['minLength' => 16, 'requireUpper' => false, 'requireLower' => false, 'requireDigit' => false, 'requireSymbol' => false];

		$this->assertSame(expected: 16, actual: $rules->length(policy: $policy, length: 10));
		$this->assertSame(expected: 20, actual: $rules->length(policy: $policy, length: 20));
		$this->assertSame(expected: 10, actual: $rules->length(policy: null, length: 10));
	}//end testTheLengthIsRaisedToTheFloor()

	/**
	 * Only a policy that requires a symbol forces the special set in.
	 *
	 * @return void
	 */
	public function testOnlyARequiredSymbolForcesTheSpecialSet(): void {
		$rules = new KeyGeneratorPolicy();
		$base  = ['minLength' => 8, 'requireUpper' => false, 'requireLower' => false, 'requireDigit' => false];

		$this->assertTrue(condition: $rules->wantsSymbol(policy: $base + ['requireSymbol' => true]));
		$this->assertFalse(condition: $rules->wantsSymbol(policy: $base + ['requireSymbol' => false]));
		$this->assertFalse(condition: $rules->wantsSymbol(policy: null));
	}//end testOnlyARequiredSymbolForcesTheSpecialSet()

	/**
	 * An app config that answers the given keys, with each key's default otherwise.
	 *
	 * @param array<string,int>  $ints  Integer values by key
	 * @param array<string,bool> $bools Boolean values by key
	 *
	 * @return IAppConfig
	 */
	private function config(array $ints, array $bools): IAppConfig {
		$config = $this->createStub(type: IAppConfig::class);
		$config->method('getValueInt')->willReturnCallback(
			static fn (string $app, string $key, int $default = 0): int => ($ints[$key] ?? $default)
		);
		$config->method('getValueBool')->willReturnCallback(
			static fn (string $app, string $key, bool $default = false): bool => ($bools[$key] ?? $default)
		);

		return $config;
	}//end config()
}//end class
