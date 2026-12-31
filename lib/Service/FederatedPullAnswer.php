<?php

/**
 * Keepiq Federated Pull Answer
 *
 * What a federated share serves to the recipient server's pull, and whether it may be served at all.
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

use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\Secret;
use OCP\Federation\ICloudIdManager;
use Psr\Log\LoggerInterface;

/**
 * Builds the body of a pull answer and decides whether a share may be served to it.
 *
 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
 */
class FederatedPullAnswer
{
	/**
	 * Constructor
	 *
	 * @param ICloudIdManager $cloudIdManager Resolves the owner's cloud id
	 * @param FederatedValueFields $valueFields The value-field rules a pull must satisfy
	 * @param LoggerInterface|null $logger Warns about a pull refused for the value fields it did not declare
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only; no behaviour.
	 */
	public function __construct(
		private readonly ICloudIdManager $cloudIdManager,
		private readonly FederatedValueFields $valueFields,
		private readonly ?LoggerInterface $logger=null,
	) {
	}//end __construct()

	/**
	 * The answer to a pull, or null when the pulling partner may not have this share: it must be the recipient's own
	 * partner, hold the shared secret, and the share must be live. The share's own fields come first, then the
	 * source secret's.
	 *
	 * @param FederatedShare $row  The share
	 * @param array{source: Secret, partner: FederationPartner|null, payload: array<array-key,mixed>} $pull The secret, partner, request
	 *
	 * @return array<string,mixed>|null
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
	 */
	public function answer(FederatedShare $row, array $pull): ?array
	{
		$partner = $pull['partner'];
		if ($partner === null) {
			return null;
		}

		if ($this->mayServe(row: $row, pull: ['source' => $pull['source'], 'partner' => $partner, 'payload' => $pull['payload']]) === false) {
			return null;
		}

		return ($this->shareFields(row: $row) + $this->sourceFields(source: $pull['source']));
	}//end answer()

	/**
	 * Whether the partner on the pull owns the share and the share may be served on it.
	 *
	 * @param FederatedShare $row  The share
	 * @param array{source: Secret, partner: FederationPartner, payload: array<array-key,mixed>} $pull The secret, partner, request
	 *
	 * @return bool
	 */
	private function mayServe(FederatedShare $row, array $pull): bool
	{
		return $pull['partner']->getId() === $row->getPartnerId()
			&& $this->holdsSecret(row: $row, payload: $pull['payload']) === true
			&& $this->servable(row: $row, pull: $pull) === true;
	}//end mayServe()

	/**
	 * Whether the pull carries the secret this share was made with.
	 *
	 * @param FederatedShare         $row     The share
	 * @param array<array-key,mixed> $payload The pull request, `{sharedSecret}`
	 *
	 * @return bool
	 */
	private function holdsSecret(FederatedShare $row, array $payload): bool
	{
		return hash_equals($row->getSharedSecretHash(), hash('sha256', (string) ($payload['sharedSecret'] ?? ''))) === true;
	}//end holdsSecret()

	/**
	 * Whether a share may be served to this pull: it is active and belongs to its secret's owner, as one that an
	 * ownership transfer left with the previous owner is not served, and the pull declared every value field it holds.
	 * An older Keepiq declares none and would build a copy without them; that refusal alone is logged, as answer()
	 * checks it last.
	 *
	 * @param FederatedShare $row  The share
	 * @param array{source: Secret, partner: FederationPartner, payload: array<array-key,mixed>} $pull The secret, partner, request
	 *
	 * @return bool
	 */
	private function servable(FederatedShare $row, array $pull): bool
	{
		return $row->getStatus() === FederatedShare::STATUS_ACTIVE && $row->getOwnerId() === $pull['source']->getOwnerId()
			&& $this->valueFields->servable(row: $row, payload: $pull['payload'], logger: $this->logger, partner: $pull['partner']->getBaseUrl()) === true;
	}//end servable()

	/**
	 * The share's own fields.
	 *
	 * @param FederatedShare $row The share
	 *
	 * @return array<string,mixed>
	 */
	private function shareFields(FederatedShare $row): array
	{
		return [
			'shareId' => $row->getId(),
			'ownerCloudId' => $this->cloudIdManager->getCloudId($row->getOwnerId(), null)->getId(),
			'recipientCloudId' => $row->getRecipientCloudId(),
			'recipientCertFingerprint' => $row->getRecipientCertFingerprint(),
			'key' => $row->getKey(),
			'login' => $row->getLogin(),
			'additionalFields' => $row->getAdditionalFields(),
			'totp' => $row->getTotp(),
			'passkeys' => $row->getPasskeys(),
			'updatedAt' => $row->getUpdatedAt()?->format(DATE_ATOM),
		];
	}//end shareFields()

	/**
	 * The source secret's own fields in a pull answer.
	 *
	 * @param Secret $source The secret the share is of
	 *
	 * @return array<string,mixed>
	 */
	private function sourceFields(Secret $source): array
	{
		return [
			'name' => $source->getName(),
			'url' => $source->getUrl(),
			'typeId' => $source->getTypeId(),
		];
	}//end sourceFields()
}//end class
