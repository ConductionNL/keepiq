<?php

/**
 * Keepiq Federated Share Controller
 *
 * The owner's routes for sharing a secret with a user of a partner instance
 * (sharing-federated-recipients D4): the owner's browser posts the
 * ciphertext it made for the recipient's verified certificate, and lists the
 * federated shares of a secret.
 *
 * @category Controller
 * @package  OCA\Keepiq\Controller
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

namespace OCA\Keepiq\Controller;

use InvalidArgumentException;
use OCA\Keepiq\Attribute\VaultKeyProofRequired;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Exception\PartnerUpgradeRequiredException;
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\FederatedShareServiceInterface;
use OCA\Keepiq\Kernel\Contracts\VaultKeyProofServiceInterface;
use OCA\Keepiq\Service\PartnerRecipient;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use RuntimeException;
use Throwable;

/**
 * Owner-side federated share routes.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The routes map each share
 *   refusal to its own status, and the create input travels as a
 *   PartnerRecipient value object, which adds a coupling but no dependency.
 *
 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
 */
class FederatedShareController extends Controller {
	/**
	 * Constructor for FederatedShareController.
	 *
	 * @param IRequest $request The request object
	 * @param FederatedShareServiceInterface $shares The outbound federated shares
	 * @param IUserSession $userSession The user session
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only; no behaviour.
	 */
	public function __construct(
		IRequest $request,
		private FederatedShareServiceInterface $shares,
		private IUserSession $userSession,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Share one of the user's secrets with a user of an outbound partner.
	 *
	 * A secret that was shared with the user, a received copy, is refused with the message `not_shareable`,
	 * unless the user owns its source: their own copy of a secret they own is shared from that source, which the
	 * response's `sourceSecretId` names.
	 *
	 * Every federated recipient is a new party, so the vault key proof of
	 * user-sharing ("Sharing with a new party requires a verified key proof")
	 * is always asked.
	 *
	 * @param string $secretId The owner's secret
	 * @param string $recipientCloudId The recipient's cloud id
	 * @param string $certFingerprint SHA-256 of the recipient certificate the browser verified
	 * @param string $key The value, encrypted for the recipient
	 * @param string|null $login The login, encrypted for the recipient
	 * @param string|null $additionalFields The additional fields, encrypted for the recipient
	 * @param string|null $totp The TOTP seed, encrypted for the recipient
	 * @param string|null $passkeys The passkeys, encrypted for the recipient
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 201 400 403 404 409 502
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
	 * @spec openspec/specs/user-sharing/spec.md#requirement-sharing-with-a-new-party-requires-a-verified-key-proof
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-a-received-copy-is-not-shared-with-a-partner
	 */
	#[NoAdminRequired]
	#[VaultKeyProofRequired(binds: ['secretId', 'recipientCloudId'], purpose: VaultKeyProofServiceInterface::PURPOSE_SHARE_NEW_RECIPIENT)]
	public function create(
		string $secretId,
		string $recipientCloudId = '',
		string $certFingerprint = '',
		string $key = '',
		?string $login = null,
		?string $additionalFields = null,
		?string $totp = null,
		?string $passkeys = null,
	): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		return $this->createShare(
			recipient: new PartnerRecipient(cloudId: $recipientCloudId, certFingerprint: $certFingerprint),
			request: [
				'secretId' => $secretId,
				'userId' => $user->getUID(),
				'ciphertext' => [
					'key' => $key,
					'login' => $login,
					'additionalFields' => $additionalFields,
					'totp' => $totp,
					'passkeys' => $passkeys,
				],
			],
		);
	}//end create()

	/**
	 * Create the share and answer with it, or with the status its refusal maps to.
	 *
	 * @param PartnerRecipient $recipient The recipient partner
	 * @param array{secretId: string, userId: string, ciphertext: array} $request The owner's secret, the sharing user
	 *                                                                           and the value fields encrypted for the recipient
	 *
	 * @return JSONResponse
	 */
	private function createShare(PartnerRecipient $recipient, array $request): JSONResponse
	{
		try {
			$share = $this->shares->create(
				secretId: $request['secretId'],
				userId: $request['userId'],
				recipient: $recipient,
				ciphertext: $request['ciphertext'],
			);
		} catch (InvalidArgumentException | PartnerUpgradeRequiredException | ShareScanPendingException | RuntimeException $exception) {
			return $this->shareRefusal(exception: $exception);
		}

		return new JSONResponse(data: $share->jsonSerialize(), statusCode: Http::STATUS_CREATED);
	}//end createShare()

