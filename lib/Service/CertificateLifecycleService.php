<?php

/**
 * Keepiq Certificate Lifecycle Service
 *
 * Certificate inventory, client-parsed metadata persistence, guided
 * renewal, and suite re-issue orchestration (certificate-lifecycle §2).
 * The core split (design D1): encrypted certificate-type secrets are
 * parsed CLIENT-side (the server holds only ciphertext, ADR-003) and
 * the browser submits non-secret display metadata; CA-issued suite /
 * application / CA certificates are parsed SERVER-side from the
 * cleartext PEM Keepiq already stores. No private key or ciphertext is
 * ever emitted.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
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

namespace OCA\Keepiq\Service;

use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Db\CACertificateMapper;
use OCA\Keepiq\Db\CertificateMetadata;
use OCA\Keepiq\Db\CertificateMetadataMapper;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretListFilter;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Kernel\Contracts\CertificateLifecycleServiceInterface;
use OCA\Keepiq\Support\SuppressesDiagnostics;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use RuntimeException;

/**
 * Business logic for the certificate lifecycle capability.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The inventory merges
 *   three certificate domains by design — the seams are the mappers.
 */
class CertificateLifecycleService implements CertificateLifecycleServiceInterface {
	use SuppressesDiagnostics;

	/**
	 * The steps of the guided renewal of an externally-issued certificate.
	 *
	 * @var string[]
	 */
	private const RENEWAL_STEPS = [
		'Request a renewed certificate from the issuing CA (Keepiq has no signing relationship with it and cannot renew on your behalf).',
		'Verify the renewed certificate chains to the expected CA and covers the same subject.',
		'Note the new expiry (notAfter) date.',
		'Update this secret with the new certificate value — the update re-encrypts in your browser and Keepiq never sees the plaintext.',
		'Re-parse the certificate so the inventory metadata and expiry reminder follow the new notAfter.',
	];

	/**
	 * Constructor for CertificateLifecycleService.
	 *
	 * @param CertificateMetadataMapper $metadataMapper The metadata mapper
	 * @param SecretMapper $secretMapper The secret mapper
	 * @param EncryptionSuiteMapper $suiteMapper The suite mapper
	 * @param CACertificateMapper $caMapper The CA certificate mapper
	 * @param CertificateMetadataService $metadataService The client-parsed metadata path
	 * @param CertificateIssuanceService $issuanceService The certificate issuer (re-issue)
	 * @param IEventDispatcher|null $eventDispatcher The audit dispatcher
	 * @param AuditEventFactory $auditEvents The audit-event factory
	 *
	 * @return void
	 */
	public function __construct(
		private CertificateMetadataMapper $metadataMapper,
		private SecretMapper $secretMapper,
		private EncryptionSuiteMapper $suiteMapper,
		private CACertificateMapper $caMapper,
		private CertificateMetadataService $metadataService,
		private CertificateIssuanceService $issuanceService,
		private ?IEventDispatcher $eventDispatcher = null,
		private AuditEventFactory $auditEvents = new AuditEventFactory(),
	) {
	}//end __construct()

	/**
	 * The certificate inventory (§2.1): the caller's certificate-type
	 * secrets (client-parsed metadata) + the caller's active suite
	 * certificate (server-parsed); admins additionally see all active
	 * suites and the CA's own root/intermediate. Each row is tagged
	 * with its metadata provenance. No PEM, private key, or ciphertext
	 * is ever included.
	 *
	 * @param string $userId The calling user
	 * @param bool $isAdmin Whether the caller is an admin
	 *
	 * @return array<string,array<int,array<string,mixed>>>
	 *
	 * @spec openspec/changes/certificate-lifecycle/specs/certificate-lifecycle/spec.md#requirement-certificate-inventory
	 */
	public function inventory(string $userId, bool $isAdmin): array {
		return [
			'stored' => $this->storedRows(userId: $userId),
			'suites' => $this->suiteRows(userId: $userId, isAdmin: $isAdmin),
			'ca' => $this->caRows(isAdmin: $isAdmin),
		];
	}//end inventory()

