<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 * @author   Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use Throwable;

/**
 * The label and type of the secret a link share points at, for a class that holds
 * a SecretMapper in `$this->secretMapper`. Never the value.
 *
 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-link-page-says-who-sent-what-before-it-asks-for-the-passphrase-req-ksr-002
 */
trait ReadsSecretLabel
{
	/**
	 * The secret's name and type id; both null when the secret is gone (the snapshot outlives it).
	 *
	 * @param string $secretId The secret ID
	 *
	 * @return array{0: ?string, 1: ?string}
	 *
	 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-link-page-says-who-sent-what-before-it-asks-for-the-passphrase-req-ksr-002
	 */
	private function secretLabelAndType(string $secretId): array {
		try {
			$secret = $this->secretMapper->findById($secretId);
		} catch (Throwable) {
			return [null, null];
		}

		return [$secret->getName(), $secret->getTypeId()];
	}//end secretLabelAndType()
}//end trait
