<?php

/**
 * Keepiq Federated Share Puller
 *
 * Fetches a federated share's ciphertext from the sending partner
 * (sharing-federated-recipients D4): a signed OCM request to
 * `<sender OCM endpoint>/keepiq/shares/{id}` with the share's shared secret
 * in the payload, through `requestRemoteOcmEndpoint()`. The answer counts
 * only when it is a ciphertext for this share's own recipient.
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

use OCA\Keepiq\Db\FederatedInbound;
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IResponse;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Security\ICrypto;
use RuntimeException;
use Throwable;

/**
 * Pulls ciphertext from the sending partner.
 *
 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
 */
class FederatedSharePuller {
	/**
	 * Constructor for FederatedSharePuller.
	 *
	 * @param FederationPartnerMapper $partnerMapper The partner a share came from
	 * @param IOCMDiscoveryService $ocmDiscovery Signed OCM requests
	 * @param ICrypto $crypto Opens the stored shared secret
	 * @param ICloudIdManager $cloudIdManager The recipient's cloud id
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only; no behaviour.
	 */
	public function __construct(
		private FederationPartnerMapper $partnerMapper,
		private IOCMDiscoveryService $ocmDiscovery,
		private ICrypto $crypto,
		private ICloudIdManager $cloudIdManager,
	) {
	}//end __construct()

	/**
	 * Ask the sender for the share's current ciphertext.
	 *
	 * @param FederatedInbound $row The inbound share
	 *
	 * @return array{name:string,url:?string,typeId:?string,key:string,login:?string,additionalFields:?string,totp:?string,passkeys:?string}
	 *
	 * @throws RuntimeException `pull_failed` for every failure
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
	 */
	public function pull(FederatedInbound $row): array {
		$recipient = $this->cloudIdManager->getCloudId($row->getRecipientUid(), null)->getId();
		$body      = $this->requestShare(row: $row, recipient: $recipient);
		if ($this->answersFor(body: $body, recipient: $recipient) === false) {
			throw new RuntimeException('pull_failed');
		}

		return $this->shareFields(body: $body, row: $row);
	}//end pull()

	/**
	 * Ask the sender's OCM endpoint for the share and read its answer.
	 *
	 * @param FederatedInbound $row       The inbound share
	 * @param string           $recipient The recipient's cloud id
	 *
	 * @return array<string,mixed> The decoded answer
	 *
	 * @throws RuntimeException `pull_failed` for every failure
	 */
	private function requestShare(FederatedInbound $row, string $recipient): array {
		try {
			$partner  = $this->partnerMapper->findById(id: $row->getPartnerId());
			$response = $this->ocmDiscovery->requestRemoteOcmEndpoint(
				FederatedCertificateService::OCM_CAPABILITY,
				$partner->getBaseUrl(),
				FederatedCertificateService::OCM_CAPABILITY . '/shares/' . rawurlencode($row->getRemoteShareId()),
				$this->pullPayload(row: $row, recipient: $recipient),
				'post',
			);
			return $this->answerBody(response: $response);
		} catch (Throwable) {
			throw new RuntimeException('pull_failed');
		}
	}//end requestShare()

	/**
	 * The pull request's payload.
	 *
	 * `sender` names the recipient, so the sender's Nextcloud can take the
	 * signer's origin from it to verify an RFC 9421 signature. `valueFields`
	 * tells the sender this copy can hold them.
	 *
	 * @param FederatedInbound $row       The inbound share
	 * @param string           $recipient The recipient's cloud id
	 *
	 * @return array{sharedSecret:string,sender:string,valueFields:list<string>}
	 */
	private function pullPayload(FederatedInbound $row, string $recipient): array {
		return [
			'sharedSecret' => $this->crypto->decrypt($row->getSharedSecretEnc()),
			'sender' => $recipient,
			'valueFields' => FederatedValueFields::VALUE_FIELDS,
		];
	}//end pullPayload()

	/**
	 * The decoded body of a 200 answer.
	 *
	 * @param IResponse $response The sender's answer
	 *
	 * @return array<string,mixed> The decoded body
	 *
	 * @throws RuntimeException `pull_failed` when the answer is not a 200 JSON object
	 */
	private function answerBody(IResponse $response): array {
		$body = json_decode((string)$response->getBody(), true);
		if ($response->getStatusCode() !== 200 || is_array($body) === false) {
			throw new RuntimeException('pull_failed');
		}

		return $body;
	}//end answerBody()

	/**
	 * Whether the answer carries a key and is addressed to this recipient.
	 *
	 * @param array<string,mixed> $body      The decoded answer
	 * @param string              $recipient The recipient's cloud id
	 *
	 * @return bool
	 */
	private function answersFor(array $body, string $recipient): bool {
		return is_string($body['key'] ?? null) === true && $body['key'] !== ''
			&& (new CloudIdForm())->same((string)($body['recipientCloudId'] ?? ''), $recipient) === true;
	}//end answersFor()

	/**
	 * The share's fields from the answer, the name falling back to the stored one.
	 *
	 * @param array<string,mixed> $body The decoded answer, with a non-empty key
	 * @param FederatedInbound    $row  The inbound share
	 *
	 * @return array{name:string,url:?string,typeId:?string,key:string,login:?string,additionalFields:?string,totp:?string,passkeys:?string}
	 */
	private function shareFields(array $body, FederatedInbound $row): array {
		return [
			'name' => mb_substr((string)($body['name'] ?? $row->getName()), 0, 255),
			'url' => $this->optional(value: $body['url'] ?? null),
			'typeId' => $this->optional(value: $body['typeId'] ?? null),
			'key' => $body['key'],
			'login' => $this->optional(value: $body['login'] ?? null),
			'additionalFields' => $this->optional(value: $body['additionalFields'] ?? null),
			'totp' => $this->optional(value: $body['totp'] ?? null),
			'passkeys' => $this->optional(value: $body['passkeys'] ?? null),
		];
	}//end shareFields()

	/**
	 * A string value or null.
	 *
	 * @param mixed $value The value
	 *
	 * @return string|null
	 */
	private function optional(mixed $value): ?string {
		if (is_string($value) === false || $value === '') {
			return null;
		}

		return $value;
	}//end optional()
}//end class
