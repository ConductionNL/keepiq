<?php

/**
 * Keepiq New Secret Type
 *
 * The definition of a custom secret type as a caller asks for it: its name,
 * label, scope and the fields an item of the type carries. Who asks, and
 * whether they may, travels beside it.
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
 * The definition handed to SecretTypeService::createType().
 *
 * @spec openspec/specs/admin-secret-types/spec.md#requirement-item-type-definitions
 */
final class NewSecretType {

	/**
	 * Capture the definition.
	 *
	 * @param string                  $name   The unique type name
	 * @param string                  $label  The human-readable label
	 * @param string                  $scope  The scope (user or global)
	 * @param array<mixed>|null       $fields The fields an item of this type carries
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $label,
		public readonly string $scope,
		public readonly array|null $fields=null,
	) {
	}//end __construct()
}//end class
