<?php

/**
 * Keepiq ExtensionController
 *
 * The thin server surface the browser extension needs on top of the existing
 * always-E2E secret endpoints (browser-extension-autofill §1). The extension is
 * a SECOND end-to-end client (ADR-003): it authenticates with the paired
 * Nextcloud app-password, and this controller returns only the SAME encrypted
 * blobs the web client gets — plaintext `name`/`url` for matching, ciphertext
 * `key`/`login`/`additionalFields` that only the extension can decrypt. There is
 * NO server-side decrypt path here.
 *
 * @category Controller
 * @package  OCA\Keepiq\Controller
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

namespace OCA\Keepiq\Controller;

use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Service\PrivilegedAccess\PrivilegedCopyGate;
use OCA\Keepiq\Service\PrivilegedAccess\ServedTo;
use OCA\Keepiq\Service\SecretUrlService;
use OCA\Keepiq\Kernel\Contracts\AdminSettingsServiceInterface;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Pairing + URL-match surface for the browser extension.
 */
class ExtensionController extends Controller {
	/**
	 * Maximum match rows returned in one lookup.
	 */
	private const MATCH_LIMIT = 200;

	/**
	 * Multi-label public suffixes for the coarse registrable-domain term. This
	 * is only a SUPERSET filter — the extension re-ranks precisely client-side,
	 * so an over-broad term merely widens the candidate list, never mis-fills.
	 *
	 * @var string[]
	 */
	private const MULTI_LABEL_SUFFIXES = [
		'co.uk',
		'org.uk',
		'gov.uk',
		'ac.uk',
		'co.jp',
		'com.au',
		'net.au',
		'com.br',
		'co.nz',
		'co.za',
		'com.mx',
		'co.in',
		'gov.nl',
	];

