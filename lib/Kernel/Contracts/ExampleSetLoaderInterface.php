<?php

/**
 * Keepiq ExampleSetLoaderInterface.
 *
 * @category Contract
 * @package  OCA\Keepiq\Kernel\Contracts
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Kernel\Contracts;

/**
 * Loads one of the example sets Keepiq ships, through the example-set installer of OpenRegister when that app is enabled.
 */
interface ExampleSetLoaderInterface {
	/**
	 * The example sets Keepiq ships, as the wizard's cards.
	 *
	 * @return array<int, array{id: string, label: string, description: string}>
	 */
	public function listChoices(): array;

	/**
	 * Whether the installer is available on this instance.
	 *
	 * @return bool
	 */
	public function isAvailable(): bool;

	/**
	 * Install a set.
	 *
	 * @param string $set The set id, one of listChoices()
	 *
	 * @return array{ok: bool, message: string, passwords: array<string, string>}
	 *
	 * @throws \RuntimeException When the installer is not available or the set is refused
	 */
	public function load(string $set): array;
}//end interface
