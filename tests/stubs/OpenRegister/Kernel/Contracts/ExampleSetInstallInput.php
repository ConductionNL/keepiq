<?php

/**
 * OpenRegister ExampleSetInstallInput psalm stub.
 *
 * Mirrors the constructor of OCA\OpenRegister\Kernel\Contracts\ExampleSetInstallInput
 * on OpenRegister main verbatim: parameter names, order, types and defaults. A stub
 * that differs from the contract would encode the caller's bug as correct.
 * ExampleSetLoader names the class by string behind the container (ADR-041), so
 * psalm needs this declaration to check the `new $inputClass(plan: ...)` call.
 * Psalm only; the real class ships in OpenRegister.
 *
 * @category Tests
 * @package  OCA\OpenRegister\Kernel\Contracts
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Kernel\Contracts;

use DateTimeImmutable;

/**
 * The plan of an example set, the account ids it may adopt, the password for
 * new accounts and the install day.
 */
final class ExampleSetInstallInput {

	/**
	 * Constructor
	 *
	 * @param array<string, mixed>   $plan     A plan from ExampleSetCatalogue::gather().
	 * @param array<int, string>     $adopt    Account ids the administrator lets the set use.
	 * @param string                 $password One password for every new account; '' makes one per account.
	 * @param DateTimeImmutable|null $today    The install day; now in the set's time zone when null.
	 */
	public function __construct(
		public readonly array $plan,
		public readonly array $adopt=[],
		public readonly string $password='',
		public readonly ?DateTimeImmutable $today=null,
	) {
	}//end __construct()
}//end class
