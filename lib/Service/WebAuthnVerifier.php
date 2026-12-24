<?php

/**
 * Keepiq WebAuthn Verifier
 *
 * Server-side verification of a passkey enrolment, built on the WebAuthn
 * library Nextcloud core ships and uses for its own passkey login
 * (web-auth/webauthn-lib 4.9, lib/private/Authentication/WebAuthn). The
 * library is provided by the server at runtime; Keepiq does not bundle a
 * second copy. Attestation formats match core: `none` only.
 *
 * An enrolment carries two ceremonies: the create() attestation, which
 * proves the client data (type, challenge, origin) and the relying party
 * hash and yields the credential public key, and a get() assertion over a
 * second challenge, whose signature and counter prove the authenticator
 * holds the private key of that public key. A passkey unlock carries one
 * get() assertion, checked against the stored public key and counter.
 * Browser-extension ceremonies use ExtensionCeremonySteps, which trusts
 * only the pinned and admin-added extension origins, and require user
 * verification.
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

use OCA\Keepiq\Db\EnrolledCredential;
use Cose\Algorithm\Manager as AlgorithmManager;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Cose\Algorithm\Signature\RSA\RS256;
use Cose\Algorithms;
use Symfony\Component\Uid\NilUuid;
use OCA\Keepiq\Exception\PasskeyCounterException;
use OCA\Keepiq\Exception\PasskeyVerificationException;
use Throwable;
use Webauthn\AttestationStatement\AttestationObjectLoader;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialLoader;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialSource;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\Exception\CounterException;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * Verifies a passkey enrolment's attestation and proof assertion.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Each WebAuthn ceremony object
 * (options, entities, validators, loaders, algorithms) is its own library class.
 *
 * @spec openspec/specs/passkey-vault-login/spec.md#requirement-passkey-enrollment-requires-an-unlocked-vault
 */
class WebAuthnVerifier {
	/**
	 * Relying parties allowed over plain http, as core allows.
	 *
	 * @var string[]
	 */
	private const INSECURE_RP_IDS = ['localhost'];

	/**
	 * Constructor for WebAuthnVerifier.
	 *
	 * @param ExtensionCeremonySteps $extensionSteps The step lists of extension ceremonies
	 *
	 * @return void
	 */
	public function __construct(
		private ExtensionCeremonySteps $extensionSteps,
	) {
	}//end __construct()

	/**
	 * Verify an enrolment: the create() attestation against the first
	 * challenge, then the get() assertion of the same credential against
	 * the second one.
	 *
	 * @param string $uid The enrolling user (the WebAuthn user handle)
	 * @param string $rpId The relying party id the ceremony must be bound to
	 * @param EnrolmentProof $proof The create() and get() challenges the server issued and the PublicKeyCredentials answering them
	 * @param bool $extension Whether a browser extension runs the ceremony
	 *
	 * @return VerifiedPasskey
	 *
	 * @throws PasskeyVerificationException When any check fails
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) Selects the extension step list; every other check is shared.
	 *
	 * @spec openspec/specs/passkey-vault-login/spec.md#requirement-passkey-enrollment-requires-an-unlocked-vault
	 */
	public function verifyEnrolment(string $uid, string $rpId, EnrolmentProof $proof, bool $extension = false): VerifiedPasskey {
		if (class_exists(AuthenticatorAttestationResponseValidator::class) === false) {
			throw new PasskeyVerificationException(message: 'The server WebAuthn library is not available');
		}

		try {
			$ceremony = new PasskeyCeremony(uid: $uid, rpId: $rpId, extension: $extension);
			$source   = $this->verifyAttestation(ceremony: $ceremony, challenge: $proof->challenge, attestation: $proof->attestation);
			$source   = $this->verifyAssertion(
				ceremony: $ceremony,
				challenge: $proof->assertionChallenge,
				assertion: $proof->assertion,
				source: $source,
			);
		} catch (Throwable $throwable) {
			throw self::refusal(throwable: $throwable);
		}

		return new VerifiedPasskey(
			credentialId: $this->b64url(raw: $source->publicKeyCredentialId),
			publicKey: $this->b64url(raw: $source->credentialPublicKey),
			aaguid: $source->aaguid->toRfc4122(),
			counter: $source->counter,
		);
	}//end verifyEnrolment()

