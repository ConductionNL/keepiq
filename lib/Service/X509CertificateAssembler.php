<?php

/**
 * Keepiq X.509 Certificate Assembler
 *
 * Assembles and signs X.509 certificates with phpseclib, which — unlike
 * ext-openssl's CSR path — can bind a PUBLIC-ONLY key deterministically
 * on every build. Two shapes are needed by the private CA: issuing a
 * certificate for a submitted public key, and re-signing an existing
 * certificate onto a fresh issuer while carrying its original
 * SubjectPublicKeyInfo and subject DN, a legacy T61String or BMPString
 * name re-encoded as a UTF8String. This class holds no
 * CA state: every call is handed the issuer material it must sign with,
 * so it is purely the "how do we mint this DER" half of issuance.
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

use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Support\PublicKeyLoaderAdapter;
use phpseclib4\Crypt\RSA;
use phpseclib4\Crypt\RSA\PrivateKey;
use phpseclib4\Crypt\RSA\PublicKey;
use phpseclib4\File\ASN1\Types\BMPString;
use phpseclib4\File\ASN1\Types\TeletexString;
use phpseclib4\File\X509;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Builds and signs X.509 certificates with phpseclib.
 */
class X509CertificateAssembler {
	/**
	 * Constructor for X509CertificateAssembler.
	 *
	 * @param LoggerInterface $logger The logger interface
	 * @param PublicKeyLoaderAdapter $keyLoader The phpseclib key loader
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only; no behaviour.
	 */
	public function __construct(
		private LoggerInterface $logger,
		private PublicKeyLoaderAdapter $keyLoader = new PublicKeyLoaderAdapter(),
	) {
	}//end __construct()

	/**
	 * Issue an X.509 certificate carrying an arbitrary submitted public key,
	 * signed by the intermediate — via phpseclib, which (unlike ext-openssl's
	 * CSR path) can bind a public-only key deterministically on every build.
	 *
	 * @param string $publicKeyPem The subject public key (PEM)
	 * @param array<string,string> $subjectDn Ordered map of phpseclib DN prop => value
	 * @param string $intermediateCertPem The signing intermediate certificate (PEM)
	 * @param string $intermediatePrivPem The intermediate private key (PEM, decrypted)
	 *
	 * @return string The issued certificate PEM
	 *
	 * @throws RuntimeException When issuance fails
	 *
	 * @spec openspec/specs/certificate-lifecycle/spec.md
	 */
	public function issueForPublicKey(string $publicKeyPem, array $subjectDn, string $intermediateCertPem, string $intermediatePrivPem): string {
		$subjectPublic = $this->subjectKey(publicKeyPem: $publicKeyPem);
		$issuerPrivate = $this->issuanceKey(intermediatePrivPem: $intermediatePrivPem);
		$certificate   = $this->newCertificateFor(subjectPublic: $subjectPublic, subjectDn: $subjectDn);
		$this->signWithIntermediate(certificate: $certificate, intermediateCertPem: $intermediateCertPem, issuerPrivate: $issuerPrivate);

		return $this->exportPem(certificate: $certificate);
	}//end issueForPublicKey()

	/**
	 * The submitted subject public key, which must be an RSA public key.
	 *
	 * @param string $publicKeyPem The subject public key (PEM)
	 *
	 * @return PublicKey
	 *
	 * @throws RuntimeException When it is not an RSA public key
	 */
	private function subjectKey(string $publicKeyPem): PublicKey {
		$subjectPublic = $this->keyLoader->load($publicKeyPem);
		if ($subjectPublic instanceof PublicKey === false) {
			throw new RuntimeException('Submitted public key is not an RSA public key');
		}

		return $subjectPublic;
	}//end subjectKey()

	/**
	 * The intermediate private key that signs an issuance.
	 *
	 * @param string $intermediatePrivPem The intermediate private key (PEM, decrypted)
	 *
	 * @return PrivateKey
	 *
	 * @throws RuntimeException When it cannot be loaded as a private key
	 */
	private function issuanceKey(string $intermediatePrivPem): PrivateKey {
		$issuerPrivate = $this->keyLoader->load($intermediatePrivPem);
		if ($issuerPrivate instanceof PrivateKey === false) {
			throw new RuntimeException('Intermediate private key could not be loaded for issuance');
		}

		return $issuerPrivate;
	}//end issuanceKey()

	/**
	 * An unsigned certificate over the subject key and DN, with a new serial, valid for a year.
	 *
	 * @param PublicKey            $subjectPublic The subject public key
	 * @param array<string,string> $subjectDn     Ordered map of phpseclib DN prop => value
	 *
	 * @return X509
	 */
	private function newCertificateFor(PublicKey $subjectPublic, array $subjectDn): X509 {
		// PKCS1 padding on the subject key so the SPKI carries the plain
		// rsaEncryption OID: phpseclib's PSS default would emit an
		// id-RSASSA-PSS SPKI that WebCrypto/openssl consumers reject.
		$certificate = new X509($subjectPublic->withPadding(RSA::SIGNATURE_PKCS1));
		$this->addSubjectDn(certificate: $certificate, subjectDn: $subjectDn);
		$certificate->setSerialNumber((string)random_int(1, PHP_INT_MAX), 10);
		$certificate->setEndDate('+365 days');

		return $certificate;
	}//end newCertificateFor()

