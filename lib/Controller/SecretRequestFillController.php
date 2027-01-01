<?php

/**
 * Keepiq Secret Request Fill Controller
 *
 * Public (unauthenticated) API controller backing the secret-request
 * fill-in flow. The recipient receives a one-time URL that contains an
 * opaque token; this controller resolves the token to the requested
 * field list + the application's RSA public certificate (Phase 1) and
 * accepts the encrypted field map back from the browser (Phase 2).
 *
 * Plaintext NEVER reaches the server: the browser imports the public
 * key, encrypts each field with RSA-OAEP-SHA256, and POSTs the resulting
 * base64 blobs. The service stores them as the canonical encrypted
 * blobs on the underlying Secret.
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

use InvalidArgumentException;
use OCA\Keepiq\Db\SecretRequest;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\EncryptionSuiteServiceInterface;
use OCA\Keepiq\Kernel\Contracts\SecretRequestServiceInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use Throwable;

/**
 * Public controller for the SecretRequest fill-in flow.
 *
 * @spec openspec/changes/implement-secret-requests/tasks.md#task-4.2
 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
 */
class SecretRequestFillController extends OCSController {
	/**
	 * Constructor.
	 *
	 * @param IRequest $request The request object
	 * @param SecretRequestServiceInterface $secretRequestService The secret-request service
	 * @param EncryptionSuiteServiceInterface $suiteService The suite lookup service
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private SecretRequestServiceInterface $secretRequestService,
		private EncryptionSuiteServiceInterface $suiteService,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Phase 1: resolve a token to its public metadata.
	 *
	 * Returns the list of requested fields and, in `field_schemas`, their schemas
	 * by name; in `secret_type`, the system type of the Secret they fill (null for
	 * a custom type); the public certificate the browser must import to encrypt the
	 * responses; and the current status so the page can render "expired" /
	 * "fulfilled" / "temporarily unavailable" messages without leaking
	 * ownership.
	 *
	 * @param string $token The opaque request token from the URL
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404 408 410 423
	 *
	 * @spec openspec/changes/implement-secret-requests/tasks.md#task-4.2
	 * @spec openspec/specs/builtin-type-fields/spec.md#requirement-the-fill-page-shows-the-fields-of-the-requested-type
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 20, period: 60)]
	public function show(string $token): JSONResponse {
		try {
			$request = $this->secretRequestService->getByToken(token: $token);
		} catch (InvalidArgumentException $e) {
			$status = $e->getCode();
			if ($status <= 0) {
				$status = Http::STATUS_NOT_FOUND;
			}

			return $this->refusal(error: $e, token: $token)->setStatus($status);
		} catch (Throwable) {
			return $this->message(text: 'Request not found', status: Http::STATUS_NOT_FOUND);
		}

		try {
			$suite = $this->suiteService->getSuite(id: $request->getEncryptionSuiteId());
		} catch (Throwable) {
			return $this->message(text: 'Recipient encryption suite is unavailable', status: Http::STATUS_SERVICE_UNAVAILABLE);
		}

		return new JSONResponse(data: $this->requestView(request: $request, certificate: $suite->getCertificate()));
	}//end show()

	/**
	 * The request as the fill page reads it.
	 *
	 * @param SecretRequest $request The request
	 * @param string $certificate The recipient's suite certificate
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/builtin-type-fields/spec.md#requirement-the-fill-page-shows-the-fields-of-the-requested-type
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	private function requestView(SecretRequest $request, string $certificate): array {
		return [
			'token' => $request->getToken(),
			'status' => $request->getStatus(),
			'requested_fields' => $this->requestedFieldsOf(request: $request),
			'secret_type' => $this->secretRequestService->secretTypeName(request: $request),
			'field_schemas' => $request->decodedFieldSchemas(),
			'is_re_request' => $request->getIsReRequest(),
			'expires_at' => $request->getExpiresAt()?->format(DATE_ATOM),
			'public_certificate' => $certificate,
		];
	}//end requestView()

	/**
	 * The fields a request asks for, or an empty list when its stored value
	 * is not a JSON array.
	 *
	 * @param SecretRequest $request The request
	 *
	 * @return array
	 */
	private function requestedFieldsOf(SecretRequest $request): array {
		$requestedFields = json_decode(json: $request->getRequestedFields(), associative: true);
		if (is_array($requestedFields) === false) {
			return [];
		}

		return $requestedFields;
	}//end requestedFieldsOf()