	/**
	 * The user's stored certificate secrets as inventory rows.
	 *
	 * @param string $userId The calling user
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function storedRows(string $userId): array {
		$certTypeId = $this->metadataService->certificateTypeId();
		if ($certTypeId === null) {
			return [];
		}

		$rows = [];
		$metadataBySecret = $this->metadataMapper->findByOwner($userId);
		foreach ($this->secretMapper->findByOwner(filter: new SecretListFilter(ownerType: 'user', ownerId: $userId, typeId: $certTypeId)) as $secret) {
			$rows[] = $this->storedRow(secret: $secret, metadata: ($metadataBySecret[$secret->getId()] ?? null));
		}

		return $rows;
	}//end storedRows()

	/**
	 * Encryption-suite rows: every active suite for an admin, the caller's own otherwise.
	 *
	 * @param string $userId  The calling user
	 * @param bool   $isAdmin Whether the caller is an administrator
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function suiteRows(string $userId, bool $isAdmin): array {
		if ($isAdmin === true) {
			return array_map(fn ($suite) => $this->suiteRow(suite: $suite), $this->suiteMapper->findAllActive());
		}

		try {
			return [$this->suiteRow(suite: $this->suiteMapper->findActiveByOwner('user', $userId))];
		} catch (DoesNotExistException) {
			// No active suite yet, nothing to list.
			return [];
		}
	}//end suiteRows()

	/**
	 * Root and intermediate CA rows, admin only.
	 *
	 * @param bool $isAdmin Whether the caller is an administrator
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function caRows(bool $isAdmin): array {
		if ($isAdmin === false) {
			return [];
		}

		try {
			$root = $this->caMapper->findRoot();
			$intermediate = $this->caMapper->findActiveIntermediate();
			return [
				$this->caRow(kind: 'root', pem: $root->getCertificate()),
				$this->caRow(kind: 'intermediate', pem: $intermediate->getCertificate()),
			];
		} catch (DoesNotExistException) {
			// CA not bootstrapped, no CA rows.
			return [];
		}
	}//end caRows()

	/**
	 * Server-side parse of a cleartext CA-issued PEM (§2.2). Only ever
	 * called for suite/application/CA certificates the server already
	 * stores in the clear — never for encrypted stored secrets.
	 *
	 * @param string $pem The PEM certificate
	 *
	 * @return array<string,mixed>|null Parsed display fields, or null
	 *
	 * @spec openspec/specs/certificate-lifecycle/spec.md#requirement-metadata-parsing-split-by-pem-readability
	 */
	public function parseCaCertificate(string $pem): ?array {
		// The openssl_x509_parse() call warns when handed something that is not
		// a certificate; the non-array return below is the branch we act on.
		$parsed = $this->withoutDiagnostics(call: static fn () => openssl_x509_parse(certificate: $pem));
		if (is_array($parsed) === false) {
			return null;
		}

		$fingerprint = openssl_x509_fingerprint(certificate: $pem, digest_algo: 'sha256');

		$notBefore = $this->isoTime(value: $parsed['validFrom_time_t'] ?? null);
		$notAfter = $this->isoTime(value: $parsed['validTo_time_t'] ?? null);
		$serial = (string)($parsed['serialNumberHex'] ?? '');
		$fingerprintValue = null;
		if ($fingerprint !== false) {
			$fingerprintValue = 'sha256:' . $fingerprint;
		}

		$keyFacts = $this->publicKeyFacts(pem: $pem);

		return [
			'subject' => $this->dnToString(dnParts: (array)($parsed['subject'] ?? [])),
			'issuer' => $this->dnToString(dnParts: (array)($parsed['issuer'] ?? [])),
			'serial' => $serial,
			'fingerprintSha256' => $fingerprintValue,
			'notBefore' => $notBefore,
			'notAfter' => $notAfter,
			'keyType' => $keyFacts['keyType'],
			'keyBits' => $keyFacts['keyBits'],
			'signatureAlgorithm' => $this->signatureAlgorithm(parsed: $parsed),
		];
	}//end parseCaCertificate()

	/**
	 * Format an openssl time_t value as an ISO-8601 string.
	 *
	 * @param mixed $value The time_t value, if present
	 *
	 * @return string|null The formatted time, or null when absent
	 */
	private function isoTime(mixed $value): ?string {
		if ($value === null) {
			return null;
		}

		return (new DateTime())->setTimestamp((int)$value)->format('c');
	}//end isoTime()

