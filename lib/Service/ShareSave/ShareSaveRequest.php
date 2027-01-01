<?php

/**
 * Keepiq ShareSaveRequest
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

use DateTime;
use Exception;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretVersion;
use OCA\Keepiq\Service\SecretService;

/**
 * The body of `PUT /secrets/{id}/share-save`, parsed without touching the
 * database. Every shape error is a 400 with its own `error` code.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
 */
final class ShareSaveRequest {
	/**
	 * Most entries in copies plus skipped, and in federated plus suspend, per call.
	 *
	 * @var int
	 */
	public const MAX_ENTRIES = 100;

	/**
	 * What counts as no `totp` or `passkeys` value, as FederatedValueFields::blob() reads one.
	 *
	 * @var list<string|null>
	 */
	private const NO_BLOB = [null, ''];

	/**
	 * Per value field, what counts as no value; a field not named here is empty only when null.
	 *
	 * @var array<string,list<string|null>>
	 */
	private const NONE = ['totp' => self::NO_BLOB, 'passkeys' => self::NO_BLOB];

	/**
	 * The `{id}` row's version the edit was made from.
	 *
	 * @var DateTime
	 */
	public readonly DateTime $baseUpdatedAt;

	/**
	 * The source's version, on the copy-editor path.
	 *
	 * @var DateTime|null
	 */
	public readonly ?DateTime $sourceBaseUpdatedAt;

	/**
	 * The sparse patch of the `{id}` row; null on a chunk.
	 *
	 * @var array<string,mixed>|null
	 */
	public readonly ?array $patch;

	/**
	 * The four lists.
	 *
	 * @var ShareSaveEntries
	 */
	public readonly ShareSaveEntries $entries;

	/**
	 * The stage to add to or finish.
	 *
	 * @var string|null
	 */
	public readonly ?string $stageId;

	/**
	 * Whether this call finishes the stage; null without a stage.
	 *
	 * @var bool|null
	 */
	public readonly ?bool $final;

	/**
	 * The version a restore comes from; null for an ordinary save.
	 *
	 * @var string|null
	 */
	public readonly ?string $restoredFrom;

	/**
	 * The entry parser.
	 *
	 * @var ShareSaveEntryParser
	 */
	private ShareSaveEntryParser $parser;

	/**
	 * Parse a request body.
	 *
	 * @param array<array-key,mixed> $params The request parameters
	 *
	 * @return void
	 *
	 * @throws ShareSaveRefusal A 400 naming what is wrong
	 */
	public function __construct(array $params) {
		$this->parser = new ShareSaveEntryParser();
		$base = $this->requiredBase(params: $params);
		$stage = $this->parseStage(stage: $params['stage'] ?? null);
		$this->stageId = $stage[0];
		$this->final = $stage[1];

		$this->patch = $this->appliedPatch(params: $params);
		$this->restoredFrom = $this->parseRestoredFrom(restoredFrom: $params['restoredFrom'] ?? null);
		$this->entries = $this->parser->entries(params: $params);
		$this->assertEntryCounts();

		$this->baseUpdatedAt = $this->parseDate(value: $base);
		$this->sourceBaseUpdatedAt = $this->parseOptionalDate(value: $params['sourceBaseUpdatedAt'] ?? null);
		$this->assertConsistent(entries: $this->entries);
	}//end __construct()

	/**
	 * The base timestamp the save was read at, refusing a body without one.
	 *
	 * @param array<array-key,mixed> $params The request parameters
	 *
	 * @return mixed
	 *
	 * @throws ShareSaveRefusal `base_required`
	 */
	private function requiredBase(array $params): mixed {
		$base = $params['baseUpdatedAt'] ?? null;
		if ($base === null || $base === '') {
			throw new ShareSaveRefusal(error: 'base_required', message: 'baseUpdatedAt is required');
		}

		return $base;
	}//end requiredBase()

	/**
	 * The patch this call applies. A chunk's patch is checked if sent, but only the final call's is applied.
	 *
	 * @param array<array-key,mixed> $params The request parameters
	 *
	 * @return array<string,mixed>|null
	 *
	 * @throws ShareSaveRefusal When the patch is malformed
	 */
	private function appliedPatch(array $params): ?array {
		$patch = $this->parsePatch(patch: $params['patch'] ?? null, required: $this->isChunk() === false);
		if ($this->isChunk() === true) {
			return null;
		}

		return $patch;
	}//end appliedPatch()

