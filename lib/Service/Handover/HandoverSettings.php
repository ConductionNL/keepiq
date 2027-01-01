<?php

/**
 * Keepiq HandoverSettings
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

use DateTime;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * The handover settings and the release gate (handover-hardening D2).
 *
 * Client handovers are off by default. The switch refuses to turn on while
 * any gate item has no recorded evidence or while the acceptance of the gate
 * is not recorded. Turning it off is always possible and stops reveals at
 * once. Clearing evidence while it is on turns it off.
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
 */
class HandoverSettings {
	public const KEY_ENABLED = 'client_handover_enabled';
	public const KEY_STAFF_GROUPS = 'handover_staff_groups';
	public const KEY_MIN_TRUST = 'handover_min_trust';
	public const KEY_EVIDENCE = 'handover_gate_evidence';
	public const KEY_ACCEPTANCE = 'handover_gate_acceptance';

	/**
	 * The gate items of handover-hardening design D2.
	 *
	 * @var array<int, string>
	 */
	public const GATE_ITEMS = [
		'threat_model_reviewed',
		'csp_evidence',
		'key_handling_tests',
		'rate_limits',
		'audit_reconciliation',
		'retention_statement',
		'log_scan',
		'external_review',
		'penetration_test',
	];

	/**
	 * Portal trust levels, lowest first.
	 *
	 * @var array<int, string>
	 */
	public const TRUST_LEVELS = ['low', 'substantial', 'high'];

	/**
	 * The floor for reveal, confirm and rotation requests; it can be raised, never lowered.
	 */
	public const TRUST_FLOOR = 'substantial';

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $appConfig The app config
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * Whether client handovers are switched on.
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	public function isEnabled(): bool {
		return $this->appConfig->getValueBool(AppIdentity::APP_ID, self::KEY_ENABLED, false);
	}//end isEnabled()

	/**
	 * The groups whose members may hand over. Empty means nobody.
	 *
	 * @return array<int, string>
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
	 */
	public function staffGroups(): array {
		return $this->stringList(key: self::KEY_STAFF_GROUPS);
	}//end staffGroups()

	/**
	 * The trust a portal assertion needs for reveal, confirm and rotation.
	 *
	 * @return string `substantial` or `high`
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-reveal-confirm-and-rotation-need-portal-trust-substantial-req-pho-005c
	 */
	public function minTrust(): string {
		$trust = $this->appConfig->getValueString(AppIdentity::APP_ID, self::KEY_MIN_TRUST, self::TRUST_FLOOR);
		if ($trust === 'high') {
			return 'high';
		}

		return self::TRUST_FLOOR;
	}//end minTrust()

