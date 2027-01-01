<?php

/**
 * Keepiq Credential Fields
 *
 * The rules for the three credentials a secret can hold, `key`, `totp` and `passkeys` (keepiq#1325): when they last
 * changed, when a write answers the possibly-compromised warning, and whether a copy mirrors its source's `totp` and
 * `passkeys`.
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
use OCA\Keepiq\Db\Secret;

/**
 * Change times, the compromise rule and copy mirroring for a secret's credentials.
 *
 * @spec openspec/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
 */
class CredentialFields {
	/**
	 * The rotation-flag reasons a TOTP or passkeys change answers: the values were exposed with the password.
	 * Every other reason (`user_flagged`, `policy_expiry`, `lease_*`) asks for a new password.
	 *
	 * @var string[]
	 */
	public const COMPROMISE_REASONS = ['suite_compromise'];

	/**
	 * The three credentials a secret can hold.
	 *
	 * @var string[]
	 */
	public const CREDENTIALS = ['key', 'totp', 'passkeys'];

	/**
	 * The change time a rotation flag with this reason is snapshotted at: the latest credential change for a
	 * compromise, `keyUpdatedAt` alone otherwise.
	 *
	 * @param Secret $secret The row
	 * @param string $reason The flag's reason
	 *
	 * @return DateTime|null
	 *
	 * @spec openspec/specs/rotation-expiry-policies/spec.md
	 */
	public function rotationProofAt(Secret $secret, string $reason): ?DateTime {
		if (in_array($reason, self::COMPROMISE_REASONS, true) === true) {
			return $this->lastChangedAt(secret: $secret);
		}

		return $secret->getKeyUpdatedAt();
	}//end rotationProofAt()

	/**
	 * Whether the secret now proves the rotation a flag with this reason asks for. `keyUpdatedAt` must have advanced
	 * past `$frozen` for every reason but a compromise; a compromise exposed all three credentials, so each one the
	 * secret still holds must have changed after `$frozen`, as the possibly-compromised warning requires.
	 *
	 * @param Secret $secret The row
	 * @param string $reason The flag's reason
	 * @param DateTime|null $frozen The snapshot taken when the flag was raised
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/rotation-expiry-policies/spec.md
	 */
	public function provesRotation(Secret $secret, string $reason, ?DateTime $frozen): bool {
		if (in_array($reason, self::COMPROMISE_REASONS, true) === false) {
			$keyAt = $secret->getKeyUpdatedAt();

			return $keyAt !== null && ($frozen === null || $keyAt > $frozen);
		}

		return $this->allCredentialsChangedSince(secret: $secret, frozen: $frozen);
	}//end provesRotation()

	/**
	 * Whether every credential the secret still holds changed after `$frozen`.
	 *
	 * @param Secret $secret The row
	 * @param DateTime|null $frozen The snapshot taken when the flag was raised
	 *
	 * @return bool
	 */
	private function allCredentialsChangedSince(Secret $secret, ?DateTime $frozen): bool {
		$credentials = [
			[$secret->getKey(), $secret->getKeyUpdatedAt()],
			[$secret->getTotp(), $secret->getTotpUpdatedAt()],
			[$secret->getPasskeys(), $secret->getPasskeysUpdatedAt()],
		];
		foreach ($credentials as [$value, $changedAt]) {
			if ((string)$value !== '' && $this->changedSince(changedAt: $changedAt, frozen: $frozen) === false) {
				return false;
			}
		}

		return true;
	}//end allCredentialsChangedSince()

	/**
	 * Whether a credential changed after the freeze: it has a change time,
	 * and that time is later than the freeze when there is one.
	 *
	 * @param DateTime|null $changedAt When the credential last changed
	 * @param DateTime|null $frozen    When the secret was frozen, if ever
	 *
	 * @return bool
	 */
	private function changedSince(?DateTime $changedAt, ?DateTime $frozen): bool {
		if ($changedAt === null) {
			return false;
		}

		return $frozen === null || $changedAt > $frozen;
	}//end changedSince()