	/**
	 * The type and size of a certificate's public key, read from the
	 * certificate itself. Only the public key is touched.
	 *
	 * @param string $pem The cleartext PEM certificate
	 *
	 * @return array{keyType: string|null, keyBits: int|null}
	 *
	 * @spec openspec/specs/vault-encryption-details/spec.md#requirement-the-vault-certificate-shows-its-key-and-signature-algorithm
	 */
	private function publicKeyFacts(string $pem): array {
		$publicKey = $this->withoutDiagnostics(call: static fn () => openssl_pkey_get_public(public_key: $pem));
		if ($publicKey === false) {
			return ['keyType' => null, 'keyBits' => null];
		}

		$details = openssl_pkey_get_details(key: $publicKey);
		if (is_array($details) === false) {
			return ['keyType' => null, 'keyBits' => null];
		}

		$keyType = match ($details['type'] ?? null) {
			OPENSSL_KEYTYPE_RSA => 'RSA',
			OPENSSL_KEYTYPE_EC => 'EC',
			OPENSSL_KEYTYPE_DSA => 'DSA',
			OPENSSL_KEYTYPE_DH => 'DH',
			default => null,
		};

		$keyBits = null;
		if (isset($details['bits']) === true) {
			$keyBits = (int)$details['bits'];
		}

		return ['keyType' => $keyType, 'keyBits' => $keyBits];
	}//end publicKeyFacts()

	/**
	 * The signature algorithm of a parsed certificate, by its long name
	 * (e.g. `sha256WithRSAEncryption`), falling back to the short name.
	 *
	 * @param array<string,mixed> $parsed The openssl_x509_parse() result
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/vault-encryption-details/spec.md#requirement-the-vault-certificate-shows-its-key-and-signature-algorithm
	 */
	private function signatureAlgorithm(array $parsed): ?string {
		foreach (['signatureTypeLN', 'signatureTypeSN'] as $field) {
			if (isset($parsed[$field]) === true && is_string($parsed[$field]) === true && $parsed[$field] !== '') {
				return $parsed[$field];
			}
		}

		return null;
	}//end signatureAlgorithm()

	/**
	 * Persist client-parsed metadata for an owned certificate-type
	 * secret and mirror not_after to the secret's expires_at via the
	 * rotation-expiry per-secret path — no ciphertext change, no
	 * key_updated_at reset (§2.3, D5: the submission is trusted but
	 * owner-scoped and type-checked).
	 *
	 * @param string $secretId The secret UUID
	 * @param string $userId The calling owner
	 * @param array<string,mixed> $fields subject/issuer/serial/fingerprintSha256/notBefore/notAfter
	 *
	 * @return CertificateMetadata
	 *
	 * @throws DoesNotExistException When the secret does not exist
	 * @throws InvalidArgumentException When not owned, wrong type, or unparseable dates
	 * @throws \OCA\Keepiq\Exception\StaleWriteException When the secret moved twice while its expiry was set
	 *
	 * @spec openspec/specs/certificate-lifecycle/spec.md
	 */
	public function submitMetadata(string $secretId, string $userId, array $fields): CertificateMetadata {
		return $this->metadataService->submitMetadata(secretId: $secretId, userId: $userId, fields: $fields);
	}//end submitMetadata()

