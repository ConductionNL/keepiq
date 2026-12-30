<?php

/**
 * Keepiq JWK Factory Adapter
 *
 * A thin injectable seam over web-token/jwt-library's JWKFactory. Since
 * jwt-library 5 the factory is an instance (`new JWKFactory()`, `fromKey()`);
 * the static `createFromKey()` of version 4 no longer exists.
 *
 * Wrapping it keeps JwtAuthService free of a hard-wired construction and lets
 * a test substitute the JWK construction step of the assertion-exchange path.
 *
 * @category Support
 * @package  OCA\Keepiq\Support
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Support;

use Jose\Component\Core\JWK;
use Jose\Component\KeyManagement\JWKFactory;

/**
 * Builds JWKs through the jwt-library 5 factory.
 */
class JwkFactoryAdapter {
	/**
	 * Build a JWK from a PEM-encoded key.
	 *
	 * @param string $key The PEM-encoded key
	 *
	 * @return JWK
	 */
	public function createFromKey(string $key): JWK {
		return (new JWKFactory())->fromKey(key: $key);
	}//end createFromKey()
}//end class
