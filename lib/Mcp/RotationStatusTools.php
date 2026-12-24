<?php

/**
 * Keepiq MCP: rotation status
 *
 * @category Mcp
 * @package  OCA\Keepiq\Mcp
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

namespace OCA\Keepiq\Mcp;

use OCA\Keepiq\Db\RotationFlag;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Kernel\Contracts\RotationFlagServiceInterface;
use OCA\OpenRegister\Mcp\Attribute\McpTool;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * keepiq.rotationStatus: the caller's open rotation flags and counts. It
 * changes no flag: rotating stays a client-side re-encryption plus a human
 * "mark rotated" in the app.
 *
 * @spec openspec/specs/mcp-metadata-surface/spec.md#requirement-rotation-status-tool
 */
class RotationStatusTools {

	/**
	 * Constructor.
	 *
	 * @param RotationFlagServiceInterface $flags The rotation flags
	 * @param SecretMapper $secretMapper For the entry names
	 * @param McpToolContext $context The principal and the audit
	 * @param MetadataAllowList $allowList The keys a result may carry
	 *
	 * @return void
	 */
	public function __construct(
		private RotationFlagServiceInterface $flags,
		private SecretMapper $secretMapper,
		private McpToolContext $context,
		private MetadataAllowList $allowList = new MetadataAllowList(),
	) {
	}//end __construct()

	#[McpTool(
		name: 'rotationStatus',
		description: 'List the open rotation flags in your Keepiq vault with entry name, reason and dates, and '
			. 'count how many are open, overdue by policy and from a compromised key. Changes nothing.',
		readOnlyHint: true,
		destructiveHint: false,
		idempotentHint: true,
		scope: 'read',
		subject: 'rotation_flag',
		action: 'list',
		reach: 'user'
	)]
	/**
	 * The caller's open flags and their counts.
	 *
	 * @return array{flags: list<array<string,scalar|null>>, counts: array{open: int, overdue: int, compromised: int}}
	 *
	 * @spec openspec/specs/mcp-metadata-surface/spec.md#requirement-rotation-status-tool
	 */
	public function rotationStatus(): array {
		$userId = $this->context->userId();
		$flags  = array_values(
			array_filter(
				$this->flags->openFlags(userId: $userId),
				static fn (mixed $flag): bool => $flag instanceof RotationFlag
			)
		);
		$rows   = array_map(fn (RotationFlag $flag): array => $this->flagRow(flag: $flag), $flags);

		$this->context->audit(userId: $userId, tool: 'rotationStatus', resultCount: count($rows));
		return ['flags' => $rows, 'counts' => $this->countsOf(flags: $flags)];
	}//end rotationStatus()

	/**
	 * The open, overdue and compromised counts of the flags.
	 *
	 * @param list<RotationFlag> $flags The open flags
	 *
	 * @return array{open: int, overdue: int, compromised: int}
	 *
	 * @spec openspec/specs/mcp-metadata-surface/spec.md#requirement-rotation-status-tool
	 */
	private function countsOf(array $flags): array {
		$reasons = array_map(static fn (RotationFlag $flag): ?string => $flag->getReason(), $flags);

		return [
			'open' => count($flags),
			'overdue' => count(array_keys($reasons, 'policy_expiry', true)),
			'compromised' => count(array_keys($reasons, 'suite_compromise', true)),
		];
	}//end countsOf()

	/**
	 * One flag as the allow-listed row the tool returns.
	 *
	 * @param RotationFlag $flag The open flag
	 *
	 * @return array<string,scalar|null>
	 *
	 * @spec openspec/specs/mcp-metadata-surface/spec.md#requirement-rotation-status-tool
	 */
	private function flagRow(RotationFlag $flag): array {
		return $this->allowList->project(
			row: [
				'id' => $flag->getSecretId(),
				'name' => $this->nameOf(secretId: $flag->getSecretId()),
				'reason' => $flag->getReason(),
				'status' => $flag->getStatus(),
				'flaggedAt' => $flag->getFlaggedAt()?->format('c'),
				'keyUpdatedAtAtFlag' => $flag->getKeyUpdatedAtAtFlag()?->format('c'),
			],
			type: 'rotationFlag'
		);
	}//end flagRow()

	/**
	 * The entry name of a flagged secret, null when it is gone.
	 *
	 * @param string $secretId The secret
	 *
	 * @return string|null
	 */
	private function nameOf(string $secretId): ?string {
		try {
			return $this->secretMapper->findById($secretId)->getName();
		} catch (DoesNotExistException) {
			return null;
		}
	}//end nameOf()
}//end class
