<?php

/**
 * Keepiq Cloud Id Form
 *
 * The form two federated cloud ids are compared in (sharing-federated-recipients).
 * A cloud id splits into user and remote at the last `@` before its first `/` or `:`, as Nextcloud's CloudIdManager splits it.
 * A user part may therefore hold an `@`, as in `alice@example.com@cloud.example`.
 * Nextcloud writes a user's own cloud id with the scheme on an http instance (`bob@http://cloud.example`) and without it on https.
 * A typed or resolved cloud id has none.
 * They are compared as `user@host[:port][/path]`, with the scheme and trailing slashes dropped and only the host's ASCII letters lowercased.
 * The user part and the path keep their case.
 * A remote whose host is empty or holds an `@` has no canonical form, as that `@` would move the split once the scheme's `:` is gone.
 * So `a@http://b@c.example` is not `a@b@c.example`.
 * Nor has a host that ends in `:`, as an empty port or a second scheme (`bob@http://https://x`) leaves it, where Nextcloud reads another host.
 * Nor has an id with a `\`, which Nextcloud reads as `/` before it splits; the ids Nextcloud gives out never hold one.
 * A `/index.php`, which Nextcloud cuts off before it splits, stays part of the path here, so such an id does not match the id without it.
 * An id with `//index.php` has no canonical form: there Nextcloud's cut can reach into the scheme,
 * so it reads another host (`bob@http://index.php.evil.example` is `bob@http:` to Nextcloud).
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
 * Canonical form of a federated cloud id.
 *
 * @spec openspec/specs/federated-sharing/spec.md#requirement-certificate-lookup-is-signed-allowlisted-and-verified-in-the-browser
 */
final class CloudIdForm {
	/**
	 * The canonical form, or '' when there is no `user@remote`, the id holds a `\`, or the remote's host is empty, ends in `:` or holds an `@`.
	 * Unlike Nextcloud, it keeps a `/index.php` in the path.
	 *
	 * @param string $cloudId A cloud id
	 *
	 * @return string
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-certificate-lookup-is-signed-allowlisted-and-verified-in-the-browser
	 */
	public function canonical(string $cloudId): string {
		$parts = $this->split(cloudId: $cloudId);
		if ($parts === null || $this->refusedText(cloudId: $cloudId) === true) {
			return '';
		}

		$remote = rtrim((string)preg_replace('#^https?://#i', '', $parts[1]), '/');
		$host = explode('/', $remote, 2)[0];
		if ($this->validHost(host: $host) === false) {
			return '';
		}

		return $parts[0] . '@' . strtolower($host) . substr($remote, strlen($host));
	}//end canonical()

	/**
	 * Whether the cloud id holds a `\`, which Nextcloud reads as `/`, or `//index.php`, where Nextcloud's cut can reach into the scheme.
	 *
	 * @param string $cloudId A cloud id
	 *
	 * @return bool
	 */
	private function refusedText(string $cloudId): bool {
		return str_contains($cloudId, '\\') === true || str_contains($cloudId, '//index.php') === true;
	}//end refusedText()

	/**
	 * Whether a remote's host is not empty, does not start or end with `:` and holds no `@`.
	 *
	 * @param string $host The remote up to its first `/`
	 *
	 * @return bool
	 */
	private function validHost(string $host): bool {
		return $host !== '' && $host[0] !== ':' && str_ends_with($host, ':') === false && str_contains($host, '@') === false;
	}//end validHost()

	/**
	 * User and remote, split at the last `@` before the first `/` or `:` as Nextcloud does, or null when either is empty.
	 *
	 * @param string $cloudId A cloud id
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private function split(string $cloudId): ?array {
		$atSign = strrpos(substr($cloudId, 0, strcspn($cloudId, '/:')), '@');
		if ($atSign === false || $atSign === 0 || $atSign === strlen($cloudId) - 1) {
			return null;
		}

		return [substr($cloudId, 0, $atSign), substr($cloudId, $atSign + 1)];
	}//end split()

	/**
	 * Whether two cloud ids name the same user on the same instance.
	 *
	 * @param string $first A cloud id
	 * @param string $second Another
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-certificate-lookup-is-signed-allowlisted-and-verified-in-the-browser
	 */
	public function same(string $first, string $second): bool {
		$canonical = $this->canonical(cloudId: $first);

		return $canonical !== '' && $canonical === $this->canonical(cloudId: $second);
	}//end same()
}//end class