	/**
	 * Constructor for ExtensionController.
	 *
	 * @param IRequest $request The request
	 * @param SecretMapper $secretMapper The secret mapper
	 * @param IUserSession $userSession The user session
	 * @param AdminSettingsServiceInterface $adminSettings The admin settings (extension idle maximum)
	 * @param IAppManager $appManager The app manager (server version for the pairing handshake)
	 * @param SecretUrlService|null $urls The extra website addresses a match carries
	 * @param PrivilegedCopyGate|null $privilegedGate Withholds a privileged copy outside its approved window
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private SecretMapper $secretMapper,
		private IUserSession $userSession,
		private AdminSettingsServiceInterface $adminSettings,
		private IAppManager $appManager,
		private ?SecretUrlService $urls = null,
		private ?PrivilegedCopyGate $privilegedGate = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Resolve the session/app-password user id, or null when unauthenticated.
	 *
	 * @return string|null
	 */
	private function uid(): ?string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}

		return $user->getUID();
	}//end uid()

	/**
	 * Pair: confirm the app-password authenticates and advertise the extension
	 * capabilities. No new long-lived Keepiq credential is minted — the pairing
	 * IS the Nextcloud app-password, revocable from NC security settings.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/browser-extension-autofill/spec.md#requirement-pairing-against-the-nextcloud-session
	 * @spec openspec/specs/extension-store-release/spec.md#requirement-the-extension-checks-the-server-version-on-pairing
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function pair(): JSONResponse {
		$uid = $this->uid();
		if ($uid === null) {
			return new JSONResponse(data: ['error' => 'unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		return new JSONResponse(
			data: [
				'ok' => true,
				'user' => $uid,
				'apiVersion' => 1,
				// The extension compares this with its minimum and asks for a
				// server update instead of failing on a missing route.
				'serverVersion' => $this->appManager->getAppVersion(AppIdentity::APP_ID),
				'capabilities' => ['match', 'autofill', 'passkey-provider', 'totp', 'totp-field', 'passkeys-field'],
			]
		);
	}//end pair()

	/**
	 * Unpair: pairing is the NC app-password. The extension deletes it itself
	 * through Nextcloud's DELETE /ocs/v2.php/core/apppassword right after this
	 * call, which needs no Keepiq code. This endpoint is the acknowledgement.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/browser-extension-autofill/spec.md#scenario-revocation-is-native
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function unpair(): JSONResponse {
		if ($this->uid() === null) {
			return new JSONResponse(data: ['error' => 'unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		return new JSONResponse(data: ['ok' => true, 'note' => 'Revoke the app-password in Nextcloud security settings to fully unpair.']);
	}//end unpair()

	/**
	 * The organisation's extension policy: the longest idle lock delay a user
	 * may pick. The extension reads it on every unlock and uses the lower of
	 * the user's choice and this maximum.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/browser-extension-autofill/spec.md#requirement-user-chosen-idle-lock-period-with-an-administrator-maximum
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function policy(): JSONResponse {
		if ($this->uid() === null) {
			return new JSONResponse(data: ['error' => 'unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		return new JSONResponse(data: ['maxIdleMinutes' => $this->adminSettings->extensionMaxIdleMinutes()]);
	}//end policy()

	/**
	 * Coarse registrable domain (eTLD+1 approximation) of a host, used as the
	 * superset match term. The extension refines precisely client-side.
	 *
	 * @param string $host The hostname
	 *
	 * @return string
	 */
	private function registrableDomain(string $host): string {
		$host = strtolower(trim($host));
		if ($host === '' || strpos($host, '.') === false) {
			return $host;
		}

		$parts = explode('.', $host);
		$lastTwo = implode('.', array_slice($parts, -2));
		if (count($parts) >= 3 && in_array($lastTwo, self::MULTI_LABEL_SUFFIXES, true) === true) {
			return implode('.', array_slice($parts, -3));
		}

		return $lastTwo;
	}//end registrableDomain()

	/**
	 * Match: return the caller's secret rows whose plaintext `url`/`name` match
	 * the given host. Returns BLOBS ONLY (ciphertext `key`/`login`); the
	 * extension decrypts the chosen one client-side (browser-extension-autofill
	 * §1.2).
	 *
	 * @param string $host The active tab host or origin
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/browser-extension-autofill/spec.md#requirement-url-matched-listing-decrypt-on-demand
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function match(string $host = ''): JSONResponse {
		$uid = $this->uid();
		if ($uid === null) {
			return new JSONResponse(data: ['error' => 'unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$host = $this->bareHost(origin: $host);
		if ($host === '') {
			return new JSONResponse(data: ['error' => 'host is required'], statusCode: Http::STATUS_BAD_REQUEST);
		}

		$term = $this->registrableDomain(host: $host);
		$secrets = $this->secretMapper->searchByNameOrUrl(ownerType: 'user', ownerId: $uid, term: $term, limit: self::MATCH_LIMIT);

		$items = $this->servableItems(secrets: $secrets, uid: $uid);

		return new JSONResponse(data: ['items' => $items, 'host' => $host, 'term' => $term]);
	}//end match()

	/**
	 * The lowercase host of a host or full origin, without scheme or path.
	 *
	 * @param string $origin The active tab host or origin
	 *
	 * @return string
	 */
	private function bareHost(string $origin): string {
		$host = strtolower(trim($origin));
		$host = preg_replace('#^[a-z]+://#', '', $host) ?? $host;

		return explode('/', $host)[0];
	}//end bareHost()

	/**
	 * The matched secret rows the extension may be served, with every address of each login.
	 *
	 * A recipient's copy of a privileged login fills only inside an approved window and address range; a refused
	 * fill is audited (capability-requirements-from-the-matrix 3.1).
	 *
	 * @param iterable $secrets The matched secret rows
	 * @param string $uid The caller's user id
	 *
	 * @return array<int,mixed>
	 */
	private function servableItems(iterable $secrets, string $uid): array {
		$items = [];
		foreach ($secrets as $secret) {
			$item = $secret->jsonSerialize();
			if ($this->privilegedGate !== null) {
				$item = $this->privilegedGate->servable(secret: $secret, data: $item, to: (new ServedTo(userId: $uid, channel: 'extension'))->audited());
			}

			$items[] = $item;
		}

		if ($this->urls === null) {
			return $items;
		}

		// Every address of a login, so the extension scores each (vault-website-addresses).
		return $this->urls->withUrls(items: $items);
	}//end servableItems()
}//end class