	/**
	 * Verify an unlock: the get() assertion of an enrolled credential
	 * against the issued challenge, its stored public key and counter.
	 *
	 * @param PasskeyCeremony $ceremony The unlocking user, the relying party id and whether an extension runs it
	 * @param string $challenge The raw get() challenge the server issued
	 * @param array<string,mixed> $assertion The get() PublicKeyCredential as JSON
	 * @param EnrolledCredential $enrolled The enrolled base64url credential id, base64url COSE public key and signature counter
	 *
	 * @return int The signature counter the assertion carried
	 *
	 * @throws PasskeyCounterException When the counter did not increase
	 * @throws PasskeyVerificationException When any other check fails
	 *
	 * @spec openspec/specs/passkey-vault-login/spec.md#requirement-passwordless-unlock-derives-the-unlock-key-client-side
	 */
	public function verifyUnlock(
		PasskeyCeremony $ceremony,
		string $challenge,
		array $assertion,
		EnrolledCredential $enrolled,
	): int {
		if (class_exists(AuthenticatorAssertionResponseValidator::class) === false) {
			throw new PasskeyVerificationException(message: 'The server WebAuthn library is not available');
		}

		$source = $this->enrolledSource(enrolled: $enrolled, uid: $ceremony->uid);

		try {
			$source = $this->verifyAssertion(
				ceremony: $ceremony,
				challenge: $challenge,
				assertion: $assertion,
				source: $source,
			);
		} catch (Throwable $throwable) {
			throw self::refusal(throwable: $throwable);
		}

		return $source->counter;
	}//end verifyUnlock()

	/**
	 * The enrolled credential as the library's credential source.
	 *
	 * @param EnrolledCredential $enrolled The enrolled base64url credential id, base64url COSE public key and signature counter
	 * @param string             $uid      The unlocking user, the credential's user handle
	 *
	 * @return PublicKeyCredentialSource
	 *
	 * @throws PasskeyVerificationException When the credential has no public key
	 */
	private function enrolledSource(EnrolledCredential $enrolled, string $uid): PublicKeyCredentialSource {
		$rawKey = $this->publicKeyOf(enrolled: $enrolled);

		return new PublicKeyCredentialSource(
			publicKeyCredentialId: $this->fromB64url(value: $enrolled->credentialId),
			type: PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
			transports: [],
			attestationType: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
			trustPath: new EmptyTrustPath(),
			aaguid: new NilUuid(),
			credentialPublicKey: $rawKey,
			userHandle: $uid,
			counter: $enrolled->counter,
		);
	}//end enrolledSource()

	/**
	 * The raw COSE public key of an enrolled credential.
	 *
	 * @param EnrolledCredential $enrolled The enrolled credential
	 *
	 * @return string The decoded key, never empty
	 *
	 * @throws PasskeyVerificationException When the credential has no public key
	 */
	private function publicKeyOf(EnrolledCredential $enrolled): string {
		$rawKey = $this->fromB64url(value: $enrolled->publicKey);
		if ($rawKey === '') {
			throw new PasskeyVerificationException(message: 'The passkey has no verified public key');
		}

		return $rawKey;
	}//end publicKeyOf()

	/**
	 * The refusal a failed check surfaces as: a counter that did not
	 * increase is told apart, so the caller can suspend the credential.
	 *
	 * @param Throwable $throwable The failure
	 *
	 * @return PasskeyVerificationException
	 */
	private static function refusal(Throwable $throwable): PasskeyVerificationException {
		if ($throwable instanceof PasskeyVerificationException) {
			return $throwable;
		}

		if ($throwable instanceof CounterException) {
			return new PasskeyCounterException(message: $throwable->getMessage(), code: 0, previous: $throwable);
		}

		return new PasskeyVerificationException(message: $throwable->getMessage(), code: 0, previous: $throwable);
	}//end refusal()

	/**
	 * Check the create() response: client data type, challenge and origin,
	 * relying party hash, user presence, algorithm and attestation format.
	 *
	 * @param PasskeyCeremony $ceremony The enrolling user, relying party id and runner
	 * @param string $challenge The raw create() challenge
	 * @param array<string,mixed> $attestation The create() PublicKeyCredential
	 *
	 * @return PublicKeyCredentialSource The attested credential
	 */
	private function verifyAttestation(PasskeyCeremony $ceremony, string $challenge, array $attestation): PublicKeyCredentialSource {
		$response = $this->load(json: $attestation)->response;
		if (($response instanceof AuthenticatorAttestationResponse) === false) {
			throw new PasskeyVerificationException(message: 'Not an attestation response');
		}

		self::assertClientDataType(actual: $response->clientDataJSON->type, expected: 'webauthn.create');

		$options = new PublicKeyCredentialCreationOptions(
			rp: new PublicKeyCredentialRpEntity('Keepiq', $ceremony->rpId),
			user: new PublicKeyCredentialUserEntity($ceremony->uid, $ceremony->uid, $ceremony->uid),
			challenge: $challenge,
			pubKeyCredParams: [
				new PublicKeyCredentialParameters(PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, Algorithms::COSE_ALGORITHM_ES256),
				new PublicKeyCredentialParameters(PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, Algorithms::COSE_ALGORITHM_RS256),
			],
			authenticatorSelection: new AuthenticatorSelectionCriteria(userVerification: self::userVerification(extension: $ceremony->extension)),
			attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
		);
		$steps = $this->ceremonies()->creationCeremony();
		if ($ceremony->extension === true) {
			$steps = $this->extensionSteps->creation(attestation: $this->attestationSupport());
		}

		$validator = new AuthenticatorAttestationResponseValidator(ceremonyStepManager: $steps);

		return $validator->check($response, $options, $ceremony->rpId);
	}//end verifyAttestation()

