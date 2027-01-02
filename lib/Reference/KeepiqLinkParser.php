<?php

/**
 * Keepiq Link Parser
 *
 * Reads a pasted URL and says whether it is a Keepiq route, and which. Every
 * route in src/manifest.json that names one item is matched, and so are the
 * bearer routes (one-time sends, link shares, share requests), which are
 * matched only so that nothing else fetches them for a preview.
 *
 * @category Reference
 * @package  OCA\Keepiq\Reference
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Reference;

use OCP\IURLGenerator;

/**
 * Parses Keepiq links.
 *
 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
 */
class KeepiqLinkParser {

	/**
	 * Route patterns after /apps/keepiq/, to the kind they point at.
	 */
	private const ROUTES = [
		'~^secrets/([^/?#]+)~' => KeepiqLink::KIND_SECRET,
		'~^archive/([^/?#]+)~' => KeepiqLink::KIND_SECRET,
		'~^folders/[^/?#]+/([^/?#]+)~' => KeepiqLink::KIND_SECRET,
		'~^folders/([^/?#]+)/?(?:[?#]|$)~' => KeepiqLink::KIND_FOLDER,
		'~^applications/([^/?#]+)~' => KeepiqLink::KIND_APPLICATION,
		'~^send/([^/?#]+)~' => KeepiqLink::KIND_BEARER,
		'~^share/link/([^/?#]+)~' => KeepiqLink::KIND_BEARER,
		'~^share/request/([^/?#]+)~' => KeepiqLink::KIND_BEARER,
	];

	/**
	 * @param IURLGenerator $urlGenerator Builds this instance's absolute URLs
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function __construct(
		private IURLGenerator $urlGenerator,
	) {
	}//end __construct()

	/**
	 * Parse a URL into a Keepiq link, or null when it is not one.
	 *
	 * @param string $url The pasted URL
	 *
	 * @return KeepiqLink|null
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function parse(string $url): ?KeepiqLink {
		$path = $this->appPath(url: $url);
		if ($path === null) {
			return null;
		}

		foreach (self::ROUTES as $pattern => $kind) {
			if (preg_match($pattern, $path, $match) === 1) {
				return new KeepiqLink(kind: $kind, id: rawurldecode($match[1]));
			}
		}

		return null;
	}//end parse()

	/**
	 * The part of the URL after this instance's /apps/keepiq/, or null.
	 *
	 * @param string $url The pasted URL
	 *
	 * @return string|null
	 */
	private function appPath(string $url): ?string {
		$base = rtrim($this->urlGenerator->getAbsoluteURL('/'), '/');
		foreach ([$base . '/index.php/apps/keepiq/', $base . '/apps/keepiq/'] as $prefix) {
			if (str_starts_with($url, $prefix) === true) {
				return substr($url, strlen($prefix));
			}
		}

		return null;
	}//end appPath()
}//end class
