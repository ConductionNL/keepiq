<?php

/**
 * Keepiq MCP: expiry report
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

use DateTime;
use DateTimeInterface;
use InvalidArgumentException;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretListFilter;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Kernel\Contracts\CertificateLifecycleServiceInterface;
use OCA\OpenRegister\Mcp\Attribute\McpTool;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * keepiq.expiryReport: the caller's certificates and secrets that expire
 * within a window, and those already expired.
 *
 * @spec openspec/specs/mcp-metadata-surface/spec.md#requirement-expiry-report-tool
 */
class ExpiryReportTools {

	/**
	 * Constructor.
	 *
	 * @param CertificateLifecycleServiceInterface $certificates The certificate inventory
	 * @param SecretMapper $secretMapper The caller's secrets (expiry dates)
	 * @param ITimeFactory $time The clock
	 * @param McpToolContext $context The principal and the audit
	 * @param MetadataAllowList $allowList The keys a result may carry
	 *
	 * @return void
	 */
	public function __construct(
		private CertificateLifecycleServiceInterface $certificates,
		private SecretMapper $secretMapper,
		private ITimeFactory $time,
		private McpToolContext $context,
		private MetadataAllowList $allowList = new MetadataAllowList(),
	) {
	}//end __construct()

	#[McpTool(
		name: 'expiryReport',
		description: 'List your Keepiq certificates and secrets that expire within the given number of days '
			. '(default 30, at most 365), and those already expired, with subject, issuer, serial, expiry '
			. 'date and days remaining. Never returns a certificate body, key or secret value.',
		readOnlyHint: true,
		destructiveHint: false,
		idempotentHint: true,
		scope: 'read',
		subject: 'entry',
		action: 'list',
		reach: 'user'
	)]
	/**
	 * Report what expires within withinDays, plus what already expired.
	 *
	 * @param int $withinDays The window in days, 0 to 365
	 *
	 * @return array{withinDays: int, certificates: list<array<string,scalar|null>>, secrets: list<array<string,scalar|null>>}
	 *
	 * @throws InvalidArgumentException On a window outside 0..365
	 *
	 * @spec openspec/specs/mcp-metadata-surface/spec.md#requirement-expiry-report-tool
	 */
	public function expiryReport(int $withinDays = 30): array {
		if ($withinDays < 0 || $withinDays > 365) {
			throw new InvalidArgumentException('withinDays must be between 0 and 365');
		}

		$userId = $this->context->userId();
		$now = $this->time->getDateTime();
		$until = (clone $now)->modify('+' . $withinDays . ' days');

		[$certificates, $certificateIds] = $this->expiringCertificates(userId: $userId, now: $now, until: $until);

		$secrets = $this->expiringSecrets(userId: $userId, now: $now, until: $until, skip: $certificateIds);

		$this->context->audit(userId: $userId, tool: 'expiryReport', resultCount: (count($certificates) + count($secrets)));
		return ['withinDays' => $withinDays, 'certificates' => $certificates, 'secrets' => $secrets];
	}//end expiryReport()

	/**
	 * The user's live secrets that lapse by $until, leaving out the ids in
	 * $skip (stored certificates, already in the certificate list).
	 *
	 * @param string $userId The principal
	 * @param DateTime $now Now
	 * @param DateTime $until The end of the window
	 * @param array<string,true> $skip Ids to leave out
	 *
	 * @return list<array<string,scalar|null>>
	 *
	 * @spec openspec/specs/mcp-metadata-surface/spec.md#requirement-expiry-report-tool
	 */
	private function expiringSecrets(string $userId, DateTime $now, DateTime $until, array $skip): array {
		[$secrets, $filter] = [[], new SecretListFilter(ownerType: 'user', ownerId: $userId, state: SecretMapper::STATE_LIVE)];
		foreach ($this->secretMapper->findByOwner(filter: $filter) as $secret) {
			$when = $secret->getExpiresAt();
			if ($when === null || $when > $until || isset($skip[$secret->getId()]) === true) {
				continue;
			}

			$secrets[] = $this->secretRow(secret: $secret, window: $this->window(when: $when, now: $now));
		}

		return $secrets;
	}//end expiringSecrets()

	/**
	 * One expiring secret as the allow-listed row the report returns.
	 *
	 * @param Secret                                               $secret The secret
	 * @param array{at: string, daysRemaining: int, expired: bool} $window Its expiry, from window()
	 *
	 * @return array<string,scalar|null>
	 *
	 * @spec openspec/specs/mcp-metadata-surface/spec.md#requirement-expiry-report-tool
	 */
	private function secretRow(Secret $secret, array $window): array {
		return $this->allowList->project(
			row: [
				'id' => $secret->getId(),
				'name' => $secret->getName(),
				'expiresAt' => $window['at'],
				'daysRemaining' => $window['daysRemaining'],
				'expired' => $window['expired'],
			],
			type: 'expiringSecret'
		);
	}//end secretRow()

	/**
	 * The user's stored certificates that lapse by $until, and the ids of
	 * every stored certificate (so the secret list does not repeat them).
	 *
	 * @param string $userId The principal
	 * @param DateTime $now Now
	 * @param DateTime $until The end of the window
	 *
	 * @return array{0: list<array<string,scalar|null>>, 1: array<string,true>}
	 *
	 * @spec openspec/specs/mcp-metadata-surface/spec.md#requirement-expiry-report-tool
	 */
	private function expiringCertificates(string $userId, DateTime $now, DateTime $until): array {
		$certificates   = [];
		$certificateIds = [];
		foreach ($this->certificates->inventory(userId: $userId, isAdmin: false)['stored'] as $row) {
			$certificateIds[(string)$row['id']] = true;
			$when = $this->lapsesBy(row: $row, until: $until);
			if ($when !== null) {
				$certificates[] = $this->certificateRow(row: $row, window: $this->window(when: $when, now: $now));
			}
		}

		return [$certificates, $certificateIds];
	}//end expiringCertificates()

	/**
	 * When a stored certificate's validity ends, or null when it is unknown or lies after the window.
	 *
	 * @param array<string,mixed> $row   The inventory row
	 * @param DateTime            $until The end of the window
	 *
	 * @return DateTime|null
	 */
	private function lapsesBy(array $row, DateTime $until): ?DateTime {
		$metadata = ($row['metadata'] ?? []);
		$when     = $this->parse(value: (($metadata['notAfter'] ?? null) ?? ($row['expiresAt'] ?? null)));
		if ($when === null || $when > $until) {
			return null;
		}

		return $when;
	}//end lapsesBy()

	/**
	 * One stored certificate as the allow-listed row the report returns.
	 *
	 * @param array<string,mixed>                                  $row    The inventory row
	 * @param array{at: string, daysRemaining: int, expired: bool} $window Its end of validity, from window()
	 *
	 * @return array<string,scalar|null>
	 *
	 * @spec openspec/specs/mcp-metadata-surface/spec.md#requirement-expiry-report-tool
	 */
	private function certificateRow(array $row, array $window): array {
		return $this->allowList->project(
			row: [
				'id' => $row['id'],
				'name' => $row['name'],
				...$this->certificateIdentity(row: $row),
				'notAfter' => $window['at'],
				'daysRemaining' => $window['daysRemaining'],
				'expired' => $window['expired'],
			],
			type: 'certificate'
		);
	}//end certificateRow()

	/**
	 * The subject, issuer, serial and fingerprint of a stored certificate,
	 * null for each one its metadata does not carry.
	 *
	 * @param array<string,mixed> $row The inventory row
	 *
	 * @return array<string,mixed>
	 */
	private function certificateIdentity(array $row): array {
		return array_merge(
			['subject' => null, 'issuer' => null, 'serial' => null, 'fingerprintSha256' => null],
			array_intersect_key(($row['metadata'] ?? []), ['subject' => 1, 'issuer' => 1, 'serial' => 1, 'fingerprintSha256' => 1])
		);
	}//end certificateIdentity()

	/**
	 * Parse an ISO 8601 value.
	 *
	 * @param mixed $value The value
	 *
	 * @return DateTime|null
	 */
	private function parse(mixed $value): ?DateTime {
		if (is_string($value) === false || $value === '') {
			return null;
		}

		$parsed = date_create_from_format(DateTimeInterface::ATOM, $value);
		if ($parsed === false) {
			return null;
		}

		return $parsed;
	}//end parse()

	/**
	 * Whole days from one moment to another; negative when past.
	 *
	 * @param DateTime $from The start
	 * @param DateTime $to The end
	 *
	 * @return int
	 */
	private function daysBetween(DateTime $from, DateTime $to): int {
		return (int)floor(($to->getTimestamp() - $from->getTimestamp()) / 86400);
	}//end daysBetween()

	/**
	 * The end moment (ISO 8601), days-remaining and expired fields every
	 * report row carries.
	 *
	 * @param DateTime $when The end of validity
	 * @param DateTime $now  Now
	 *
	 * @return array{at: string, daysRemaining: int, expired: bool}
	 */
	private function window(DateTime $when, DateTime $now): array {
		return [
			'at' => $when->format(DateTimeInterface::ATOM),
			'daysRemaining' => $this->daysBetween(from: $now, to: $when),
			'expired' => ($when < $now),
		];
	}//end window()
}//end class