	/**
	 * The refusal for a request that cannot be shown or filled.
	 *
	 * `reason` is the only part the recipient can be shown in their own
	 * language. `message` is composed server-side in English and stays for API
	 * callers and logs; the page uses the reason.
	 *
	 * @param InvalidArgumentException $error The refusal
	 * @param string                   $token The request token
	 *
	 * @return JSONResponse The refusal body; the caller sets the HTTP status
	 */
	private function refusal(InvalidArgumentException $error, string $token): JSONResponse {
		return new JSONResponse(
			data: [
				'message' => $error->getMessage(),
				'reason' => $this->secretRequestService->refusalReason(token: $token),
			]
		);
	}//end refusal()

	/**
	 * Phase 2: accept the encrypted field map back from the browser.
	 *
	 * The body is expected to be `{ encrypted_fields: { fieldName: base64,
	 * ... } }`. Each value is treated as opaque ciphertext and persisted
	 * directly via `SecretRequestService::fill`. Plaintext NEVER reaches
	 * this controller.
	 *
	 * @param string $token The opaque request token
	 * @param array<string, string> $encryptedFields The encrypted field map
	 * @param array|null $plainFields Plaintext metadata (url); unencrypted by design
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403 404 408 409 410 423 500
	 *
	 * @spec openspec/changes/implement-secret-requests/tasks.md#task-4.2
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 20, period: 60)]
	public function fill(
		string $token,
		?array $encryptedFields = null,
		?array $plainFields = null,
	): JSONResponse {
		// A missing field body is a client validation error, not a 500. Without
		// a nullable default, NC's dispatcher passes null for an omitted
		// `encryptedFields` and PHP raises a TypeError before the body runs.
		if (empty($encryptedFields) === true) {
			return $this->message(text: 'encryptedFields is required', status: Http::STATUS_BAD_REQUEST);
		}

		try {
			// Plaintext metadata (url) by design: encrypting it would put
			// ciphertext in a searchable column.
			$entity = $this->secretRequestService->fill(token: $token, encryptedFields: $encryptedFields, plainFields: (array)$plainFields);
		} catch (Throwable $e) {
			return $this->fillFailure(error: $e, token: $token);
		}

		return $this->fulfilled(entity: $entity);
	}//end fill()

	/**
	 * The answer for a fill that completed.
	 *
	 * @param SecretRequest $entity The fulfilled request
	 *
	 * @return JSONResponse
	 */
	private function fulfilled(SecretRequest $entity): JSONResponse {
		return new JSONResponse(data: ['status' => $entity->getStatus(), 'fulfilled_at' => $entity->getFulfilledAt()?->format(DATE_ATOM)]);
	}//end fulfilled()

	/**
	 * The response for a fill that did not complete.
	 *
	 * A refusal of the secret's holder (also a secret whose share row waits for
	 * the share quarantine scan) tells the filler its outcome only; the request
	 * stays pending.
	 *
	 * @param Throwable $error The failure
	 * @param string    $token The request token
	 *
	 * @return JSONResponse
	 */
	private function fillFailure(Throwable $error, string $token): JSONResponse {
		if ($error instanceof InvalidArgumentException) {
			// A code below 400 is not an HTTP error status: answer 400.
			$status = max($error->getCode(), Http::STATUS_BAD_REQUEST);

			return $this->refusal(error: $error, token: $token)->setStatus($status);
		}

		if ($error instanceof ForbiddenException || $error instanceof NotFoundException || $error instanceof ShareScanPendingException) {
			return $this->message(text: 'The secret this request writes to cannot be changed', status: Http::STATUS_FORBIDDEN);
		}

		return $this->message(text: 'Unable to fulfil request', status: Http::STATUS_INTERNAL_SERVER_ERROR);
	}//end fillFailure()

	/**
	 * A response that carries only a message.
	 *
	 * @param string $text   The message
	 * @param int    $status The HTTP status
	 *
	 * @return JSONResponse
	 */
	private function message(string $text, int $status): JSONResponse {
		return new JSONResponse(data: ['message' => $text], statusCode: $status);
	}//end message()
}//end class
