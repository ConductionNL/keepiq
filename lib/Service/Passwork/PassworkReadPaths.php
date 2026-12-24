<?php

/**
 * Keepiq PassworkReadPaths
 *
 * The read paths the Passwork call proxy lets through (passwork-sync design D2).
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Passwork
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service\Passwork;

use OCA\Keepiq\Exception\PassworkSyncException;

/**
 * Decides whether a proxy request reads Passwork, and names its path template.
 *
 * Only the GET paths of design D2 pass, and `POST /api/v1/batch` when every
 * sub-request is a GET on one of them. The template (ids replaced by `{id}`)
 * is what the proxy logs, so no vault, item or attachment id reaches a log.
 */
class PassworkReadPaths {

	/**
	 * The batch path, the only POST the proxy accepts.
	 */
	public const BATCH_PATH = '/api/v1/batch';

	/**
	 * An id segment: Passwork ids are hex object ids; letters, digits, `-` and `_` cover them.
	 */
	private const ID = '[A-Za-z0-9_-]{1,64}';

	/**
	 * The GET path templates of design D2, keyed by their pattern.
	 *
	 * @var array<string, string>
	 */
	private const READ_PATHS = [
		'#^/api/v1/users/master-key/options$#'                     => '/api/v1/users/master-key/options',
		'#^/api/v1/users/keys$#'                                   => '/api/v1/users/keys',
		'#^/api/v1/vaults$#'                                       => '/api/v1/vaults',
		'#^/api/v1/vaults/' . self::ID . '$#'                      => '/api/v1/vaults/{id}',
		'#^/api/v1/folders$#'                                      => '/api/v1/folders',
		'#^/api/v1/items/search$#'                                 => '/api/v1/items/search',
		'#^/api/v1/items/' . self::ID . '$#'                       => '/api/v1/items/{id}',
		'#^/api/v1/items/' . self::ID . '/attachment/' . self::ID . '$#' => '/api/v1/items/{id}/attachment/{attachmentId}',
	];

	/**
	 * Check one proxy request and return the path template to log.
	 *
	 * @param string $method The HTTP method the browser asked for.
	 * @param string $path   The Passwork path, without a query string.
	 * @param mixed  $body   The request body; only a batch carries one.
	 *
	 * @return string The path template.
	 *
	 * @throws PassworkSyncException 400 naming the refused method and path.
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
	 */
	public function templateFor(string $method, string $path, mixed $body=null): string {
		$method = strtoupper(trim($method));
		if ($method === 'POST' && $path === self::BATCH_PATH) {
			$this->assertReadOnlyBatch(body: $body);
			return self::BATCH_PATH;
		}

		$template = $this->readTemplate(path: $path);
		if ($method !== 'GET' || $template === null) {
			throw new PassworkSyncException(
				message: 'Passwork sync reads only; refused: ' . $method . ' ' . $this->shown(path: $path),
				status: 400,
				check: 'refused-path'
			);
		}

		return $template;
	}//end templateFor()

	/**
	 * Refuse a batch unless every sub-request is a GET on a read path.
	 *
	 * @param mixed $body The batch body, `{ requests: [{ method, relativeUrl }] }`.
	 *
	 * @return void
	 *
	 * @throws PassworkSyncException 400 naming the first refused sub-request.
	 */
	private function assertReadOnlyBatch(mixed $body): void {
		foreach ($this->batchRequests(body: $body) as $request) {
			$this->assertReadOnlyRequest(request: $request);
		}
	}//end assertReadOnlyBatch()

	/**
	 * The sub-requests of a batch body.
	 *
	 * @param mixed $body The batch body.
	 *
	 * @return array<mixed> The sub-requests.
	 *
	 * @throws PassworkSyncException 400 when the body holds no list of requests.
	 */
	private function batchRequests(mixed $body): array {
		$requests = null;
		if (is_array($body) === true) {
			$requests = ($body['requests'] ?? null);
		}

		if (is_array($requests) === false || $requests === []) {
			throw new PassworkSyncException(message: 'A Passwork batch needs a list of requests', status: 400, check: 'refused-path');
		}

		return $requests;
	}//end batchRequests()

	/**
	 * Refuse one sub-request unless it is a GET on a read path.
	 *
	 * @param mixed $request The sub-request.
	 *
	 * @return void
	 *
	 * @throws PassworkSyncException 400 naming the refused sub-request.
	 */
	private function assertReadOnlyRequest(mixed $request): void {
		$method = '';
		$url    = '';
		if (is_array($request) === true) {
			$method = strtoupper(trim((string) ($request['method'] ?? '')));
			$url    = (string) ($request['relativeUrl'] ?? ($request['url'] ?? ''));
		}

		$path = (string) parse_url($url, PHP_URL_PATH);
		if ($method !== 'GET' || $this->readTemplate(path: $path) === null) {
			throw new PassworkSyncException(
				message: 'Passwork sync reads only; refused in batch: ' . $method . ' ' . $this->shown(path: $path),
				status: 400,
				check: 'refused-path'
			);
		}
	}//end assertReadOnlyRequest()

	/**
	 * The template of a read path, or null when the path is not one.
	 *
	 * @param string $path The path.
	 *
	 * @return string|null
	 */
	private function readTemplate(string $path): ?string {
		foreach (self::READ_PATHS as $pattern => $template) {
			if (preg_match($pattern, $path) === 1) {
				return $template;
			}
		}

		return null;
	}//end readTemplate()

	/**
	 * A refused path as it may be shown back: printable, and short.
	 *
	 * @param string $path The path.
	 *
	 * @return string
	 */
	private function shown(string $path): string {
		return substr((string) preg_replace('/[^\x21-\x7E]/', '', $path), 0, 120);
	}//end shown()
}//end class
