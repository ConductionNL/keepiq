<?php

/**
 * Keepiq PortalRequestGate
 *
 * @category Portal
 * @package  OCA\Keepiq\Portal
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

namespace OCA\Keepiq\Portal;

use OCA\Keepiq\Db\UsedProofNonceMapper;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\ClientDirectory;
use OCA\Keepiq\Service\Handover\HandoverSettings;
use OCP\IRequest;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\Bruteforce\MaxDelayReached;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;

/**
 * Admits a portal request to a handover endpoint, or refuses it. In order:
 * the release gate (for a reveal), brute-force delay per IP, the limits of
 * handover-hardening D3, the assertion, the client claim, the trust floor and
 * a single use of the assertion for writes, and the administrator role asked
 * again of the client directory. Every refusal is the same 404, except a
 * limit, which is 429.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-portal-endpoints-accept-only-a-verified-portal-assertion-req-pho-005
 */
class PortalRequestGate {
	public const ACTION_LIST = 'list';
	public const ACTION_LOG = 'log';
	public const ACTION_REVEAL = 'reveal';
	public const ACTION_CONFIRM = 'confirm';
	public const ACTION_ROTATION = 'rotation';

	/**
	 * The brute-force action name for failed assertions.
	 */
	public const THROTTLE_ACTION = 'keepiq_portal_handover';

	/**
	 * Limits per action: [per subject per hour, per IP per hour or 0].
	 *
	 * @var array<string, array{0: int, 1: int}>
	 */
	public const LIMITS = [
		self::ACTION_LIST => [120, 0],
		self::ACTION_LOG => [120, 0],
		self::ACTION_REVEAL => [10, 30],
		self::ACTION_CONFIRM => [20, 0],
		self::ACTION_ROTATION => [20, 0],
	];

	/**
	 * Actions that change something: trust floor and single-use assertion.
	 *
	 * @var array<int, string>
	 */
	private const WRITES = [self::ACTION_REVEAL, self::ACTION_CONFIRM, self::ACTION_ROTATION];

	private const HOUR = 3600;

	/**
	 * Constructor.
	 *
	 * @param PortalAssertionVerifier $verifier  The assertion verifier
	 * @param HandoverSettings        $settings  The handover settings
	 * @param ClientDirectory         $directory The client directory
	 * @param UsedProofNonceMapper    $usedJtis  Single-use assertion ids
	 * @param IThrottler              $throttler Brute-force delay
	 * @param ILimiter                $limiter   Rate limits
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private PortalAssertionVerifier $verifier,
		private HandoverSettings $settings,
		private ClientDirectory $directory,
		private UsedProofNonceMapper $usedJtis,
		private IThrottler $throttler,
		private ILimiter $limiter,
	) {
	}//end __construct()

	/**
	 * Admit a request for an action, or throw.
	 *
	 * @param IRequest $request The request
	 * @param string   $action  One of the ACTION_ constants
	 *
	 * @return PortalSubject
	 *
	 * @throws HandoverException 404 on any refusal, 429 over a limit
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-portal-endpoints-accept-only-a-verified-portal-assertion-req-pho-005
	 */
	public function admit(IRequest $request, string $action): PortalSubject {
		if ($action === self::ACTION_REVEAL && $this->settings->isEnabled() === false) {
			throw new HandoverException(message: 'Not found', check: 'disabled');
		}

		$ipAddress = $request->getRemoteAddress();
		$this->delay(ipAddress: $ipAddress);
		[$perSubject, $perIp] = self::LIMITS[$action];
		if ($perIp > 0) {
			$this->limit(bucket: $action . '_ip', limit: $perIp, key: $ipAddress);
		}

		$claims = $this->verifier->verify(jwt: (string)$request->getHeader(PortalAssertionVerifier::HEADER));
		if ($claims === null) {
			$this->throttler->registerAttempt(self::THROTTLE_ACTION, $ipAddress);
			throw new HandoverException(message: 'Not found', check: 'assertion');
		}

		$subjectRef = (string)$claims['sub'];
		$this->limit(bucket: $action . '_subject', limit: $perSubject, key: $subjectRef);

		return $this->subject(claims: $claims, action: $action);
	}//end admit()

