<?php

/**
 * Keepiq HandoverWriter
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Handover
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

namespace OCA\Keepiq\Service\Handover;

use DateInterval;
use DateTime;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Db\SecretVersionMapper;
use OCA\Keepiq\Exception\HandoverException;
use OCP\IDBConnection;
use Throwable;

/**
 * Stores a checked handover and its sealed items in one transaction. Each
 * content key is wrapped with ICrypto before anything is written; the raw
 * key is never stored.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Writing a handover touches both tables, the sealer, the vault version and the transaction
 *   in one place on purpose.
 */
class HandoverWriter {
	/**
	 * Constructor.
	 *
	 * @param HandoverSealer      $sealer    The sealer
	 * @param HandoverMapper      $handovers The handover mapper
	 * @param HandoverItemMapper  $items     The item mapper
	 * @param SecretVersionMapper $versions  The secret version mapper
	 * @param IDBConnection       $db        The database connection
	 * @param HandoverIds $ids Makes row ids
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverSealer $sealer,
		private HandoverMapper $handovers,
		private HandoverItemMapper $items,
		private SecretVersionMapper $versions,
		private IDBConnection $db,
		private HandoverIds $ids = new HandoverIds(),
	) {
	}//end __construct()

	/**
	 * Write a handover.
	 *
	 * @param HandoverDraft        $draft   The draft
	 * @param array<string, mixed> $checked The client, environment and recipients from HandoverCheck
	 * @param array<string, string> $staff  ['uid' => ..., 'name' => ...]
	 * @param DateTime             $now     The current time
	 *
	 * @return array{0: Handover, 1: array<int, HandoverItem>}
	 *
	 * @throws HandoverException 422 when an item id is taken or a sealed item is malformed
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
	 */
	public function write(HandoverDraft $draft, array $checked, array $staff, DateTime $now): array {
		$expiresAt = (clone $now)->add(new DateInterval('PT' . $draft->expiryHours . 'H'));
		$handover  = $this->handover(draft: $draft, checked: $checked, staff: $staff, times: [$now, $expiresAt]);
		$rows      = [];
		foreach ($draft->items as $item) {
			if ($this->items->exists(id: (string)$item['id']) === true) {
				throw new HandoverException(message: 'Item id already used', status: 422, check: 'items');
			}

			$rows[] = $this->item(item: $item, handoverId: $handover->getId(), times: [$now, $expiresAt]);
		}

		$this->db->beginTransaction();
		try {
			$this->handovers->insert($handover);
			foreach ($rows as $row) {
				$this->items->insert($row);
			}

			$this->db->commit();
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}

		return [$handover, $rows];
	}//end write()

	/**
	 * Build the handover row.
	 *
	 * @param HandoverDraft         $draft   The draft
	 * @param array<string, mixed>  $checked The checked client data
	 * @param array<string, string> $staff   The staff uid and name
	 * @param array<int, DateTime>  $times   [created, expires]
	 *
	 * @return Handover
	 */
	private function handover(HandoverDraft $draft, array $checked, array $staff, array $times): Handover {
		$handover = new Handover();
		$handover->setId($this->ids->uuid());
		$handover->setClientOrganisationId((string)$checked['client']['id']);
		$handover->setClientOrganisationName((string)$checked['client']['name']);
		$handover->setEnvironmentRef((string)$checked['environment']['ref']);
		$handover->setEnvironmentLabel((string)$checked['environment']['label']);
		$handover->setRecipients((string)json_encode($checked['recipients']));
		$handover->setNote($draft->note);
		$handover->setExpiresAt($times[1]);
		$handover->setConfirmationRequired($draft->confirmationRequired);
		$handover->setRotationAllowed($draft->rotationAllowed);
		$handover->setCreatedBy($staff['uid']);
		$handover->setCreatedByName($staff['name']);
		$handover->setCreatedAt($times[0]);
		$handover->setResendOf($draft->resendOf);
		$handover->setRotationRequestId($draft->rotationRequestId);

		return $handover;
	}//end handover()

	/**
	 * Build one sealed item row; wraps its key.
	 *
	 * @param array<string, mixed> $item       The draft item
	 * @param string               $handoverId The handover id
	 * @param array<int, DateTime> $times      [created, expires]
	 *
	 * @return HandoverItem
	 */
	private function item(array $item, string $handoverId, array $times): HandoverItem {
		$row = new HandoverItem();
		$row->setId((string)$item['id']);
		$row->setHandoverId($handoverId);
		$row->setSecretId((string)$item['secretId']);
		$row->setSecretVersion($this->versions->nextVersionNumber((string)$item['secretId']));
		$row->setLabel((string)$item['label']);
		$row->setType((string)$item['type']);
		$row->setFieldLabels((string)json_encode($item['fieldLabels']));
		$row->setWrappedKey(
			$this->sealer->wrap(
				keyB64: (string)$item['key'],
				nonceB64: (string)$item['nonce'],
				ciphertextB64: (string)$item['ciphertext']
			)
		);
		$row->setCiphertext((string)$item['ciphertext']);
		$row->setNonce((string)$item['nonce']);
		$row->setStatus(HandoverStatus::SENT);
		$row->setExpiresAt($times[1]);
		$row->setThrottledAttempts(0);
		$row->setCreatedAt($times[0]);

		return $row;
	}//end item()
}//end class
