<?php

/**
 * Keepiq ExampleSetLoader.
 *
 * Keepiq runs without OpenRegister and references no class of it at compile
 * time (ADR-006). The installer is looked up by name at call time and only
 * used when that app is enabled and exposes it.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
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

namespace OCA\Keepiq\Service;

use OCA\Keepiq\Kernel\Contracts\ExampleSetLoaderInterface;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Installs Keepiq's example sets through OpenRegister's installer.
 *
 * @spec exclude ADR-042 setup seam; see the setup-example-set-wizard change.
 */
class ExampleSetLoader implements ExampleSetLoaderInterface {
	/**
	 * The one set Keepiq ships (lib/Settings/example-sets/zuiddrecht.json).
	 */
	public const SET_ZUIDDRECHT = 'zuiddrecht';

	private const CATALOGUE = 'OCA\OpenRegister\Service\ExampleSet\ExampleSetCatalogueInterface';

	private const INSTALLER = 'OCA\OpenRegister\Kernel\Contracts\ExampleSetInstallerInterface';

	private const INPUT = 'OCA\OpenRegister\Kernel\Contracts\ExampleSetInstallInput';

	/**
	 * Constructor.
	 *
	 * @param IAppManager        $appManager Says whether OpenRegister is enabled
	 * @param ContainerInterface $container  Resolves the installer by name
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IAppManager $appManager,
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * The example sets Keepiq ships.
	 *
	 * @return array<int, array{id: string, label: string, description: string}>
	 * @spec exclude ADR-042 setup seam; see the setup-example-set-wizard change.
	 */
	public function listChoices(): array {
		return [
			[
				'id'          => self::SET_ZUIDDRECHT,
				'label'       => 'Zuiddrecht',
				'description' => 'A demo employee gets a vault with made-up secrets and a public demo master password. Needs OpenRegister.',
			],
		];
	}//end listChoices()

	/**
	 * Whether OpenRegister is enabled and exposes the installer.
	 *
	 * @return bool
	 * @spec exclude ADR-042 setup seam; see the setup-example-set-wizard change.
	 */
	public function isAvailable(): bool {
		return $this->appManager->isEnabledForAnyone('openregister') === true
			&& interface_exists(self::INSTALLER) === true
			&& interface_exists(self::CATALOGUE) === true;
	}//end isAvailable()

	/**
	 * Install a set.
	 *
	 * @param string $set The set id
	 *
	 * @return array{ok: bool, message: string, passwords: array<string, string>}
	 *
	 * @throws RuntimeException When the installer is missing or the set is refused
	 * @spec exclude ADR-042 setup seam; see the setup-example-set-wizard change.
	 */
	public function load(string $set): array {
		if ($set !== self::SET_ZUIDDRECHT) {
			throw new RuntimeException('Unknown example set: '.$set);
		}

		if ($this->isAvailable() === false) {
			throw new RuntimeException('Example sets are installed by OpenRegister. Enable it first.');
		}

		$catalogue = $this->container->get(self::CATALOGUE);
		$installer = $this->container->get(self::INSTALLER);
		$inputClass = self::INPUT;

		$report = $installer->install(input: new $inputClass(plan: $catalogue->gather(set: $set)));
		if (($report['refusals'] ?? []) !== []) {
			throw new RuntimeException('The set was refused: '.implode('; ', array_map('strval', $report['refusals'])));
		}

		return [
			'ok'        => (($report['ok'] ?? false) === true),
			'message'   => 'The example set was installed. The demo vault is minted on the next maintenance repair.',
			'passwords' => array_map('strval', (array) ($report['passwords'] ?? [])),
		];
	}//end load()
}//end class