	/**
	 * Store the staff groups and the trust floor.
	 *
	 * @param array<int, mixed> $groups   Group ids
	 * @param string            $minTrust `substantial` or `high`
	 *
	 * @return void
	 *
	 * @throws HandoverException 400 on a trust below the floor
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
	 */
	public function update(array $groups, string $minTrust): void {
		if (in_array($minTrust, ['substantial', 'high'], true) === false) {
			throw new HandoverException(message: 'The trust can be substantial or high, never lower', status: 400, check: 'trust');
		}

		$clean = [];
		foreach ($groups as $group) {
			if (is_string($group) === true && trim($group) !== '') {
				$clean[] = trim($group);
			}
		}

		$this->appConfig->setValueString(AppIdentity::APP_ID, self::KEY_STAFF_GROUPS, (string)json_encode(array_values(array_unique($clean))));
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::KEY_MIN_TRUST, $minTrust);
	}//end update()

	/**
	 * The gate as the admin page shows it.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	public function gate(): array {
		$evidence = $this->map(key: self::KEY_EVIDENCE);
		$items    = [];
		foreach (self::GATE_ITEMS as $item) {
			$items[] = ['id' => $item, 'evidence' => ($evidence[$item] ?? null)];
		}

		$acceptance = $this->map(key: self::KEY_ACCEPTANCE);
		if ($acceptance === []) {
			$acceptance = null;
		}

		return [
			'enabled' => $this->isEnabled(),
			'staffGroups' => $this->staffGroups(),
			'minTrust' => $this->minTrust(),
			'items' => $items,
			'acceptance' => $acceptance,
			'openItems' => $this->openItems(),
		];
	}//end gate()

	/**
	 * The gate items without evidence.
	 *
	 * @return array<int, string>
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	private function openItems(): array {
		$evidence = $this->map(key: self::KEY_EVIDENCE);
		return array_values(array_filter(self::GATE_ITEMS, static fn (string $item): bool => isset($evidence[$item]) === false));
	}//end openItems()

	/**
	 * Record evidence for a gate item: a link (document, test run, report) and a note.
	 *
	 * @param string $item The gate item
	 * @param string $link Where the evidence is
	 * @param string $note What it shows, or how a finding was accepted
	 * @param string $uid  Who records it
	 *
	 * @return void
	 *
	 * @throws HandoverException 400 on an unknown item or an empty link
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	public function recordEvidence(string $item, string $link, string $note, string $uid): void {
		if (in_array($item, self::GATE_ITEMS, true) === false || trim($link) === '') {
			throw new HandoverException(message: 'Name a gate item and where its evidence is', status: 400, check: 'evidence');
		}

		$evidence        = $this->map(key: self::KEY_EVIDENCE);
		$evidence[$item] = [
			'link' => mb_substr(trim($link), 0, 500),
			'note' => mb_substr(trim($note), 0, 1000),
			'recordedBy' => $uid,
			'recordedAt' => (new DateTime())->format(DATE_ATOM),
		];
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::KEY_EVIDENCE, (string)json_encode($evidence));
	}//end recordEvidence()

	/**
	 * Remove a gate item's evidence. The feature turns off when it was on.
	 *
	 * @param string $item The gate item
	 *
	 * @return void
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	public function clearEvidence(string $item): void {
		$evidence = $this->map(key: self::KEY_EVIDENCE);
		unset($evidence[$item]);
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::KEY_EVIDENCE, (string)json_encode($evidence));
		$this->disable();
	}//end clearEvidence()

	/**
	 * Record the acceptance of the gate: who accepted, and their statement.
	 *
	 * @param string $acceptedBy The person who accepts (handover-hardening: Ruben)
	 * @param string $statement  The acceptance, including any accepted finding and its reason
	 * @param string $uid        Who records it
	 *
	 * @return void
	 *
	 * @throws HandoverException 400 while an item has no evidence, or on an empty name
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	public function recordAcceptance(string $acceptedBy, string $statement, string $uid): void {
		$open = $this->openItems();
		if ($open !== []) {
			throw new HandoverException(message: 'Evidence is missing for: ' . implode(', ', $open), status: 400, check: 'gate');
		}

		if (trim($acceptedBy) === '') {
			throw new HandoverException(message: 'Name who accepts the gate', status: 400, check: 'acceptance');
		}

		$this->appConfig->setValueString(
			AppIdentity::APP_ID,
			self::KEY_ACCEPTANCE,
			(string)json_encode(
				[
					'acceptedBy' => mb_substr(trim($acceptedBy), 0, 255),
					'statement' => mb_substr(trim($statement), 0, 2000),
					'recordedBy' => $uid,
					'recordedAt' => (new DateTime())->format(DATE_ATOM),
				]
			)
		);
	}//end recordAcceptance()

	/**
	 * Turn client handovers on. Refused while the gate is open.
	 *
	 * @return void
	 *
	 * @throws HandoverException 409 naming the open items
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	public function enable(): void {
		$open = $this->openItems();
		if ($this->map(key: self::KEY_ACCEPTANCE) === []) {
			$open[] = 'acceptance';
		}

		if ($open !== []) {
			throw new HandoverException(message: 'The release gate is open: ' . implode(', ', $open), status: 409, check: 'gate');
		}

		$this->appConfig->setValueBool(AppIdentity::APP_ID, self::KEY_ENABLED, true);
	}//end enable()

	/**
	 * Turn client handovers off. Always possible.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	public function disable(): void {
		$this->appConfig->setValueBool(AppIdentity::APP_ID, self::KEY_ENABLED, false);
	}//end disable()

	/**
	 * A JSON list of strings from app config.
	 *
	 * @param string $key The key
	 *
	 * @return array<int, string>
	 */
	private function stringList(string $key): array {
		$decoded = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, $key, '[]'), true);
		if (is_array($decoded) === false) {
			return [];
		}

		return array_values(array_filter($decoded, static fn (mixed $value): bool => is_string($value) === true && $value !== ''));
	}//end stringList()

	/**
	 * A JSON object from app config.
	 *
	 * @param string $key The key
	 *
	 * @return array<string, mixed>
	 */
	private function map(string $key): array {
		$decoded = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, $key, '{}'), true);
		if (is_array($decoded) === false) {
			return [];
		}

		return $decoded;
	}//end map()
}//end class
