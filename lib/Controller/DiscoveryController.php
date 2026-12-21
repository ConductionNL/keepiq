<?php

/**
 * Keepiq Machine API Discovery Controller
 *
 * Serves the unauthenticated, machine-readable discovery document at
 * `GET /api/v1/app/.well-known/keepiq`, and at the pre-rename
 * `.well-known/doriath` until that path is retired. A consumer configures one base
 * URL plus its application id and private key, fetches this document, and
 * derives every contract URL (token endpoint, grant type, assertion
 * requirements, secret endpoints, envelope formats) without reading
 * Keepiq source. The document carries no instance-private data.
 *
 * BOTH PATHS ARE SERVED, and the pre-rename one is not going away yet. This
 * is the one URL a machine consumer is configured with by hand — everything
 * else it uses is derived from the document this endpoint returns — so moving
 * it would break every configured consumer at once. Serving both instead is
 * additive: the document names the canonical path in `discoveryPath`, so a
 * consumer re-points itself without anyone coordinating a change window, and
 * `deprecatedDiscoveryPaths[].removedInAppVersion` says when the old one
 * stops. Every hit on it is logged so the migration is observable.
 *
 * The old path retires at Application::PRE_STABLE_COMPAT_REMOVED_IN, together
 * with the `doriath-machine-secret-v1` envelope name and the `aud=doriath`
 * claim — not at a future apiVersion. Nothing stable has shipped, so there is
 * no released contract a version bump would protect; PreStableCompatDeadlineTest
 * fails the build if any of the three outlives that version.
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

use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\AudiencePolicyInterface;
use OCA\Keepiq\Kernel\Contracts\FederationRootServiceInterface;
use OCA\Keepiq\Kernel\Contracts\JwtAuthServiceInterface;
use OCA\Keepiq\Kernel\Contracts\MachineSecretEnvelopeServiceInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Public discovery endpoint for the machine secret-store API.
 *
 * @spec openspec/changes/openconnector-secret-store-api/specs/secret-store-api/spec.md
 */
class DiscoveryController extends Controller {

	/**
	 * The machine API version this document describes.
	 *
	 * @var int
	 */
	public const API_VERSION = 1;

	/**
	 * The discovery path this document advertises as canonical.
	 *
	 * @var string
	 */
	public const CANONICAL_DISCOVERY_PATH = '/api/v1/app/.well-known/keepiq';

	/**
	 * The pre-rename discovery path, still served and now deprecated.
	 *
	 * @var string
	 */
	public const DEPRECATED_DISCOVERY_PATH = '/api/v1/app/.well-known/doriath';

	/**
	 * The app version in which DEPRECATED_DISCOVERY_PATH stops being served.
	 *
	 * @var string
	 */
	public const DEPRECATED_PATH_REMOVED_IN = AppIdentity::PRE_STABLE_COMPAT_REMOVED_IN;

