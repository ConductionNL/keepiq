<?php

/**
 * Keepiq Breach Proxy Controller
 *
 * A prefix-only proxy to the Have I Been Pwned (HIBP) range API, implementing
 * the server side of the k-anonymity breach-check flow (password-health §1.5,
 * design D5). The browser computes SHA-1 of a decrypted secret value, keeps the
 * 35-character suffix locally, and sends ONLY the first 5 hash characters here.
 * This controller forwards that 5-char prefix to HIBP (with response padding)
 * and returns the suffix list verbatim — the full hash and the plaintext value
 * never reach the server. The endpoint is double-gated: an instance-wide admin
 * toggle (`breach_check_enabled`, default off) and a per-user opt-in enforced
 * client-side. Responses are public breach data keyed by prefix and are cached
 * per prefix (no user association is ever logged).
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

use OCA\Keepiq\AppInfo\Application;
use OCA\Keepiq\Kernel\Contracts\ConnectionReporterInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Prefix-only proxy to the HIBP range API (k-anonymity breach checking).
 */
class BreachProxyController extends Controller {
	/**
	 * The HIBP range API base URL. The 5-char prefix is appended.
	 *
	 * @var string
	 */
	private const HIBP_RANGE_URL = 'https://api.pwnedpasswords.com/range/';

	/**
	 * Cache TTL for a prefix response, in seconds (12 hours). Responses are
	 * public breach data keyed by prefix and carry no user association.
	 *
	 * @var int
	 */
	private const CACHE_TTL = 43200;

	/**
	 * HTTP request timeout to the upstream HIBP API, in seconds.
	 *
	 * @var int
	 */
	private const UPSTREAM_TIMEOUT = 5;

	/**
	 * The per-prefix response cache.
	 *
	 * NOT nullable. `ICacheFactory::createDistributed()` always returns an
	 * ICache — it hands back a no-op implementation when no distributed cache
	 * is configured rather than null — so the `?` this replaces described a
	 * state that could not occur, and the `null` case was never assigned.
	 *
	 * @var ICache
	 */
	private ICache $cache;

	/**
	 * Constructor for BreachProxyController.
	 *
	 * @param IRequest $request The HTTP request
	 * @param IAppConfig $appConfig The app config (admin gate)
	 * @param IClientService $clientService The HTTP client service
	 * @param ICacheFactory $cacheFactory The cache factory
	 * @param IUserSession $userSession The user session (auth posture)
	 * @param LoggerInterface $logger The logger
	 * @param ConnectionReporterInterface|null $connectionReporter Tells integriq what an upstream lookup met, or nothing when absent.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/admin-integrations/spec.md#requirement-req-keepiq-conn-003-a-report-names-a-status-code-or-a-host-and-nothing-a-user-typed
	 */
	public function __construct(
		IRequest $request,
		private IAppConfig $appConfig,
		private IClientService $clientService,
		ICacheFactory $cacheFactory,
		private IUserSession $userSession,
		private LoggerInterface $logger,
		private ?ConnectionReporterInterface $connectionReporter = null,
	) {
		parent::__construct(appName: Application::APP_ID, request: $request);
		// Namespace deliberately still `keepiq_` after the doriath -> keepiq
		// rename: an ICache key prefix, not an app id. Renaming it would only
		// throw away a warm HIBP range cache. See appinfo/info.xml.
		$this->cache = $cacheFactory->createDistributed('keepiq_breach_range');
	}//end __construct()

	/**
	 * Forward a 5-character SHA-1 prefix to the HIBP range API and return the
	 * suffix list verbatim.
	 *
	 * Owner-scope: the endpoint is authenticated (`@NoAdminRequired` — any
	 * logged-in user) and operates only on the opaque 5-char prefix the caller
	 * supplies; it touches no per-user data, so there is no per-object record to
	 * guard. The admin gate is the access control: when `breach_check_enabled`
	 * is off the endpoint returns 403 for everyone.
	 *
	 * @param string $prefix The 5-character hexadecimal SHA-1 prefix
	 *
	 * @no-admin-idor-exempt `$prefix` is not an object reference. It is a
	 * 5-character SHA-1 prefix forwarded to HaveIBeenPwned's k-anonymity range
	 * API, chosen precisely so neither this app nor the upstream can tell which
	 * password was checked. There is no addressable record for a caller-scoping
	 * guard to compare against, so the "scope the object to the caller" fix
	 * gate-7's FAIL message prescribes has no subject here. The two refusals in
	 * the body are deliberately NOT authorization: the 401 is authentication
	 * (`.github#365`) and the 403 is an instance-wide `breach_check_enabled`
	 * feature flag that answers the same way for every caller — which is why
	 * gate-7 correctly stops treating that 403 as a guard once it requires a
	 * 403 to have consulted the caller.
	 *
	 * The prefix arrives in the POST body, never in the request URI
	 * (keepiq#866). Nextcloud stamps every log line, and the web server every
	 * access-log line, with the request URI next to the user id; a prefix in
	 * the path paired the two on any line written during this request.
	 *
	 * A call that reaches the upstream reports its HTTP status to integriq's
	 * connection registry, at most once an hour while it stays the same
	 * (adopt-connection-registry). Only the status travels: never the prefix,
	 * the suffix list or the exception, whose message names the full URL. A
	 * cache hit and every refusal before the call report nothing.
	 *
	 * @NoAdminRequired
	 *
	 * @return DataResponse
	 *
	 * @openapi-status 400 403 503
	 *
	 * @spec openspec/changes/password-health/specs/password-health/spec.md#requirement-opt-in-breach-checking-via-k-anonymity
	 * @spec openspec/specs/admin-integrations/spec.md#requirement-req-keepiq-conn-003-a-report-names-a-status-code-or-a-host-and-nothing-a-user-typed
	 */
	#[NoAdminRequired]
	public function range(string $prefix = ''): DataResponse {
		$prefix = strtoupper(trim($prefix));
		$refusal = $this->refusal(prefix: $prefix);
		if ($refusal !== null) {
			return $refusal;
		}

		$cached = $this->cache->get($prefix);
		if (is_string($cached) === true) {
			return new DataResponse(data: ['suffixes' => $cached]);
		}

		return $this->lookup(prefix: $prefix);
	}//end range()

