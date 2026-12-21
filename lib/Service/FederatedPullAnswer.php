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
	 * The share's own fields, then the source secret's, as the recipient server's pull receives them.
	 *
	 * @param FederatedShare $row    The share
	 * @param Secret         $source The secret it is of
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
	 */
	public function body(FederatedShare $row, Secret $source): array
	{
		return ($this->shareFields(row: $row) + $this->sourceFields(source: $source));
	}//end body()

	/**
	 * Whether a share may be served to this pull: it is active and belongs to its secret's owner, as one that an
	 * ownership transfer left with the previous owner is not served, and the pull declared every value field it holds.
	 * An older Keepiq declares none and would build a copy without them; that refusal alone is logged, as answerPull()
	 * checks it last.
	 *
	 * @param FederatedShare    $row     The share
	 * @param Secret            $source  The secret it is of
	 * @param FederationPartner $partner The pulling partner
	 * @param array<array-key,mixed> $payload The pull request
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
	 */
	public function servable(FederatedShare $row, Secret $source, FederationPartner $partner, array $payload): bool
	{
		return $row->getStatus() === FederatedShare::STATUS_ACTIVE && $row->getOwnerId() === $source->getOwnerId()
			&& $this->valueFields->servable(row: $row, payload: $payload, logger: $this->logger, partner: $partner->getBaseUrl()) === true;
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