	/**
	 * Constructor for DiscoveryController.
	 *
	 * @param IRequest $request The HTTP request
	 * @param IURLGenerator $urlGenerator The URL generator
	 * @param IAppConfig|null $appConfig The app config (lease policy advert)
	 * @param LoggerInterface|null $logger Logger for the deprecated-path warning
	 * @param FederationRootServiceInterface|null $federationRoot Root fingerprint and version gate for federation
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private IURLGenerator $urlGenerator,
		private ?IAppConfig $appConfig = null,
		private ?LoggerInterface $logger = null,
		private ?FederationRootServiceInterface $federationRoot = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Return the machine API discovery document.
	 *
	 * Public (no auth): it reveals only endpoint shapes and assertion
	 * requirements, nothing instance-private. The token endpoint is
	 * published as an absolute URL so a consumer can use it directly as
	 * the assertion `aud` claim when the deployment opts into URL-bound
	 * audiences (the default audience string remains the value documented
	 * in the consumption recipe).
	 *
	 * Rate-limit rationale: this is a discovery document — clients fetch it to
	 * learn the endpoints, which is the point of publishing it. The limit is a
	 * ceiling only, no counter: nothing here is a credential.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/openconnector-secret-store-api/specs/secret-store-api/spec.md
	 * @spec openspec/specs/secret-store-api/spec.md#requirement-an-application-reads-its-own-certificate
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function document(): JSONResponse {
		$tokenEndpoint = $this->urlGenerator->linkToRoute('keepiq.applicationToken.exchange');

		return new JSONResponse(
			data: [
				...$this->heading(tokenEndpoint: $tokenEndpoint),
				'assertion' => $this->assertion(audienceUrl: $this->urlGenerator->getAbsoluteURL($tokenEndpoint)),
				'secrets' => $this->secretRoutes(),
				// Federated recipients (sharing-federated-recipients D1): a
				// partner's administrator reads this root fingerprint and
				// compares it out of band before pinning this instance.
				'federation' => $this->federation(),
				...$this->capabilities(),
				// Machine leases (machine-secret-leases §3.3): additive
				// advert of the instance lease policy — no envelope or
				// addressing change.
				'lease' => $this->leasePolicy(),
			]
		);
	}//end document()

	/**
	 * The version, the discovery paths and the token grant of the document.
	 *
	 * @param string $tokenEndpoint The token endpoint's route
	 *
	 * @return array<string,mixed>
	 */
	private function heading(string $tokenEndpoint): array {
		return [
			'apiVersion' => self::API_VERSION,
			// The path to fetch this document from. A consumer configured
			// with the pre-rename path can re-point itself from here
			// before that path is retired.
			'discoveryPath' => self::CANONICAL_DISCOVERY_PATH,
			'deprecatedDiscoveryPaths' => $this->deprecatedPaths(),
			'tokenEndpoint' => $tokenEndpoint,
			'grantType' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
		];
	}//end heading()

	/**
	 * The pre-rename discovery path and the version that retires it.
	 *
	 * @return array<int,array<string,string>>
	 */
	private function deprecatedPaths(): array {
		return [
			[
				'value' => self::DEPRECATED_DISCOVERY_PATH,
				'removedInAppVersion' => self::DEPRECATED_PATH_REMOVED_IN,
			],
		];
	}//end deprecatedPaths()

	/**
	 * The assertion contract: algorithm, lifetime and audiences.
	 *
	 * `audience` is the value to SEND; `acceptedAudiences` is what this instance will honour. Both are additive
	 * within the current apiVersion: a consumer reading `audience` converges on the canonical name, and one still
	 * sending a deprecated value keeps working until the version named in `deprecatedAudiences[].removedInAppVersion`.
	 *
	 * @param string $audienceUrl The token endpoint as an absolute URL
	 *
	 * @return array<string,mixed>
	 */
	private function assertion(string $audienceUrl): array {
		return [
			'alg' => 'RS256',
			'maxLifetime' => JwtAuthServiceInterface::ACCESS_TOKEN_TTL,
			'audience' => AudiencePolicyInterface::CANONICAL_AUDIENCE,
			'acceptedAudiences' => AudiencePolicyInterface::ACCEPTED_AUDIENCES,
			'deprecatedAudiences' => [
				[
					'value' => AudiencePolicyInterface::DEPRECATED_AUDIENCE,
					'removedInAppVersion' => AudiencePolicyInterface::DEPRECATED_AUDIENCE_REMOVED_IN,
				],
			],
			'audienceUrl' => $audienceUrl,
		];
	}//end assertion()

	/**
	 * The secret routes an application calls.
	 *
	 * @return array<string,string>
	 */
	private function secretRoutes(): array {
		$index = $this->urlGenerator->linkToRoute('keepiq.applicationSecrets.index');

		return [
			'list' => $index,
			'byId' => $index . '/{id}',
			'byName' => $index . '/by-name/{name}',
			'create' => $index,
			'update' => $index . '/{id}',
		];
	}//end secretRoutes()