	/**
	 * Whether this call only adds to a stage.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-large-share-save-is-staged-in-chunks
	 */
	public function isChunk(): bool {
		return $this->final === false;
	}//end isChunk()

	/**
	 * Refuse entries that name a row twice or, next to a patch, carry other
	 * value fields than the patch: a copy that kept a cleared field would
	 * show the recipient another value than the editor saved.
	 * A partner share carries the whole value; whether it must mirror the patch's `totp` and `passkeys`
	 * depends on its partner, so FederatedValueFields checks that when the share is written.
	 *
	 * @param ShareSaveEntries $entries The entries, staged ones included
	 *
	 * @return void
	 *
	 * @throws ShareSaveRefusal `copy_fields_mismatch` or `duplicate_entry`
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-share-save-names-every-copy-or-is-refused
	 */
	public function assertConsistent(ShareSaveEntries $entries): void {
		if ($this->patch !== null) {
			$fields = array_values(array_intersect(Secret::VALUE_FIELDS, array_keys($this->patch)));
			foreach ($entries->copies as $copy) {
				if ($this->copyMatchesPatch(copy: $copy, fields: $fields) === false) {
					throw new ShareSaveRefusal(
						error: 'copy_fields_mismatch',
						message: 'Copy '.$copy['secretId'].' does not carry the fields the patch carries'
					);
				}
			}
		}

		$entries->assertNoDuplicates();
	}//end assertConsistent()

	/**
	 * The patch and entries a restore of `$version` writes, by the rules of ShareSaveRestore::split().
	 *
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
	public function restoring(SecretVersion $version, ShareSaveEntries $entries, Secret $head): array {
		return (new ShareSaveRestore())->split(patch: (array)$this->patch, version: $version, entries: $entries, head: $head);
	}//end restoring()

	/**
	 * Refuse a call with more than MAX_ENTRIES per list pair, or a chunk
	 * with none: an empty chunk only grows the stage table.
	 *
	 * @return void
	 *
	 * @throws ShareSaveRefusal `too_many_entries` or `empty_chunk`
	 */
	private function assertEntryCounts(): void {
		if ($this->entries->copyCount() > self::MAX_ENTRIES || $this->entries->federatedCount() > self::MAX_ENTRIES) {
			throw new ShareSaveRefusal(
				error: 'too_many_entries',
				message: 'At most '.self::MAX_ENTRIES.' copies and '.self::MAX_ENTRIES.' partner shares per call'
			);
		}

		if ($this->isChunk() === true && $this->entries->copyCount() + $this->entries->federatedCount() === 0) {
			throw new ShareSaveRefusal(error: 'empty_chunk', message: 'A chunk must carry at least one entry');
		}
	}//end assertEntryCounts()

	/**
	 * The version a restore comes from. Only a call that saves may restore,
	 * and it carries `key`, `login` and `additionalFields`; restoring() settles `totp` and `passkeys`.
	 *
	 * @param mixed $restoredFrom The `restoredFrom` parameter
	 *
	 * @return string|null
	 *
	 * @throws ShareSaveRefusal `invalid_body`
	 */
	private function parseRestoredFrom(mixed $restoredFrom): ?string {
		if ($restoredFrom === null) {
			return null;
		}

		if ($this->restorable(restoredFrom: $restoredFrom) === false) {
			throw $this->parser->invalidBody(what: 'restoredFrom');
		}

		if (array_diff(Secret::LEGACY_VALUE_FIELDS, array_keys((array)$this->patch)) !== []) {
			throw $this->parser->invalidBody(what: 'patch: a restore carries key, login and additionalFields');
		}

		return $restoredFrom;
	}//end parseRestoredFrom()

	/**
	 * Whether the `restoredFrom` value names a version and the call carries a patch.
	 *
	 * @param mixed $restoredFrom The `restoredFrom` parameter
	 *
	 * @return bool
	 */
	private function restorable(mixed $restoredFrom): bool {
		return is_string($restoredFrom) === true && $restoredFrom !== '' && $this->patch !== null;
	}//end restorable()

	/**
	 * Whether a copy carries exactly the patch's value fields, null where the
	 * patch clears one.
	 *
	 * @param array<string,mixed> $copy The copy entry
	 * @param string[] $fields The patch's value fields
	 *
	 * @return bool
	 */
	private function copyMatchesPatch(array $copy, array $fields): bool {
		$copyFields = array_values(array_intersect(Secret::VALUE_FIELDS, array_keys($copy)));
		if ($copyFields !== $fields) {
			return false;
		}

		foreach ($fields as $field) {
			$none = (self::NONE[$field] ?? [null]);
			if (in_array($copy[$field], $none, true) !== in_array($this->patch[$field], $none, true)) {
				return false;
			}
		}

		return true;
	}//end copyMatchesPatch()