	/**
	 * Why a range lookup is refused, if it is.
	 *
	 * @param string $prefix The upper-cased, trimmed prefix
	 *
	 * @return DataResponse|null The refusal, or null when the lookup may go ahead
	 */
	private function refusal(string $prefix): ?DataResponse {
		if ($this->userSession->getUser() === null) {
			return new DataResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		// Gate 1 (instance-wide): the admin must have enabled breach checking.
		if ($this->appConfig->getValueBool(Application::APP_ID, 'breach_check_enabled', false) === false) {
			return new DataResponse(
				data: ['message' => 'Breach checking is disabled on this instance'],
				statusCode: Http::STATUS_FORBIDDEN
			);
		}

		// Validate the prefix is EXACTLY 5 hexadecimal characters — never accept
		// a longer fragment that would narrow k-anonymity, and never a value.
		if (preg_match('/^[0-9A-F]{5}$/', $prefix) !== 1) {
			return new DataResponse(
				data: ['message' => 'prefix must be exactly 5 hexadecimal characters'],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		return null;
	}//end refusal()

	/**
	 * Fetch a range from the upstream, report it and cache it.
	 *
	 * @param string $prefix The validated prefix
	 *
	 * @return DataResponse The suffixes, or 503 when the upstream failed
	 */
	private function lookup(string $prefix): DataResponse {
		try {
			$response = $this->clientService->newClient()->get(
				self::HIBP_RANGE_URL . $prefix,
				[
					'timeout' => self::UPSTREAM_TIMEOUT,
					'headers' => ['Add-Padding' => 'true'],
				]
			);
			$body = (string)$response->getBody();
		} catch (Throwable $e) {
			return $this->unavailable(exception: $e);
		}

		$this->reportLookup(httpStatus: $response->getStatusCode());
		$this->cache->set($prefix, $body, self::CACHE_TTL);

		return new DataResponse(data: ['suffixes' => $body]);
	}//end lookup()

	/**
	 * Log and report a failed upstream lookup and answer 503.
	 *
	 * @param Throwable $exception What the upstream lookup threw
	 *
	 * @return DataResponse
	 */
	private function unavailable(Throwable $exception): DataResponse {
		// Soft-degrade. Never log the prefix together with a user id
		// (privacy), and the exception is exactly that pairing: the client's
		// message names the upstream URL, which ends in the prefix, and
		// Nextcloud stamps every line with the user who typed the password
		// and with the request URI, which is why the prefix travels in the
		// body and not in this route's path (keepiq#866).
		// So the class and the HTTP status go in the line and the message
		// goes nowhere, not even as an `exception` context key, which the
		// log writer would render in full.
		$httpStatus = $this->connectionReporter?->httpStatusOf(exception: $exception);
		$this->logger->warning(
			'Keepiq: HIBP range lookup failed: ' . $exception::class . ' ' . $this->outcomeOf(httpStatus: $httpStatus),
			['app' => Application::APP_ID]
		);
		$this->reportLookup(httpStatus: $httpStatus);
		return new DataResponse(
			data: ['message' => 'Breach service unavailable'],
			statusCode: Http::STATUS_SERVICE_UNAVAILABLE
		);
	}//end unavailable()

	/**
	 * Hand the upstream's HTTP status, and nothing else, to the connection reporter.
	 *
	 * @param int|null $httpStatus The upstream's HTTP status, or null when nothing answered.
	 *
	 * @return void
	 */
	private function reportLookup(?int $httpStatus): void {
		$this->connectionReporter?->reportBreachLookup(httpStatus: $httpStatus);
	}//end reportLookup()

	/**
	 * What the upstream did, for the log, as a status or as silence.
	 *
	 * This is the half of the log line an admin reads to tell "Have I Been
	 * Pwned is down" (no answer) from "it refused us" (HTTP 429, HTTP 403).
	 * It is derived from the answer the exception carries, never from its
	 * message, so it can hold only a number.
	 *
	 * @param int|null $httpStatus The upstream's HTTP status, or null when nothing answered.
	 *
	 * @return string
	 */
	private function outcomeOf(?int $httpStatus): string {
		if ($httpStatus === null) {
			return '(no answer)';
		}

		return '(HTTP ' . $httpStatus . ')';
	}//end outcomeOf()
}//end class
