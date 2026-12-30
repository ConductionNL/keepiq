<?php

/**
 * Keepiq JWK Factory Adapter
 *
 * A thin injectable seam over web-token/jwt-library's JWKFactory, whose key
 * construction entry points are static factory methods with no instance API
 * (vendor/web-token/jwt-library/KeyManagement/JWKFactory.php declares
 * `public static function createFromKey()` and siblings; the class is never
 * instantiated).
 *
 * Wrapping it keeps JwtAuthService free of a hard-wired static call and lets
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
 * Builds JWKs through instance methods.
 *
 * The one place in the app that reaches Jose\Component\KeyManagement\JWKFactory.
 * Since web-token 5 the factory is an instance API (`fromKey()` replaces the
 * static `createFromKey()`), so callers keep injecting this adapter.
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