	/**
	 * The stage id and whether the call is final; both null without a stage.
	 *
	 * @param mixed $stage The `stage` parameter
	 *
	 * @return array{0:string|null,1:bool|null}
	 *
	 * @throws ShareSaveRefusal `invalid_body`
	 */
	private function parseStage(mixed $stage): array {
		if ($stage === null) {
			return [null, null];
		}

		$entry = $this->parser->entry(entry: $stage, required: ['final'], optional: ['id']);
		$stageId = $entry['id'] ?? null;
		if (is_bool($entry['final']) === false || $this->isStageIdOrAbsent(stageId: $stageId) === false) {
			throw $this->parser->invalidBody(what: 'stage');
		}

		return [$stageId, $entry['final']];
	}//end parseStage()

	/**
	 * Whether a stage id is absent or a lower-case uuid string.
	 *
	 * @param mixed $stageId The stage's `id`
	 *
	 * @return bool
	 */
	private function isStageIdOrAbsent(mixed $stageId): bool {
		$uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
		return $stageId === null || (is_string($stageId) === true && preg_match($uuid, $stageId) === 1);
	}//end isStageIdOrAbsent()

	/**
	 * The patch: the fields `PUT /secrets/{id}` takes, with at least one value field.
	 *
	 * @param mixed $patch The `patch` parameter
	 * @param bool $required Whether the call must carry one
	 *
	 * @return array<string,mixed>|null
	 *
	 * @throws ShareSaveRefusal `invalid_body`, `no_value_change` or `invalid_key`
	 */
	private function parsePatch(mixed $patch, bool $required): ?array {
		if ($patch === null && $required === false) {
			return null;
		}

		$patch = $this->parser->entry(
			entry: $patch ?? [],
			required: [],
			optional: [...SecretService::UPDATABLE_FIELDS, 'mergedPending']
		);
		$this->assertPatchValues(patch: $patch);

		if (array_intersect(Secret::VALUE_FIELDS, array_keys($patch)) === []) {
			throw new ShareSaveRefusal(error: 'no_value_change', message: 'The patch changes no encrypted field');
		}

		$this->parser->assertKeyNotEmpty(entry: $patch);
		return $patch;
	}//end parsePatch()

	/**
	 * Every patch value must have the type its field takes.
	 *
	 * @param array<string,mixed> $patch The patch fields
	 *
	 * @return void
	 *
	 * @throws ShareSaveRefusal `invalid_body` naming the first field with a wrong type
	 */
	private function assertPatchValues(array $patch): void {
		foreach ($patch as $field => $value) {
			if ($this->validPatchValue(field: (string)$field, value: $value) === false) {
				throw $this->parser->invalidBody(what: 'patch.'.$field);
			}
		}
	}//end assertPatchValues()

	/**
	 * Whether one patch value has the type its field takes.
	 *
	 * @param string $field The patch field
	 * @param mixed  $value Its value
	 *
	 * @return bool
	 */
	private function validPatchValue(string $field, mixed $value): bool {
		return match ($field) {
			'key' => is_string($value),
			'mergedPending' => is_int($value) && $value >= 0,
			default => $value === null || is_string($value),
		};
	}//end validPatchValue()

	/**
	 * A date parameter, or null when absent.
	 *
	 * @param mixed $value The parameter
	 *
	 * @return DateTime|null
	 *
	 * @throws ShareSaveRefusal `invalid_body`
	 */
	private function parseOptionalDate(mixed $value): ?DateTime {
		if ($value === null || $value === '') {
			return null;
		}

		return $this->parseDate(value: $value);
	}//end parseOptionalDate()

	/**
	 * A date parameter.
	 *
	 * @param mixed $value The parameter
	 *
	 * @return DateTime
	 *
	 * @throws ShareSaveRefusal `invalid_body`
	 */
	private function parseDate(mixed $value): DateTime {
		if (is_string($value) === false) {
			throw $this->parser->invalidBody(what: 'a date');
		}

		try {
			return new DateTime($value);
		} catch (Exception) {
			throw $this->parser->invalidBody(what: 'a date');
		}
	}//end parseDate()
}//end class
