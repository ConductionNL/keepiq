<?php

/**
 * Keepiq Federation Partner Service
 *
 * The explicit, pinned partner allowlist (sharing-federated-recipients D1):
 * an administrator adds a partner by URL after comparing the fingerprint of
 * its Keepiq root with the partner's administrator, and sets whether secrets
 * may go out to it and come in from it. Every federation path asks this
 * service whether a host is a partner in the needed direction.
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

use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Controller\DiscoveryController;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCA\Keepiq\Exception\PartnerUnreachableException;
use OCA\Keepiq\Kernel\Contracts\FederationPartnerServiceInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Partner allowlist: add, pin, permissions, and lookups by host or id.
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods) 14 against a threshold of 10.
 *   Each is one allowlist operation or lookup; find() lets a share write read its own partner
 *   instead of loading every partner, and announcedRenewal() reads the document preview() reads.
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The add input travels as a NewPartner value
 *   object, which adds a coupling but no dependency.
 *
 * @spec openspec/specs/federated-sharing/spec.md#requirement-administrators-approve-and-pin-partner-instances
 */
class FederationPartnerService implements FederationPartnerServiceInterface {
	/**
	 * Seconds to wait for a partner's discovery document.
	 *
	 * @var int
	 */
	private const DISCOVERY_TIMEOUT = 10;

	/**
	 * How the discovery document is fetched: a short timeout, JSON, and no
	 * redirect, so the document is only ever read from the partner's own address.
	 *
	 * @var array<string,mixed>
	 */
	private const DISCOVERY_OPTIONS = [
		'timeout'         => self::DISCOVERY_TIMEOUT,
		'headers'         => ['Accept' => 'application/json'],
		'allow_redirects' => false,
	];

	/**
	 * Constructor for FederationPartnerService.
	 *
	 * @param FederationPartnerMapper $partnerMapper The partner mapper
	 * @param IClientService $clientService HTTP client for partner discovery
	 * @param IConfig $config System config (allow_local_remote_servers)
	 * @param FederationPartnerAuditTrail $audit Audits a re-pin
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only; no behaviour.
	 */
	public function __construct(
		private FederationPartnerMapper $partnerMapper,
		private IClientService $clientService,
		private IConfig $config,
		private FederationPartnerAuditTrail $audit = new FederationPartnerAuditTrail(),
	) {
	}//end __construct()

	/**
	 * A URL's identity as Nextcloud's signature code names a signer:
	 * the lowercase host, plus `:port` when the URL names a port.
	 *
	 * @param string $url A URL or a bare host
	 *
	 * @return string|null Null when there is no host
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-certificate-lookup-is-signed-allowlisted-and-verified-in-the-browser
	 */
	public function hostOf(string $url): ?string {
		$url = trim($url);
		if ($url === '') {
			return null;
		}

		$url = $this->withScheme(url: $url);
		$host = strtolower((string) parse_url($url, PHP_URL_HOST));
		if ($host === '') {
			return null;
		}

		$port = parse_url($url, PHP_URL_PORT);
		if (is_int($port) === true) {
			$host .= ':' . $port;
		}

		return $host;
	}//end hostOf()