	/**
	 * When a credential of the row last changed: the latest of `keyUpdatedAt`, `totpUpdatedAt` and `passkeysUpdatedAt`.
	 *
	 * @param Secret $secret The row
	 *
	 * @return DateTime|null
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
	 */
	public function lastChangedAt(Secret $secret): ?DateTime {
		$changes = array_filter(
			array: [$secret->getKeyUpdatedAt(), $secret->getTotpUpdatedAt(), $secret->getPasskeysUpdatedAt()],
			callback: static fn (?DateTime $changedAt): bool => $changedAt !== null
		);
		if ($changes === []) {
			return null;
		}

		return max($changes);
	}//end lastChangedAt()

	/**
	 * Stamp `totpUpdatedAt` or `passkeysUpdatedAt` for each of the two fields whose ciphertext differs from `$before`.
	 *
	 * @param Secret $after The row as it will be written
	 * @param Secret $before The row as loaded
	 * @param DateTime $now The time of the write
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
	 */
	public function stampChanges(Secret $after, Secret $before, DateTime $now): void {
		$changed = array_diff(['totp', 'passkeys'], $this->unchanged(after: $after, before: $before));
		if (in_array('totp', $changed, true) === true) {
			$after->setTotpUpdatedAt(clone $now);
		}

		if (in_array('passkeys', $changed, true) === true) {
			$after->setPasskeysUpdatedAt(clone $now);
		}
	}//end stampChanges()

	/**
	 * Stamp a restore. The version's ciphertext is old, and the row cannot tell whether it predates a compromise, so
	 * on a flagged row each credential the restore changes has no change time and reads as exposed until it is
	 * replaced; neither the head's time nor the time of the restore is true of it. A `totp` or `passkeys` change time
	 * is read by that rule alone, so it is cleared on any row; the key's age also feeds expiry, health and
	 * compliance, so on a row that is not flagged a changed key gets the time of the restore. A row counts as flagged
	 * while its possibly-compromised warning is set or its `suite_compromise` rotation flag is open: the flag outlives
	 * the warning, and a restored key with the time of the restore would prove it.
	 *
	 * @param Secret $after The row as it will be written
	 * @param Secret $before The row as loaded
	 * @param DateTime $now The time of the write
	 * @param bool $compromiseFlagOpen Whether the row has an open `suite_compromise` rotation flag
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) $compromiseFlagOpen is state of the row, read from its rotation
	 *   flag, as `possiblyCompromisedAt` is read from the row itself; together they say whether the row is flagged.
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
	 */
	public function stampRestore(Secret $after, Secret $before, DateTime $now, bool $compromiseFlagOpen = false): void {
		// The key's age stays a password age for a row that is not flagged, as an edit's is; only a flagged row
		// needs the restored key to read as exposed.
		if ((string)$after->getKey() !== (string)$before->getKey()) {
			$keyChangedAt = clone $now;
			if ($before->getPossiblyCompromisedAt() !== null || $compromiseFlagOpen === true) {
				$keyChangedAt = null;
			}

			$after->setKeyUpdatedAt($keyChangedAt);
		}

		$this->clearChangedTimes(
			after: $after,
			changed: array_diff(['totp', 'passkeys'], $this->unchanged(after: $after, before: $before))
		);
	}//end stampRestore()

	/**
	 * Clear the change time of each of `totp` and `passkeys` that a restore changed.
	 *
	 * @param Secret   $after   The row as it will be written
	 * @param string[] $changed The fields the restore changed
	 *
	 * @return void
	 */
	private function clearChangedTimes(Secret $after, array $changed): void {
		if (in_array('totp', $changed, true) === true) {
			$after->setTotpUpdatedAt(null);
		}

		if (in_array('passkeys', $changed, true) === true) {
			$after->setPasskeysUpdatedAt(null);
		}
	}//end clearChangedTimes()

