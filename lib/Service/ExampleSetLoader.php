<?php

/**
 * Keepiq ExampleSetLoader.
 *
 * Keepiq runs without OpenRegister and references no class of it at compile
 * time (ADR-006). OpenRegister's example-set service is looked up by name at
 * call time and only used when that app is enabled and exposes it.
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
 * Installs Keepiq's example sets through OpenRegister's example-set service.
 *
 * @spec exclude ADR-042 setup seam; see the setup-example-set-wizard change.
 */
class ExampleSetLoader implements ExampleSetLoaderInterface {
	/**
	 * The one set Keepiq ships (lib/Settings/example-sets/zuiddrecht.json).
	 */
	public const SET_ZUIDDRECHT = 'zuiddrecht';

	/**
	 * OpenRegister's example-set service: the code path of its admin HTTP path and
	 * occ command, so a wizard load gets the seed hooks, hardening and sign-up an
	 * occ install gets.
	 */
	private const ADMIN_SERVICE = 'OCA\OpenRegister\Service\ExampleSet\ExampleSetAdminServiceInterface';

	/**
	 * Constructor.
	 *
	 * @param IAppManager        $appManager Says whether OpenRegister is enabled
	 * @param ContainerInterface $container  Resolves OpenRegister's example-set service by name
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
	 * Whether OpenRegister is enabled and exposes its example-set service.
	 *
	 * @return bool
	 * @spec exclude ADR-042 setup seam; see the setup-example-set-wizard change.
	 */
	public function isAvailable(): bool {
		return $this->appManager->isEnabledForAnyone('openregister') === true
			&& $this->container->has(self::ADMIN_SERVICE) === true;
	}//end isAvailable()

	/**
	 * Install a set.
	 *
	 * @param string $set The set id
	 *
	 * @return array{ok: bool, message: string, passwords: array<string, string>}
	 *
	 * @throws RuntimeException When the service is missing, the run fails or the set is refused
	 * @spec exclude ADR-042 setup seam; see the setup-example-set-wizard change.
	 */
	public function load(string $set): array {
		if ($set !== self::SET_ZUIDDRECHT) {
			throw new RuntimeException('Unknown example set: '.$set);
		}

		if ($this->isAvailable() === false) {
			throw new RuntimeException('Example sets are installed by OpenRegister. Enable it first.');
		}

		$run      = $this->runInstall(set: $set);
		$refusals = (array) (((array) ($run['result'] ?? []))['refusals'] ?? []);
		if ($refusals !== []) {
			throw new RuntimeException('The set was refused: '.implode('; ', array_map('strval', $refusals)));
		}

		return [
			'ok'        => (($run['ok'] ?? false) === true),
			'message'   => 'The example set was installed. The demo vault is minted on the next maintenance repair.',
			'passwords' => array_map('strval', (array) ($run['passwords'] ?? [])),
		];
	}//end load()
	/**
	 * Queue the install and perform it in this request, so the wizard can answer
	 * with the outcome; the background job then finds the run done.
	 *
	 * @param string $set The set id
	 *
	 * @return array<string, mixed> The finished run
	 *
	 * @throws RuntimeException When the run was not started or failed
	 */
	private function runInstall(string $set): array {
		$service = $this->container->get(self::ADMIN_SERVICE);
		$queued  = $service->start('install', $set);
		if (($queued['outcome'] ?? '') !== 'queued') {
			throw new RuntimeException((string) ($queued['message'] ?? 'The example set could not be started.'));
		}

		$service->runQueued($set);
		$run = (array) ($service->status($set) ?? []);
		if (($run['state'] ?? '') !== 'done') {
			throw new RuntimeException('Installing the example set failed: '.(string) ($run['message'] ?? 'the run did not finish.'));
		}

		return $run;
	}//end runInstall()
}//end class