	/**
	 * Give a bare host the https scheme so it parses as a URL.
	 *
	 * @param string $url A URL or a bare host
	 *
	 * @return string The URL with a scheme
	 */
	private function withScheme(string $url): string {
		if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) !== 1) {
			return 'https://' . $url;
		}

		return $url;
	}//end withScheme()

	/**
	 * Normalise a partner base URL: https (http only where Nextcloud allows
	 * local remote servers), no query or fragment, no trailing slash.
	 *
	 * @param string $url The URL the administrator typed
	 *
	 * @return string
	 *
	 * @throws InvalidArgumentException When the URL is not usable
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-administrators-approve-and-pin-partner-instances
	 */
	public function normaliseBaseUrl(string $url): string {
		$parts  = (array)parse_url(trim($url));
		$scheme = strtolower((string)($parts['scheme'] ?? ''));
		if (isset($parts['host']) === false || $this->isAllowedScheme(scheme: $scheme) === false) {
			throw new InvalidArgumentException('The partner address must be an https URL');
		}

		if ($this->carriesExtras(parts: $parts) === true) {
			throw new InvalidArgumentException('The partner address must not carry credentials, a query or a fragment');
		}

		return $scheme . '://' . strtolower($parts['host']) . $this->portAndPath(parts: $parts);
	}//end normaliseBaseUrl()

	/**
	 * Whether a partner address may use this scheme: https, or http where
	 * Nextcloud allows local remote servers.
	 *
	 * @param string $scheme The lowercased scheme
	 *
	 * @return bool
	 */
	private function isAllowedScheme(string $scheme): bool {
		$allowed = ['https' => true, 'http' => $this->config->getSystemValueBool('allow_local_remote_servers', false)];

		return ($allowed[$scheme] ?? false) === true;
	}//end isAllowedScheme()

	/**
	 * Whether a parsed address carries credentials, a query or a fragment.
	 *
	 * @param array<array-key,mixed> $parts The parsed address
	 *
	 * @return bool
	 */
	private function carriesExtras(array $parts): bool {
		return array_intersect_key($parts, ['user' => true, 'query' => true, 'fragment' => true]) !== [];
	}//end carriesExtras()

	/**
	 * The port (when given) and the path without a trailing slash of a parsed address.
	 *
	 * @param array<array-key,mixed> $parts The parsed address
	 *
	 * @return string
	 */
	private function portAndPath(array $parts): string {
		// A port number never ends in ':', so trimming it drops only the separator of a missing port.
		return rtrim(':' . ($parts['port'] ?? ''), ':') . rtrim((string)($parts['path'] ?? ''), '/');
	}//end portAndPath()

	/**
	 * Read a partner's discovery document and its federation block.
	 *
	 * @param string $url The partner address
	 *
	 * @return array{baseUrl:string,host:string,rootFingerprint:string}
	 *
	 * @throws InvalidArgumentException When the partner cannot federate
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-administrators-approve-and-pin-partner-instances
	 */
	public function preview(string $url): array {
		return $this->announcedRenewal(url: $url)['preview'];
	}//end preview()

	/**
	 * Read a partner's discovery document as preview() does, with the root renewal it announces, unchecked.
	 *
	 * @param string $url The partner address
	 *
	 * @return array{preview:array{baseUrl:string,host:string,rootFingerprint:string},rootRenewal:mixed}
	 *
	 * @throws PartnerUnreachableException When the document cannot be fetched
	 * @throws InvalidArgumentException When the partner cannot federate
	 *
	 * @spec openspec/changes/partner-root-renewal-announcement/specs/federated-sharing/spec.md#requirement-an-announced-renewal-is-offered-to-administrators-after-its-signature-checks-out
	 */
	public function announcedRenewal(string $url): array {
		$baseUrl    = $this->normaliseBaseUrl(url: $url);
		$federation = $this->offeredFederation(document: $this->discoveryDocument(baseUrl: $baseUrl));

		return [
			'preview' => [
				'baseUrl' => $baseUrl,
				'host' => (string)$this->hostOf(url: $baseUrl),
				'rootFingerprint' => $federation['rootFingerprint'],
			],
			'rootRenewal' => $federation['rootRenewal'],
		];
	}//end announcedRenewal()

	/**
	 * The partner's discovery document, decoded.
	 *
	 * @param string $baseUrl The normalised partner address
	 *
	 * @return mixed
	 *
	 * @throws PartnerUnreachableException When the document cannot be fetched or answers a redirect or an error
	 */
	private function discoveryDocument(string $baseUrl): mixed {
		$url = $baseUrl . '/index.php/apps/keepiq' . DiscoveryController::CANONICAL_DISCOVERY_PATH;
		try {
			$response = $this->clientService->newClient()->get($url, self::DISCOVERY_OPTIONS);
			if ($response->getStatusCode() >= 300) {
				throw new PartnerUnreachableException(message: PartnerUnreachableException::MESSAGE);
			}

			return json_decode((string)$response->getBody(), true);
		} catch (Throwable) {
			throw new PartnerUnreachableException(message: PartnerUnreachableException::MESSAGE);
		}
	}//end discoveryDocument()

	/**
	 * The federation block of a discovery document, when it offers Keepiq
	 * federation: enabled, with a root fingerprint of 64 lowercase hex digits.
	 * A missing renewal reads as null.
	 *
	 * @param mixed $document The decoded discovery document
	 *
	 * @return array{enabled: true, rootFingerprint: string, rootRenewal: mixed}
	 *
	 * @throws InvalidArgumentException When the partner cannot federate
	 */
	private function offeredFederation(mixed $document): array {
		$federation  = (array)(((array)$document)['federation'] ?? []);
		$federation += ['enabled' => false, 'rootFingerprint' => null, 'rootRenewal' => null];
		$fingerprint = $federation['rootFingerprint'];
		if ($federation['enabled'] !== true || is_string($fingerprint) === false || preg_match('/^[0-9a-f]{64}$/', $fingerprint) !== 1) {
			throw new InvalidArgumentException('The partner does not offer Keepiq federation');
		}

		return $federation;
	}//end offeredFederation()

	/**
	 * Add a partner. The fingerprint the administrator confirmed must still be
	 * the one the partner publishes, so a change between preview and save is
	 * caught.
	 *
	 * @param NewPartner $approved The partner address, the fingerprint the administrator compared and the share directions
	 * @param string $adminId The administrator
	 *
	 * @return FederationPartner
	 *
	 * @throws InvalidArgumentException When the partner is invalid, known, or its fingerprint changed
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-administrators-approve-and-pin-partner-instances
	 */
	public function add(NewPartner $approved, string $adminId): FederationPartner {
		$preview = $this->preview(url: $approved->url);
		if (hash_equals($preview['rootFingerprint'], strtolower(trim($approved->confirmedFingerprint))) === false) {
			throw new InvalidArgumentException('The partner root fingerprint is not the one you confirmed');
		}

		if ($this->findByHost(host: $preview['host']) !== null) {
			throw new InvalidArgumentException('This partner is already added');
		}

		$partner = new FederationPartner();
		$partner->setId(Uuid::uuid4()->toString());
		$partner->setBaseUrl($preview['baseUrl']);
		$partner->setHost($preview['host']);
		$partner->setRootFingerprint($preview['rootFingerprint']);
		$partner->setAllowOutbound($approved->allowOutbound);
		$partner->setAllowInbound($approved->allowInbound);
		$partner->setAddedBy($adminId);
		$partner->setAddedAt(new DateTime());

		return $this->partnerMapper->insert(entity: $partner);
	}//end add()

	/**
	 * Pin the root fingerprint a partner publishes now, as add() pins it: only when it is the fingerprint the
	 * administrator confirmed. A fingerprint equal to the pin stores no new pin. A stored re-pin is audited with the
	 * administrator as the actor. Either way, any offered root renewal is withdrawn.
	 *
	 * @param string $id The partner UUID
	 * @param string $confirmedFingerprint The fingerprint the administrator compared
	 * @param string $adminId The administrator
	 *
	 * @return array{partner:FederationPartner,changed:bool}
	 *
	 * @throws DoesNotExistException When the partner does not exist
	 * @throws InvalidArgumentException When the partner cannot be read, its stored address and host disagree, or its
	 *   fingerprint is not the one the administrator confirmed
	 *
	 * @spec openspec/changes/partner-share-temporary-refusals/specs/federated-sharing/spec.md#requirement-administrators-approve-and-pin-partner-instances
	 * @spec openspec/changes/partner-root-renewal-announcement/specs/federated-sharing/spec.md#requirement-an-announced-renewal-is-offered-to-administrators-after-its-signature-checks-out
	 */
	public function repin(string $id, string $confirmedFingerprint, string $adminId): array {
		$partner = $this->partnerMapper->findById(id: $id);
		$preview = $this->preview(url: $partner->getBaseUrl());
		// The previewed host comes from the stored address, so this only refuses a row whose address and host disagree.
		if ($preview['host'] !== $partner->getHost()) {
			throw new InvalidArgumentException('The stored partner address does not match its pinned host');
		}

		if (hash_equals($preview['rootFingerprint'], strtolower(trim($confirmedFingerprint))) === false) {
			throw new InvalidArgumentException('The partner root fingerprint is not the one you confirmed');
		}

		$old = $partner->getRootFingerprint();
		$changed = hash_equals($old, $preview['rootFingerprint']) === false;
		$partner->setRootFingerprint($preview['rootFingerprint']);
		$partner->withdrawRenewal();
		// An unchanged row is not written: the mapper skips an update without changed fields.
		$partner = $this->partnerMapper->update(entity: $partner);
		if ($changed === true) {
			$this->audit->repinned(partner: $partner, oldFingerprint: $old, adminId: $adminId);
		}

		return ['partner' => $partner, 'changed' => $changed];
	}//end repin()

	/**
	 * Change a partner's directions.
	 *
	 * @param string $id The partner UUID
	 * @param bool $allowOutbound Whether users here may share to the partner
	 * @param bool $allowInbound Whether the partner may look up and deliver here
	 *
	 * @return FederationPartner
	 *
	 * @throws DoesNotExistException When the partner does not exist
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-administrators-approve-and-pin-partner-instances
	 */
	public function update(string $id, bool $allowOutbound, bool $allowInbound): FederationPartner {
		$partner = $this->partnerMapper->findById(id: $id);
		$partner->setAllowOutbound($allowOutbound);
		$partner->setAllowInbound($allowInbound);

		return $this->partnerMapper->update(entity: $partner);
	}//end update()

	/**
	 * Remove a partner.
	 *
	 * @param string $id The partner UUID
	 *
	 * @return void
	 *
	 * @throws DoesNotExistException When the partner does not exist
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-administrators-approve-and-pin-partner-instances
	 */
	public function remove(string $id): void {
		$this->partnerMapper->delete(entity: $this->partnerMapper->findById(id: $id));
	}//end remove()

	/**
	 * Every partner.
	 *
	 * @return FederationPartner[]
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-administrators-approve-and-pin-partner-instances
	 */
	public function all(): array {
		return $this->partnerMapper->findAllPartners();
	}//end all()

	/**
	 * A partner by id, or null when it is gone.
	 *
	 * @param string $id The partner UUID
	 *
	 * @return FederationPartner|null
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
	 */
	public function find(string $id): ?FederationPartner {
		try {
			return $this->partnerMapper->findById(id: $id);
		} catch (DoesNotExistException) {
			return null;
		}
	}//end find()

	/**
	 * Whether any partner exists; with none, federation is off.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-administrators-approve-and-pin-partner-instances
	 */
	public function hasAny(): bool {
		return $this->partnerMapper->findAllPartners() !== [];
	}//end hasAny()

	/**
	 * The partner a verified OCM signer belongs to, when it may call in.
	 *
	 * @param string|null $signer The signer origin from OCMEndpointRequestEvent::getRemote(), null when unsigned
	 *
	 * @return FederationPartner|null Null for an unsigned call, a stranger, or a partner without inbound
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-certificate-lookup-is-signed-allowlisted-and-verified-in-the-browser
	 */
	public function inboundPartnerForSigner(?string $signer): ?FederationPartner {
		if ($signer === null) {
			return null;
		}

		$partner = $this->findByHost(host: (string)$this->hostOf(url: $signer));
		if ($partner === null || $partner->getAllowInbound() !== true) {
			return null;
		}

		return $partner;
	}//end inboundPartnerForSigner()

	/**
	 * The partner users here may share to, by the host of a cloud id's remote.
	 *
	 * @param string $remote The cloud id's remote (URL or host)
	 *
	 * @return FederationPartner|null Null when that host is no outbound partner
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-certificate-lookup-is-signed-allowlisted-and-verified-in-the-browser
	 */
	public function outboundPartnerForRemote(string $remote): ?FederationPartner {
		try {
			return $this->requireOutboundPartner(remote: $remote);
		} catch (InvalidArgumentException) {
			return null;
		}
	}//end outboundPartnerForRemote()

	/**
	 * The partner users here may share to, by the host of a cloud id's remote, or why there is none.
	 *
	 * @param string $remote The cloud id's remote (URL or host)
	 *
	 * @return FederationPartner
	 *
	 * @throws InvalidArgumentException `not_a_partner` when that host is no partner, `outbound_disabled` when it is
	 *   one whose outbound sharing is off
	 *
	 * @spec openspec/changes/partner-share-temporary-refusals/specs/federated-sharing/spec.md#scenario-sharing-to-bobs-partner-is-turned-off
	 */
	public function requireOutboundPartner(string $remote): FederationPartner {
		$partner = $this->findByHost(host: (string)$this->hostOf(url: $remote));
		if ($partner === null) {
			throw new InvalidArgumentException('not_a_partner');
		}

		if ($partner->getAllowOutbound() !== true) {
			throw new InvalidArgumentException('outbound_disabled');
		}

		return $partner;
	}//end requireOutboundPartner()

	/**
	 * A partner by host, or null.
	 *
	 * @param string $host The host identity
	 *
	 * @return FederationPartner|null
	 */
	private function findByHost(string $host): ?FederationPartner {
		if ($host === '') {
			return null;
		}

		try {
			return $this->partnerMapper->findByHost(host: $host);
		} catch (DoesNotExistException) {
			return null;
		}
	}//end findByHost()
}//end class
