<?php

/**
 * Pass-through shadows of global functions for OCA\Keepiq\Service, switched by FunctionShadow.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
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

use OCA\Keepiq\Tests\Support\FunctionShadow;

if (function_exists('OCA\\Keepiq\\Service\\openssl_pkey_get_details') === false) {
	/**
	 * Shadow of \openssl_pkey_get_details().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function openssl_pkey_get_details(mixed ...$args): mixed {
		return FunctionShadow::call('openssl_pkey_get_details', $args);
	}
}

if (function_exists('OCA\\Keepiq\\Service\\openssl_x509_parse') === false) {
	/**
	 * Shadow of \openssl_x509_parse().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function openssl_x509_parse(mixed ...$args): mixed {
		return FunctionShadow::call('openssl_x509_parse', $args);
	}
}

if (function_exists('OCA\\Keepiq\\Service\\class_exists') === false) {
	/**
	 * Shadow of \class_exists().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function class_exists(mixed ...$args): mixed {
		return FunctionShadow::call('class_exists', $args);
	}
}

if (function_exists('OCA\\Keepiq\\Service\\preg_split') === false) {
	/**
	 * Shadow of \preg_split().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function preg_split(mixed ...$args): mixed {
		return FunctionShadow::call('preg_split', $args);
	}
}