	/**
	 * Which of `totp` and `passkeys` a write leaves as they were.
	 *
	 * @param Secret $after The row as it will be written
	 * @param Secret $before The row as loaded
	 *
	 * @return string[]
	 *
	 * @spec openspec/specs/secret-audit-trail/spec.md#requirement-no-secret-material-in-audit-entries
	 */
	public function unchanged(Secret $after, Secret $before): array {
		$same = [];
		$pairs = [
			'totp' => [$after->getTotp(), $before->getTotp()],
			'passkeys' => [$after->getPasskeys(), $before->getPasskeys()],
		];
		foreach ($pairs as $field => [$now, $was]) {
			if ((string)$now === (string)$was) {
				$same[] = $field;
			}
		}

		return $same;
	}//end unchanged()

	/**
	 * Whether a write from `$before` to `$after` answers the possibly-compromised warning `$before` carries. It must
	 * change a credential, and leave none of the three exposed: each is empty, changed in this write, or changed
	 * after the warning was raised.
	 *
	 * @param Secret $after The row as it will be written
	 * @param Secret $before The row as loaded
	 * @param string[] $restored Fields written back from a version: old values: a change of one replaces nothing and leaves it exposed
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
	 */
	public function answersCompromiseWarning(Secret $after, Secret $before, array $restored = []): bool {
		$flaggedAt = $before->getPossiblyCompromisedAt();
		if ($flaggedAt === null) {
			return false;
		}

		$credentials = [
			'key' => [$after->getKey(), $before->getKey(), $after->getKeyUpdatedAt()],
			'totp' => [$after->getTotp(), $before->getTotp(), $after->getTotpUpdatedAt()],
			'passkeys' => [$after->getPasskeys(), $before->getPasskeys(), $after->getPasskeysUpdatedAt()],
		];
		$replaced = false;
		foreach ($credentials as $field => $credential) {
			if ($this->isReplaced(credential: $credential, restored: in_array($field, $restored, true)) === true) {
				$replaced = true;
				continue;
			}

			if ($this->isStillExposed(credential: $credential, flaggedAt: $flaggedAt) === true) {
				return false;
			}
		}

		return $replaced;
	}//end answersCompromiseWarning()

	/**
	 * Whether a credential holds a new value that was not restored from a version.
	 *
	 * @param array{0: mixed, 1: mixed, 2: DateTime|null} $credential The value as it will be written, as loaded, and when it last changed
	 * @param bool                                        $restored   Whether the field was written back from a version
	 *
	 * @return bool
	 */
	private function isReplaced(array $credential, bool $restored): bool {
		[$value, $previous] = $credential;
		return (string)$value !== (string)$previous && $restored === false;
	}//end isReplaced()

	/**
	 * Whether a credential that is set was not changed after the warning was raised.
	 *
	 * @param array{0: mixed, 1: mixed, 2: DateTime|null} $credential The value as it will be written, as loaded, and when it last changed
	 * @param DateTime                                    $flaggedAt  When the warning was raised
	 *
	 * @return bool
	 */
	private function isStillExposed(array $credential, DateTime $flaggedAt): bool {
		[$value, , $changedAt] = $credential;
		return (string)$value !== '' && ($changedAt === null || $changedAt <= $flaggedAt);
	}//end isStillExposed()

	/**
	 * The `totp` and `passkeys` a copy does not mirror: one the source holds that the copy lacks, or one the copy
	 * carries that the source does not hold.
	 *
	 * @param Secret $source The source
	 * @param array<string,mixed> $copy The copy's ciphertext by API name; an absent field is none
	 *
	 * @return string[] The API names that differ
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
	 */
	public function notMirrored(Secret $source, array $copy): array {
		$blobs = new FederatedValueFields();
		$differ = [];
		foreach (['totp' => $source->getTotp(), 'passkeys' => $source->getPasskeys()] as $field => $held) {
			if (($blobs->blob(value: $held) === null) !== ($blobs->blob(value: $copy[$field] ?? null) === null)) {
				$differ[] = $field;
			}
		}

		return $differ;
	}//end notMirrored()
}//end class