	/**
	 * The guided renewal checklist for an externally-issued stored
	 * certificate (§2.5, D4): Keepiq has no signing relationship with
	 * the issuing CA, so the honest flow is a checklist plus a normal
	 * client-side replace-value update. Emits certificate.renewal_marked.
	 *
	 * @param string $secretId The secret UUID
	 * @param string $userId The calling owner
	 *
	 * @return array<string,mixed>
	 *
	 * @throws DoesNotExistException When the secret does not exist
	 * @throws InvalidArgumentException When not owned or wrong type
	 *
	 * @spec openspec/specs/certificate-lifecycle/spec.md
	 */
	public function renewalChecklist(string $secretId, string $userId): array {
		$secret = $this->ownedCertificateSecret(secretId: $secretId, userId: $userId);
		$this->eventDispatcher?->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $userId,
				eventType: AuditEventTypes::CERTIFICATE_RENEWAL_MARKED,
				objectType: 'secret',
				objectId: $secretId,
				objectName: $secret->getName(),
				metadata: [],
			)
		);

		return [
			'renewable' => false,
			'reason'    => 'externally_issued',
			'steps'     => self::RENEWAL_STEPS,
		];
	}//end renewalChecklist()

	/**
	 * The stored certificate a renewal checklist is for, refused when the
	 * caller does not own it or it is not a certificate-type secret.
	 *
	 * @param string $secretId The secret UUID
	 * @param string $userId   The calling owner
	 *
	 * @return Secret
	 *
	 * @throws DoesNotExistException When the secret does not exist
	 * @throws InvalidArgumentException When not owned or wrong type
	 */
	private function ownedCertificateSecret(string $secretId, string $userId): Secret {
		$secret = $this->secretMapper->findById($secretId);
		if ($secret->getOwnerType() !== 'user' || $secret->getOwnerId() !== $userId) {
			throw new InvalidArgumentException('Only the owner may request a renewal checklist');
		}

		$certTypeId = $this->metadataService->certificateTypeId();
		if ($certTypeId === null || $secret->getTypeId() !== $certTypeId) {
			throw new InvalidArgumentException('Secret is not a certificate-type secret');
		}

		return $secret;
	}//end ownedCertificateSecret()

	/**
	 * Re-issue a suite/application certificate from the private CA
	 * (§2.4, D3): re-signs the EXISTING public key via the CA service;
	 * a result that cannot preserve the key is rejected and the
	 * existing certificate kept. Owner-scoped; admins may re-issue any
	 * suite. Emits certificate.reissued.
	 *
	 * @param string $suiteId The suite UUID
	 * @param string $userId The calling user
	 * @param bool $isAdmin Whether the caller is an admin
	 *
	 * @return array<string,mixed> The refreshed server-parsed suite row
	 *
	 * @throws DoesNotExistException When the suite does not exist
	 * @throws InvalidArgumentException When the caller may not re-issue it
	 * @throws \RuntimeException When the re-sign could not preserve the key
	 *
	 * @spec openspec/specs/certificate-lifecycle/spec.md
	 */
	public function reissueSuite(string $suiteId, string $userId, bool $isAdmin): array {
		$suite = $this->suiteMapper->findById($suiteId);
		$ownsIt = ($suite->getOwnerType() === 'user' && $suite->getOwnerId() === $userId);
		if ($ownsIt === false && $isAdmin === false) {
			throw new InvalidArgumentException('Only the suite owner or an admin may re-issue');
		}

		if ($this->issuanceService->reissueSuiteCertificate(suite: $suite) === false) {
			throw new RuntimeException('Re-issue could not preserve the existing public key; certificate unchanged');
		}

		$this->eventDispatcher?->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $userId,
				eventType: AuditEventTypes::CERTIFICATE_REISSUED,
				objectType: 'encryption_suite',
				objectId: $suiteId,
				objectName: '',
				metadata: ['suiteId' => $suiteId],
			)
		);

		return $this->suiteRow(suite: $suite);
	}//end reissueSuite()

	/**
	 * An inventory row for a stored certificate-type secret — metadata
	 * is whatever the owner's browser submitted; never derived here.
	 *
	 * @param Secret $secret The secret row
	 * @param CertificateMetadata|null $metadata The client-parsed metadata
	 *
	 * @return array<string,mixed>
	 */
	private function storedRow(Secret $secret, ?CertificateMetadata $metadata): array {
		return [
			'kind' => 'stored_secret',
			'id' => $secret->getId(),
			'name' => $secret->getName(),
			'metadataSource' => 'client_parsed',
			'metadata' => $metadata?->jsonSerialize(),
			'expiresAt' => $secret->getExpiresAt()?->format('c'),
		];
	}//end storedRow()

	/**
	 * An inventory row for a CA-issued suite certificate (server-parsed
	 * from the cleartext PEM; the PEM itself is not emitted).
	 *
	 * @param EncryptionSuite $suite The suite
	 *
	 * @return array<string,mixed>
	 */
	private function suiteRow(EncryptionSuite $suite): array {
		$metadata = null;
		$pem = $suite->getCertificate();
		if ($pem !== null && $pem !== '') {
			$metadata = $this->parseCaCertificate(pem: $pem);
		}

		return [
			'kind' => 'suite',
			'id' => $suite->getId(),
			'ownerType' => $suite->getOwnerType(),
			'ownerId' => $suite->getOwnerId(),
			'status' => $suite->getStatus(),
			'metadataSource' => 'server_parsed',
			'metadata' => $metadata,
		];
	}//end suiteRow()

	/**
	 * An inventory row for a CA root/intermediate certificate.
	 *
	 * @param string $kind 'root' or 'intermediate'
	 * @param string $pem The cleartext PEM
	 *
	 * @return array<string,mixed>
	 */
	private function caRow(string $kind, string $pem): array {
		return [
			'kind' => 'ca',
			'caRole' => $kind,
			'metadataSource' => 'server_parsed',
			'metadata' => $this->parseCaCertificate(pem: $pem),
		];
	}//end caRow()

	/**
	 * Render an X.509 DN array as a readable string.
	 *
	 * @param array<string,mixed> $dnParts The parsed DN parts
	 *
	 * @return string
	 */
	private function dnToString(array $dnParts): string {
		$parts = [];
		foreach ($dnParts as $dnKey => $dnValue) {
			if (is_array($dnValue) === true) {
				$dnValue = implode('+', array_map('strval', $dnValue));
			}

			$parts[] = $dnKey . '=' . $dnValue;
		}

		return implode(', ', $parts);
	}//end dnToString()
}//end class