	/**
	 * Additive capabilities of this apiVersion: PUT honours If-Match (412 on a stale ETag), the envelope carries
	 * secret.expiresAt, the calling application can read its own certificate, and the envelope formats in use.
	 *
	 * What this instance actually emits today is listed; the successor is announced separately, because listing a
	 * format nothing writes would be a lie a consumer could reasonably act on.
	 *
	 * @return array<string,mixed>
	 */
	private function capabilities(): array {
		return [
			'conditionalWrite' => true,
			'expiresAt' => true,
			// The calling application's own certificate and fingerprint
			// (app-own-certificate); Bearer-authenticated.
			'certificate' => $this->urlGenerator->linkToRoute('keepiq.applicationCertificate.show'),
			'envelopeFormats' => [MachineSecretEnvelopeServiceInterface::FORMAT],
			'upcomingEnvelopeFormats' => [
				[
					'value' => MachineSecretEnvelopeServiceInterface::UPCOMING_FORMAT,
					'replaces' => MachineSecretEnvelopeServiceInterface::FORMAT,
					'emittedFromAppVersion' => MachineSecretEnvelopeServiceInterface::UPCOMING_FORMAT_APP_VERSION,
				],
			],
		];
	}//end capabilities()

	/**
	 * The instance lease policy.
	 *
	 * @return array<string,mixed>
	 */
	private function leasePolicy(): array {
		return [
			'supported' => true,
			'defaultTtl' => $this->appConfig?->getValueInt(AppIdentity::APP_ID, 'lease_default_ttl_seconds', 900) ?? 900,
			'maxTtl' => $this->appConfig?->getValueInt(AppIdentity::APP_ID, 'lease_max_ttl_seconds', 86400) ?? 86400,
			'renewable' => $this->appConfig?->getValueBool(AppIdentity::APP_ID, 'lease_renewable', true) ?? true,
		];
	}//end leasePolicy()

	/**
	 * The federation block: whether this instance federates, its root fingerprint, and after a root renewal the
	 * announcement partners that pinned the previous root check it against (`rootRenewal`).
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/partner-root-renewal-announcement/specs/federated-sharing/spec.md#requirement-a-renewed-root-is-announced-to-partners
	 */
	private function federation(): array {
		$federation = [
			'enabled' => ($this->federationRoot?->isSupported() === true),
			'rootFingerprint' => $this->federationRoot?->localRootFingerprint(),
		];

		$renewal = $this->federationRoot?->localRootRenewal();
		if ($renewal !== null) {
			$federation['rootRenewal'] = $renewal;
		}

		return $federation;
	}//end federation()

	/**
	 * Serve the same document on the pre-rename discovery path.
	 *
	 * This is THE one URL a machine consumer is configured with by hand, so
	 * moving it is the single most disruptive rename available: everything
	 * else a consumer uses is derived from the document this returns. Serving
	 * both paths is additive and costs nothing, and it hands the consumer the
	 * canonical path in `discoveryPath` so it can re-point itself without
	 * anyone coordinating a change window.
	 *
	 * Each hit is logged so the set of consumers still on the old path is
	 * observable before the shim is removed.
	 *
	 * @return JSONResponse The discovery document.
	 *
	 * @spec openspec/specs/secret-store-api/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function legacyDocument(): JSONResponse {
		$this->logger?->warning(
			'Discovery fetched on the deprecated path "{deprecated}", which is removed in '
			. 'app version {version}. Re-point the consumer at "{canonical}".',
			[
				'deprecated' => self::DEPRECATED_DISCOVERY_PATH,
				'canonical' => self::CANONICAL_DISCOVERY_PATH,
				'version' => self::DEPRECATED_PATH_REMOVED_IN,
			]
		);

		return $this->document();
	}//end legacyDocument()
}//end class
