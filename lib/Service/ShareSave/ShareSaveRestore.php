<?php

/**
 * Keepiq ShareSaveRestore
 *
 * @category Service
 * @package  OCA\Keepiq\Service\ShareSave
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

namespace OCA\Keepiq\Service\ShareSave;

use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretVersion;

/**
 * What a share-save restore of a version writes for its `totp` and `passkeys`, as SecretVersionService restores
 * the head: a field the version holds as null predates the field and the head keeps its value; `''` was empty then
 * and clears the head's; a value must be in the patch.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-a-restore-reaches-every-copy-in-the-same-transaction
 */
final class ShareSaveRestore {
	/**
	 * What counts as no `totp` or `passkeys` value, as FederatedValueFields::blob() reads one.
	 *
	 * @var array<int,mixed>
	 */
	private const NO_BLOB = [null, ''];

	/**
	 * The head's value stays: the version predates the field, or holds the head's own ciphertext unsent.
	 *
	 * @var string
	 */
	private const KEEP_HEAD = 'keep-head';

	/**
	 * The version held it empty and the head does too: nothing to clear, partners must match in null-ness.
	 *
	 * @var string
	 */
	private const KEEP_EMPTY = 'keep-empty';

	/**
	 * The version held it empty and the head holds a value: cleared everywhere.
	 *
	 * @var string
	 */
	private const CLEAR = 'clear';

	/**
	 * The version holds a value the patch must carry, and does.
	 *
	 * @var string
	 */
	private const RESTORE = 'restore';

	/**
	 * The patch and entries a restore of `$version` writes.
	 * A field the version predates, one it held empty that the head does not hold either, or one whose
	 * ciphertext is the head's own that the patch does not resend, changes nothing: it is left out of the
	 * patch and the copies, so the head and every copy keep theirs, and a partner share that carries it
	 * must match the head's in null-ness. One the version held empty that the head holds is cleared on the patch,
	 * every copy and every partner share, so a client need not send the clear. A patch that carries a value for an
	 * empty field, or none for a field the version holds, would leave the secret half restored and is refused.
	 *
	 * @param array<string,mixed> $patch The patch as sent
	 * @param SecretVersion $version The version restored
	 * @param ShareSaveEntries $entries The entries, staged ones included
	 * @param Secret $head The row restored, as read
	 *
	 * @return array{0:array<string,mixed>,1:ShareSaveEntries,2:array<string,?string>} The patch, the entries,
	 *   and the head's value of each field left out, which partner shares are held to
	 *
	 * @throws ShareSaveRefusal `invalid_body` naming the field the patch gets wrong
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-restore-reaches-every-copy-in-the-same-transaction
	 */
	public function split(array $patch, SecretVersion $version, ShareSaveEntries $entries, Secret $head): array {
		[$kept, $cleared] = $this->sortFields(
			patch: $patch,
			values: ['totp' => [$version->getTotp(), $head->getTotp()], 'passkeys' => [$version->getPasskeys(), $head->getPasskeys()]]
		);

		$apply = static fn (array $entry): array => array_merge(array_diff_key($entry, $kept), $cleared);
		$clearPartner = static fn (array $entry): array => $entry + array_fill_keys(array_keys($cleared), null);

		return [
			$apply($patch),
			new ShareSaveEntries(
				copies: array_map($apply, $entries->copies),
				skipped: $entries->skipped,
				federated: array_map($clearPartner, $entries->federated),
				suspend: $entries->suspend,
			),
			$kept,
		];
	}//end split()

	/**
	 * Sort the fields into the ones the restore leaves out, with the value the
	 * head keeps, and the ones it clears.
	 *
	 * @param array<string,mixed>                      $patch  The patch as sent
	 * @param array<string,array{0:?string,1:?string}> $values Per field, the version's value and the head's
	 *
	 * @return array{0:array<string,?string>,1:array<string,string>} The fields left out and the fields cleared
	 *
	 * @throws ShareSaveRefusal `invalid_body` naming the field the patch gets wrong
	 */
	private function sortFields(array $patch, array $values): array {
		[$kept, $cleared] = [[], []];
		foreach ($values as $field => [$value, $headValue]) {
			$holds   = $this->patchHolds(patch: $patch, field: $field);
			$outcome = $this->outcome(field: $field, state: ['value' => $value, 'head' => $headValue, 'patchHolds' => $holds]);
			if ($outcome === self::KEEP_HEAD) {
				$kept[$field] = $headValue;
			} else if ($outcome === self::KEEP_EMPTY) {
				$kept[$field] = null;
			} else if ($outcome === self::CLEAR) {
				$cleared[$field] = '';
			}
		}

		return [$kept, $cleared];
	}//end sortFields()

	/**
	 * Whether the patch carries a value for the field.
	 *
	 * @param array<string,mixed> $patch The patch as sent
	 * @param string              $field The field, `totp` or `passkeys`
	 *
	 * @return bool
	 */
	private function patchHolds(array $patch, string $field): bool {
		return in_array($patch[$field] ?? null, self::NO_BLOB, true) === false;
	}//end patchHolds()

	/**
	 * What a restore does with one field.
	 *
	 * @param string                                                  $field The field, `totp` or `passkeys`
	 * @param array{value: ?string, head: ?string, patchHolds: bool} $state The version's value, the head's value, and whether the patch carries one
	 *
	 * @return string One of the KEEP_HEAD, KEEP_EMPTY, CLEAR and RESTORE outcomes
	 *
	 * @throws ShareSaveRefusal `invalid_body` when the patch carries a value for an empty field, or none for a held one
	 */
	private function outcome(string $field, array $state): string {
		if (self::changesNothing(state: $state) === true) {
			return self::KEEP_HEAD;
		}

		$clears = $state['value'] === '';
		self::assertCarried(field: $field, mismatch: $state['patchHolds'] === $clears);
		if ($clears === false) {
			return self::RESTORE;
		}

		if (in_array($state['head'], self::NO_BLOB, true) === true) {
			return self::KEEP_EMPTY;
		}

		return self::CLEAR;
	}//end outcome()

	/**
	 * Whether a restore leaves a field as it is: the version predates the field, or holds the
	 * head's own ciphertext that the client did not resend.
	 *
	 * @param array{value: ?string, head: ?string, patchHolds: bool} $state See outcome()
	 *
	 * @return boolean
	 */
	private static function changesNothing(array $state): bool {
		return $state['value'] === null || ($state['value'] === $state['head'] && $state['patchHolds'] === false);
	}//end changesNothing()

	/**
	 * Refuse a patch that does not carry a field the way the version holds it.
	 *
	 * @param string  $field    The field
	 * @param boolean $mismatch Whether the patch carries a value for an empty field, or none for a held one
	 *
	 * @return void
	 *
	 * @throws ShareSaveRefusal `invalid_body` on a mismatch
	 */
	private static function assertCarried(string $field, bool $mismatch): void {
		if ($mismatch === true) {
			throw new ShareSaveRefusal(
				error: 'invalid_body',
				message: 'Invalid patch: a restore of this version must carry '.$field.' as the version holds it',
				details: ['field' => $field]
			);
		}
	}//end assertCarried()
}//end class