	/**
	 * Check the get() response of the just-attested credential: credential
	 * id, user handle, client data type, challenge and origin, relying party
	 * hash, user presence, signature and counter.
	 *
	 * @param PasskeyCeremony $ceremony The user, relying party id and runner
	 * @param string $challenge The raw get() challenge
	 * @param array<string,mixed> $assertion The get() PublicKeyCredential
	 * @param PublicKeyCredentialSource $source The attested credential
	 *
	 * @return PublicKeyCredentialSource The credential with its new counter
	 */
	private function verifyAssertion(
		PasskeyCeremony $ceremony,
		string $challenge,
		array $assertion,
		PublicKeyCredentialSource $source,
	): PublicKeyCredentialSource {
		$credential = $this->load(json: $assertion);
		$response = $credential->response;
		if (($response instanceof AuthenticatorAssertionResponse) === false) {
			throw new PasskeyVerificationException(message: 'Not an assertion response');
		}

		self::assertClientDataType(actual: $response->clientDataJSON->type, expected: 'webauthn.get');

		if (hash_equals($source->publicKeyCredentialId, $credential->rawId) === false) {
			throw new PasskeyVerificationException(message: 'The assertion is for another credential');
		}

		$options = new PublicKeyCredentialRequestOptions(
			challenge: $challenge,
			rpId: $ceremony->rpId,
			allowCredentials: [
				new PublicKeyCredentialDescriptor(
					PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
					$source->publicKeyCredentialId
				),
			],
			userVerification: self::userVerification(extension: $ceremony->extension),
		);
		$steps = $this->ceremonies()->requestCeremony();
		if ($ceremony->extension === true) {
			$steps = $this->extensionSteps->request(algorithms: $this->algorithms());
		}

		$validator = new AuthenticatorAssertionResponseValidator(ceremonyStepManager: $steps);

		return $validator->check($source, $response, $options, $ceremony->rpId, $ceremony->uid);
	}//end verifyAssertion()

	/**
	 * Refuse client data of the other ceremony: the library accepts both
	 * types for either ceremony.
	 *
	 * @param string $actual The client data type
	 * @param string $expected The type this ceremony must carry
	 *
	 * @return void
	 *
	 * @throws PasskeyVerificationException When the type differs
	 */
	private static function assertClientDataType(string $actual, string $expected): void {
		if ($actual !== $expected) {
			throw new PasskeyVerificationException(message: 'The client data type is not ' . $expected);
		}
	}//end assertClientDataType()

	/**
	 * Parse a PublicKeyCredential JSON object.
	 *
	 * @param array<string,mixed> $json The credential as the client serialised it
	 *
	 * @return PublicKeyCredential
	 */
	private function load(array $json): PublicKeyCredential {
		$loader = new PublicKeyCredentialLoader(new AttestationObjectLoader($this->attestationSupport()));

		return $loader->loadArray($json);
	}//end load()

	/**
	 * The ceremony step factory: core's attestation formats and algorithms.
	 *
	 * @return CeremonyStepManagerFactory
	 */
	private function ceremonies(): CeremonyStepManagerFactory {
		$factory = new CeremonyStepManagerFactory();
		$factory->setSecuredRelyingPartyId(self::INSECURE_RP_IDS);
		$factory->setAttestationStatementSupportManager($this->attestationSupport());
		$factory->setAlgorithmManager($this->algorithms());

		return $factory;
	}//end ceremonies()

	/**
	 * The accepted signature algorithms, as core accepts them.
	 *
	 * @return AlgorithmManager
	 */
	private function algorithms(): AlgorithmManager {
		return (new AlgorithmManager())->add(new ES256(), new RS256());
	}//end algorithms()

	/**
	 * The user verification an extension ceremony requires; web
	 * ceremonies prefer it.
	 *
	 * @param bool $extension Whether a browser extension runs the ceremony
	 *
	 * @return string
	 */
	private static function userVerification(bool $extension): string {
		if ($extension === true) {
			return PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED;
		}

		return PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_PREFERRED;
	}//end userVerification()

	/**
	 * The accepted attestation statement formats.
	 *
	 * @return AttestationStatementSupportManager
	 */
	private function attestationSupport(): AttestationStatementSupportManager {
		return new AttestationStatementSupportManager([new NoneAttestationStatementSupport()]);
	}//end attestationSupport()

	/**
	 * Unpadded base64url, the encoding the clients use for credential ids.
	 *
	 * @param string $raw Raw bytes
	 *
	 * @return string
	 */
	private function b64url(string $raw): string {
		return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
	}//end b64url()

	/**
	 * Decode unpadded base64url; an empty string when it does not decode.
	 *
	 * @param string $value The base64url text
	 *
	 * @return string Raw bytes
	 */
	private function fromB64url(string $value): string {
		$raw = base64_decode(strtr($value, '-_', '+/'), true);
		if ($raw === false) {
			return '';
		}

		return $raw;
	}//end fromB64url()
}//end class