	/**
	 * The signed certificate as PEM.
	 *
	 * @param X509 $certificate The signed certificate
	 *
	 * @return string The PEM
	 *
	 * @throws RuntimeException When the export comes back empty
	 */
	private function exportPem(X509 $certificate): string {
		$pem = $certificate->toString();
		if ($pem === '') {
			throw new RuntimeException('phpseclib certificate export failed');
		}

		return $pem;
	}//end exportPem()

	/**
	 * Assemble and sign a new certificate that carries the old certificate's
	 * SubjectPublicKeyInfo and subject DN, signed by the intermediate. A name
	 * written as a T61String or a BMPString becomes a UTF8String with the same
	 * text; every other name is kept byte for byte.
	 *
	 * @param string $oldCert The current PEM certificate to re-sign
	 * @param string $intermediateCert The signing intermediate certificate (PEM)
	 * @param string $intermediateKeyPem The decrypted intermediate private key (PEM)
	 * @param string|null $fallbackCn CommonName to add when the old subject has none;
	 *                                an existing commonName is always kept
	 *
	 * @return string|null The new PEM certificate, or null when signing failed.
	 *
	 * @spec openspec/specs/certificate-lifecycle/spec.md
	 */
	public function resignPreservingSubject(string $oldCert, string $intermediateCert, string $intermediateKeyPem, ?string $fallbackCn = null): ?string {
		try {
			return $this->resigned(oldCert: $oldCert, intermediateCert: $intermediateCert, intermediateKeyPem: $intermediateKeyPem, fallbackCn: $fallbackCn);
		} catch (Throwable $exception) {
			return $this->warnResignFailed(exception: $exception);
		}//end try
	}//end resignPreservingSubject()

	/**
	 * The renewed certificate signed by the intermediate, or null when the old certificate or the key is unusable.
	 *
	 * @param string      $oldCert            The current PEM certificate
	 * @param string      $intermediateCert   The signing intermediate certificate (PEM)
	 * @param string      $intermediateKeyPem The decrypted intermediate private key (PEM)
	 * @param string|null $fallbackCn         CommonName to add when the old subject has none
	 *
	 * @return string|null
	 */
	private function resigned(string $oldCert, string $intermediateCert, string $intermediateKeyPem, ?string $fallbackCn): ?string {
		$certificate = $this->renewalOf(oldCert: $oldCert, fallbackCn: $fallbackCn);
		if ($certificate === null) {
			return null;
		}

		$issuerPrivate = $this->renewalKey(intermediateKeyPem: $intermediateKeyPem);
		if ($issuerPrivate === null) {
			return null;
		}

		$this->signWithIntermediate(certificate: $certificate, intermediateCertPem: $intermediateCert, issuerPrivate: $issuerPrivate);
		return $certificate->toString();
	}//end resigned()

	/**
	 * The unsigned renewal of a certificate: its public key and subject, a new serial and a new window.
	 *
	 * @param string      $oldCert    The current PEM certificate
	 * @param string|null $fallbackCn CommonName to add when the old subject has none
	 *
	 * @return X509|null Null when the old certificate carries no public key.
	 */
	private function renewalOf(string $oldCert, ?string $fallbackCn): ?X509 {
		$certificate = $this->withOldSubject(old: $this->keyLoader->loadCertificate($oldCert), fallbackCn: $fallbackCn);
		if ($certificate !== null) {
			$this->setRenewalWindow(certificate: $certificate);
		}

		return $certificate;
	}//end renewalOf()

	/**
	 * The intermediate private key that signs a renewal, or null when it does not load as one.
	 *
	 * @param string $intermediateKeyPem The decrypted intermediate private key (PEM)
	 *
	 * @return PrivateKey|null
	 */
	private function renewalKey(string $intermediateKeyPem): ?PrivateKey {
		$issuerPrivate = $this->keyLoader->loadPrivateKey($intermediateKeyPem);
		if ($issuerPrivate instanceof PrivateKey === false) {
			return null;
		}

		return $issuerPrivate;
	}//end renewalKey()

	/**
	 * Log why a re-sign failed, under the app, and answer no certificate.
	 *
	 * @param Throwable $exception What stopped the re-sign
	 *
	 * @return null
	 */
	private function warnResignFailed(Throwable $exception): null {
		$this->logger->warning(
			'Keepiq: phpseclib re-sign failed: ' . $exception->getMessage(),
			['app' => AppIdentity::APP_ID]
		);
		return null;
	}//end warnResignFailed()

	/**
	 * Start a renewal a day back, run it a year and give it a new serial.
	 *
	 * @param X509 $certificate The renewal, changed in place
	 *
	 * @return void
	 */
	private function setRenewalWindow(X509 $certificate): void {
		$certificate->setStartDate('-1 day');
		$certificate->setEndDate('+365 days');
		$certificate->setSerialNumber((string)random_int(1, PHP_INT_MAX), 10);
	}//end setRenewalWindow()