	/**
	 * The answer for a refused share. A partner with outbound off answers 403, as the lookups do; any other
	 * invalid-argument refusal, `not_a_partner` too, 400; a pending scan 409; an outdated partner and any other
	 * runtime refusal map as `upgradeRequired` and `refusal` say.
	 *
	 * @param Throwable $exception The refusal
	 *
	 * @return JSONResponse
	 */
	private function shareRefusal(Throwable $exception): JSONResponse
	{
		if ($exception instanceof PartnerUpgradeRequiredException) {
			return $this->upgradeRequired(exception: $exception, shareId: null);
		}

		if ($exception instanceof ShareScanPendingException) {
			return new JSONResponse(
				data: ['error' => 'share_scan_pending', 'message' => $exception->getMessage()],
				statusCode: Http::STATUS_CONFLICT
			);
		}

		if ($exception instanceof RuntimeException) {
			return $this->refusal(exception: $exception);
		}

		$status = (['outbound_disabled' => Http::STATUS_FORBIDDEN][$exception->getMessage()] ?? Http::STATUS_BAD_REQUEST);

		return new JSONResponse(data: ['message' => $exception->getMessage()], statusCode: $status);
	}//end shareRefusal()

	/**
	 * The federated shares of one of the user's own secrets.
	 * For the user's own received copy of a secret they own, the source's federated shares are listed first, followed
	 * by those of the copy.
	 *
	 * @param string $secretId The owner's secret
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-owner-updates-reach-the-remote-copy-and-revocation-removes-it
	 */
	#[NoAdminRequired]
	public function index(string $secretId): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$rows = $this->shares->listForSecret(secretId: $secretId, userId: $user->getUID());
		} catch (NotFoundException $exception) {
			return new JSONResponse(data: ['message' => $exception->getMessage()], statusCode: Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse(data: array_map(static fn ($row) => $row->jsonSerialize(), $rows));
	}//end index()

	/**
	 * Revoke a share; the recipient's instance deletes its copy (task 4.2).
	 *
	 * @param string $id The federated share
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404
	 * @openapi-status-unreachable 403 409 502
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-revocation-removes-bobs-copy
	 */
	#[NoAdminRequired]
	public function destroy(string $id): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$this->shares->revoke(shareId: $id, userId: $user->getUID());
		} catch (RuntimeException $exception) {
			return $this->refusal(exception: $exception);
		}

		return new JSONResponse(data: ['revoked' => $id]);
	}//end destroy()

	/**
	 * Suspend a share whose recipient certificate no longer verifies in the
	 * owner's browser (task 4.2).
	 *
	 * @param string $id The federated share
	 * @param string $reason Why, as the verifier reported it
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404
	 * @openapi-status-unreachable 403 409 502
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-owner-updates-reach-the-remote-copy-and-revocation-removes-it
	 */
	#[NoAdminRequired]
	public function suspend(string $id, string $reason = ''): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$row = $this->shares->suspend(shareId: $id, userId: $user->getUID(), reason: $reason);
		} catch (RuntimeException $exception) {
			return $this->refusal(exception: $exception);
		}

		return new JSONResponse(data: $row->jsonSerialize());
	}//end suspend()

	/**
	 * Map a service refusal to its status: not found, forbidden (a read-only
	 * copy), federation unavailable below Nextcloud 33, or a partner that
	 * did not take the share.
	 *
	 * @param RuntimeException $exception The refusal
	 *
	 * @return JSONResponse
	 */
	private function refusal(RuntimeException $exception): JSONResponse {
		$status = match (true) {
			$exception instanceof NotFoundException => Http::STATUS_NOT_FOUND,
			$exception instanceof ForbiddenException => Http::STATUS_FORBIDDEN,
			$exception->getMessage() === 'federation_unavailable' => Http::STATUS_CONFLICT,
			default => Http::STATUS_BAD_GATEWAY,
		};

		return new JSONResponse(data: ['message' => $exception->getMessage()], statusCode: $status);
	}//end refusal()

	/**
	 * The refusal of a share or update the recipient's instance is too old to hold.
	 *
	 * @param PartnerUpgradeRequiredException $exception The refusal
	 * @param string|null $shareId The federated share, null on a new share
	 *
	 * @return JSONResponse
	 */
	private function upgradeRequired(PartnerUpgradeRequiredException $exception, ?string $shareId): JSONResponse {
		$data = [
			'error' => PartnerUpgradeRequiredException::CODE,
			'message' => $exception->getMessage(),
			'requiredVersion' => $exception->getRequiredVersion(),
		];
		if ($shareId !== null) {
			$data['shareId'] = $shareId;
		}

		return new JSONResponse(data: $data, statusCode: Http::STATUS_CONFLICT);
	}//end upgradeRequired()
}//end class
