<?php

/**
 * Keepiq New Application
 *
 * The application a caller asks to register: its name, description, type and
 * the CSR it brings. Who asks, and whether they are an administrator, travels
 * beside it.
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
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

/**
 * The application handed to ApplicationService::register().
 *
 * @spec openspec/changes/implement-application-mgmt/tasks.md#task-3.2
 */
final class NewApplication {

	/**
	 * Capture the application.
	 *
	 * @param string      $name        The human-readable name
	 * @param string|null $description Optional free-form description
	 * @param string      $type        Application type (internal|external)
	 * @param string|null $csr         Optional PKCS#10 CSR
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string $name,
		public readonly string|null $description,
		public readonly string $type,
		public readonly string|null $csr,
	) {
	}//end __construct()
}//end class