	/**
	 * A new certificate over the old one's public key and subject DN, with the
	 * legacy names re-encoded as UTF8Strings and the fallback commonName added
	 * only when the old subject has none.
	 *
	 * @param X509        $old        The certificate being renewed
	 * @param string|null $fallbackCn CommonName to add when the old subject has none
	 *
	 * @return X509|null Null when the old certificate carries no public key.
	 */
	private function withOldSubject(X509 $old, ?string $fallbackCn): ?X509 {
		$oldPublic = $old->getPublicKey();
		if ($oldPublic instanceof PublicKey === false) {
			return null;
		}

		// Same PKCS1 pin as issuance: a key read back from a certificate
		// carries phpseclib's PSS default, which would rewrite the SPKI.
		$certificate = new X509($oldPublic->withPadding(RSA::SIGNATURE_PKCS1));
		$certificate->setSubjectDN(self::utf8Subject(subjectDn: $old->getSubjectDN(X509::DN_ARRAY)));
		if ($this->needsFallbackCn(old: $old, fallbackCn: $fallbackCn) === true) {
			$certificate->addSubjectDNProp('id-at-commonName', $fallbackCn);
		}

		return $certificate;
	}//end withOldSubject()

	/**
	 * The subject DN with every T61String and BMPString name re-encoded as a
	 * UTF8String, as Keepiq now issues every name (#1282). A certificate
	 * issued under a host string_mask other than utf8only carries them, and a
	 * renewal would otherwise keep them. A UTF8String, PrintableString (such
	 * as the countryName) or IA5String is left as it is.
	 *
	 * @param array<string,mixed> $subjectDn The subject DN as phpseclib's DN_ARRAY
	 *
	 * @return array<string,mixed>
	 */
	private static function utf8Subject(array $subjectDn): array {
		foreach ($subjectDn['rdnSequence'] as $rdnIndex => $rdn) {
			foreach ($rdn as $attributeIndex => $attribute) {
				$subjectDn['rdnSequence'][$rdnIndex][$attributeIndex]['value'] = self::utf8Name(name: $attribute['value']);
			}
		}

		return $subjectDn;
	}//end utf8Subject()

	/**
	 * A T61String or BMPString name as a UTF8String with the same text, and
	 * any other name as it is. OpenSSL writes a T61String byte for byte from
	 * Latin-1 and a BMPString as UTF-16BE (UCS-2), and phpseclib's conversion
	 * reads them the same way: one byte, or two big-endian bytes, per
	 * character.
	 *
	 * @param mixed $name The attribute value
	 *
	 * @return mixed
	 */
	private static function utf8Name(mixed $name): mixed {
		if ($name instanceof TeletexString || $name instanceof BMPString) {
			return $name->toUTF8String();
		}

		return $name;
	}//end utf8Name()

	/**
	 * Whether a fallback commonName is given and the old subject has none.
	 *
	 * @param X509        $old        The certificate being renewed
	 * @param string|null $fallbackCn CommonName to add when the old subject has none
	 *
	 * @return bool
	 */
	private function needsFallbackCn(X509 $old, ?string $fallbackCn): bool {
		return $fallbackCn !== null && $fallbackCn !== '' && $old->hasSubjectDNProp('id-at-commonName') === false;
	}//end needsFallbackCn()

	/**
	 * Add each subject DN property in the given order.
	 *
	 * @param X509                 $certificate The certificate, changed in place
	 * @param array<string,string> $subjectDn   The DN property per name
	 *
	 * @return void
	 */
	private function addSubjectDn(X509 $certificate, array $subjectDn): void {
		foreach ($subjectDn as $dnProp => $dnValue) {
			$certificate->addSubjectDNProp($dnProp, $dnValue);
		}
	}//end addSubjectDn()

	/**
	 * Sign a certificate with the intermediate: copy the intermediate's
	 * subject DN and key identifier into the issuer fields, mark it no CA
	 * (every certificate signed here is a user's or an application's), then
	 * sign with PKCS#1 v1.5 (sha256WithRSAEncryption), for issuance and
	 * renewal alike.
	 *
	 * @param X509 $certificate The certificate to sign, signed in place
	 * @param string $intermediateCertPem The signing intermediate certificate (PEM)
	 * @param PrivateKey $issuerPrivate The intermediate's private key
	 *
	 * @return void
	 *
	 * @spec openspec/specs/certificate-lifecycle/spec.md
	 */
	private function signWithIntermediate(
		X509 $certificate,
		string $intermediateCertPem,
		PrivateKey $issuerPrivate,
	): void {
		$certificate->copySigningX509Attributes($this->keyLoader->loadCertificate($intermediateCertPem));
		$certificate->setExtension('id-ce-basicConstraints', ['cA' => false], true);
		$issuerPrivate->withPadding(RSA::SIGNATURE_PKCS1)->withHash('sha256')->sign($certificate);
	}//end signWithIntermediate()
}//end class