	/**
	 * The client claim, trust, single use and role checks.
	 *
	 * @param array<string, mixed> $claims The verified claims
	 * @param string               $action The action
	 *
	 * @return PortalSubject
	 *
	 * @throws HandoverException 404
	 */
	private function subject(array $claims, string $action): PortalSubject {
		$subjectRef = (string)$claims['sub'];
		$client     = $claims['clientOrganisation'] ?? null;
		if (is_string($client) === false || $client === '') {
			throw new HandoverException(message: 'Not found', check: 'client_claim');
		}

		$trust   = (string)($claims['trust'] ?? '');
		$context = ['subjectRef' => $subjectRef, 'clientOrganisationId' => $client];
		try {
			$contact = $this->administratorOf(claims: $claims, action: $action, client: $client);
		} catch (HandoverException $refused) {
			throw new HandoverException(message: 'Not found', check: $refused->getCheck(), context: $context);
		}

		return new PortalSubject(
			subjectRef: $subjectRef,
			clientOrganisationId: $client,
			trust: $trust,
			name: (string)$contact['name'],
		);
	}//end subject()

	/**
	 * The contact that administers the client, after the trust and single-use
	 * checks a write needs.
	 *
	 * @param array<string, mixed> $claims The verified claims
	 * @param string               $action The action
	 * @param string               $client The client organisation the claims name
	 *
	 * @return array<string, mixed> The administrator
	 *
	 * @throws HandoverException 404
	 */
	private function administratorOf(array $claims, string $action, string $client): array {
		if (in_array($action, self::WRITES, true) === true) {
			$this->assertTrust(trust: (string)($claims['trust'] ?? ''));
			$this->claimOnce(claims: $claims);
		}

		$contact = $this->directory->administrator(clientOrganisationId: $client, subjectRef: (string)$claims['sub']);
		if ($contact === null) {
			throw new HandoverException(message: 'Not found', check: 'role');
		}

		return $contact;
	}//end administratorOf()

	/**
	 * Refuse a trust below the configured floor.
	 *
	 * @param string $trust The assertion's trust
	 *
	 * @return void
	 *
	 * @throws HandoverException 404
	 */
	private function assertTrust(string $trust): void {
		$levels = HandoverSettings::TRUST_LEVELS;
		$rank   = array_search($trust, $levels, true);
		$floor  = array_search($this->settings->minTrust(), $levels, true);
		if ($rank === false || $floor === false || $rank < $floor) {
			throw new HandoverException(message: 'Not found', check: 'trust');
		}
	}//end assertTrust()

	/**
	 * Take an assertion's jti once.
	 *
	 * @param array<string, mixed> $claims The verified claims
	 *
	 * @return void
	 *
	 * @throws HandoverException 404 on a missing or reused jti
	 */
	private function claimOnce(array $claims): void {
		$jti = $claims['jti'] ?? null;
		if (is_string($jti) === false || $jti === '') {
			throw new HandoverException(message: 'Not found', check: 'jti');
		}

		$taken = $this->usedJtis->claim(hash('sha256', 'keepiq-portal-jti|' . $jti), ((int)$claims['exp'] + self::HOUR));
		if ($taken === false) {
			throw new HandoverException(message: 'Not found', check: 'replay');
		}
	}//end claimOnce()

	/**
	 * Wait out the brute-force delay for an IP, or refuse at the maximum.
	 *
	 * @param string $ipAddress The IP address
	 *
	 * @return void
	 *
	 * @throws HandoverException 429
	 */
	private function delay(string $ipAddress): void {
		try {
			$this->throttler->sleepDelayOrThrowOnMax($ipAddress, self::THROTTLE_ACTION);
		} catch (MaxDelayReached) {
			throw new HandoverException(message: 'Too many requests', status: 429, check: 'throttled');
		}
	}//end delay()

	/**
	 * Count one request against an hourly limit.
	 *
	 * @param string  $bucket The limit's name
	 * @param integer $limit  Requests per hour
	 * @param string  $key    The subject ref or IP address
	 *
	 * @return void
	 *
	 * @throws HandoverException 429
	 */
	private function limit(string $bucket, int $limit, string $key): void {
		try {
			$this->limiter->registerAnonRequest('keepiq_handover_' . $bucket, $limit, self::HOUR, $key);
		} catch (IRateLimitExceededException) {
			throw new HandoverException(message: 'Too many requests', status: 429, check: 'throttled');
		}
	}//end limit()
}//end class
