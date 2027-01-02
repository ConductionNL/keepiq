<?php

/**
 * Keepiq HandoverDraft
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

use OCA\Keepiq\Exception\HandoverException;

/**
 * A create request for a handover, read from the staff browser's body and
 * checked for shape. Who may receive, which secrets and which client are
 * checked by HandoverService against the owning apps.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
 */
final class HandoverDraft {
	/**
	 * The expiry choices in hours: 24 hours, 7 days (default), 30 days.
	 *
	 * @var array<int, int>
	 */
	public const EXPIRY_HOURS = [24, 168, 720];

	/**
	 * V1 item types (REQ-PHO-012). The environment login is accepted beside them, but the form offers it only for an environment (REQ-ELH-002).
	 *
	 * @var array<int, string>
	 */
	public const TYPES = ['api_key', 'client_secret', 'password', 'login'];

	/**
	 * The named client administrator of an environment (REQ-ELH-001, REQ-ELH-002).
	 */
	public const ENVIRONMENT_LOGIN = 'environment-login';

	/**
	 * The expiry choices for an environment login: 24 hours or 7 days (REQ-ELH-002).
	 *
	 * @var array<int, int>
	 */
	public const ENVIRONMENT_LOGIN_EXPIRY_HOURS = [24, 168];

	/**
	 * The platform's own break-glass account, never handed over (ADR-008, REQ-ELH-001).
	 */
	public const PLATFORM_ADMIN = 'admin';

	public const MAX_ITEMS = 20;
	public const MAX_NOTE = 2000;

	/**
	 * The client organisation id (the pipelinq client uuid).
	 *
	 * @var string
	 */
	public readonly string $clientOrganisationId;

	/**
	 * The environment reference stackiq answered.
	 *
	 * @var string
	 */
	public readonly string $environmentRef;

	/**
	 * Recipient subject refs.
	 *
	 * @var array<int, string>
	 */
	public readonly array $recipients;

	/**
	 * Items: id, secretId, label, type, fieldLabels, ciphertext, nonce, key.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public readonly array $items;

	/**
	 * Hours until the items expire: 24, 168 or 720.
	 *
	 * @var integer
	 */
	public readonly int $expiryHours;

	/**
	 * Whether the recipient confirms receipt.
	 *
	 * @var boolean
	 */
	public readonly bool $confirmationRequired;

	/**
	 * Whether the client may request rotation.
	 *
	 * @var boolean
	 */
	public readonly bool $rotationAllowed;

	/**
	 * The note for the client; never a secret.
	 *
	 * @var string
	 */
	public readonly string $note;

	/**
	 * The item this handover replaces, if any.
	 *
	 * @var string|null
	 */
	public readonly ?string $resendOf;

	/**
	 * The rotation request this handover follows up, if any.
	 *
	 * @var string|null
	 */
	public readonly ?string $rotationRequestId;

	/**
	 * Read and check a create body.
	 *
	 * @param array<string, mixed> $body The request body
	 *
	 * @throws HandoverException 422 on a malformed body, a reveal count other than 1,
	 *                           an unknown expiry or a type outside V1
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
	 */
	public function __construct(array $body) {
		$this->assertShownOnce(body: $body);
		$this->clientOrganisationId = $this->text(body: $body, key: 'clientOrganisationId', max: 64);
		$this->environmentRef       = $this->text(body: $body, key: 'environmentRef', max: 255);
		$this->recipients           = $this->recipients(value: ($body['recipients'] ?? null));
		$this->items                = $this->items(value: ($body['items'] ?? null));
		$this->expiryHours          = $this->expiry(value: ($body['expiryHours'] ?? 168));
		$this->confirmationRequired = $this->flag(body: $body, key: 'confirmationRequired');
		$this->rotationAllowed      = $this->flag(body: $body, key: 'rotationAllowed');
		$this->note                 = mb_substr(trim((string)($body['note'] ?? '')), 0, self::MAX_NOTE);
		$this->resendOf             = $this->optionalId(value: ($body['resendOf'] ?? null));
		$this->rotationRequestId    = $this->optionalId(value: ($body['rotationRequestId'] ?? null));
		$this->environmentLoginRules();
	}//end __construct()

	/**
	 * Refuse a body that asks for a reveal count other than one.
	 *
	 * @param array<string, mixed> $body The request body
	 *
	 * @return void
	 *
	 * @throws HandoverException 422 on a reveal count other than 1
	 */
	private function assertShownOnce(array $body): void {
		if (array_key_exists('revealCount', $body) === true && $body['revealCount'] !== 1) {
			throw new HandoverException(message: 'A handover item is shown exactly once', status: 422, check: 'reveal_count');
		}
	}//end assertShownOnce()

	/**
	 * A switch that is on unless the body turns it off with a boolean false.
	 *
	 * @param array<string, mixed> $body The request body
	 * @param string               $key  The key
	 *
	 * @return boolean
	 */
	private function flag(array $body, string $key): bool {
		return (($body[$key] ?? true) === true);
	}//end flag()

	/**
	 * An environment login is handed over for at most 7 days and always confirmed (REQ-ELH-002).
	 *
	 * @return void
	 *
	 * @throws HandoverException 422 on a longer expiry or confirmation off
	 *
	 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-an-environment-login-has-stricter-handover-rules-req-elh-002
	 */
	private function environmentLoginRules(): void {
		$types = array_column($this->items, 'type');
		if (in_array(self::ENVIRONMENT_LOGIN, $types, true) === false) {
			return;
		}

		if (in_array($this->expiryHours, self::ENVIRONMENT_LOGIN_EXPIRY_HOURS, true) === false) {
			throw new HandoverException(message: 'An environment login expires after 24 hours or 7 days', status: 422, check: 'expiry');
		}

		if ($this->confirmationRequired === false) {
			throw new HandoverException(message: 'An environment login is always confirmed by the recipient', status: 422, check: 'confirmation');
		}
	}//end environmentLoginRules()

	/**
	 * A required non-empty string.
	 *
	 * @param array<string, mixed> $body The body
	 * @param string               $key  The key
	 * @param integer              $max  The maximum length
	 *
	 * @return string
	 *
	 * @throws HandoverException 422
	 */
	private function text(array $body, string $key, int $max): string {
		$value = $body[$key] ?? null;
		if (is_string($value) === false || trim($value) === '' || mb_strlen($value) > $max) {
			throw new HandoverException(message: 'Missing or invalid ' . $key, status: 422, check: 'shape');
		}

		return trim($value);
	}//end text()

	/**
	 * At least one recipient subject ref.
	 *
	 * @param mixed $value The recipients
	 *
	 * @return array<int, string>
	 *
	 * @throws HandoverException 422
	 */
	private function recipients(mixed $value): array {
		if (is_array($value) === false || $value === []) {
			throw new HandoverException(message: 'Choose at least one contact', status: 422, check: 'recipients');
		}

		return array_values(array_unique($this->recipientRefs(value: $value)));
	}//end recipients()

	/**
	 * Every recipient ref, each a non-empty string.
	 *
	 * @param array<mixed> $value The recipients
	 *
	 * @return array<int, string>
	 *
	 * @throws HandoverException 422
	 */
	private function recipientRefs(array $value): array {
		$refs = [];
		foreach ($value as $ref) {
			$refs[] = $this->recipientRef(ref: $ref);
		}

		return $refs;
	}//end recipientRefs()

	/**
	 * One recipient subject ref.
	 *
	 * @param mixed $ref The ref
	 *
	 * @return string
	 *
	 * @throws HandoverException 422
	 */
	private function recipientRef(mixed $ref): string {
		if (is_string($ref) === false || $ref === '') {
			throw new HandoverException(message: 'Invalid recipient', status: 422, check: 'recipients');
		}

		return $ref;
	}//end recipientRef()

	/**
	 * One to MAX_ITEMS sealed items of a V1 type.
	 *
	 * @param mixed $value The items
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws HandoverException 422
	 */
	private function items(mixed $value): array {
		if (is_array($value) === false || $value === [] || count($value) > self::MAX_ITEMS) {
			throw new HandoverException(message: 'Add between 1 and ' . self::MAX_ITEMS . ' secrets', status: 422, check: 'items');
		}

		$items = [];
		foreach ($value as $item) {
			$items[] = $this->item(item: $item);
		}

		$this->assertUniqueIds(items: $items);

		return $items;
	}//end items()

	/**
	 * Refuse items that share an id.
	 *
	 * @param array<int, array<string, mixed>> $items The parsed items
	 *
	 * @return void
	 *
	 * @throws HandoverException 422
	 */
	private function assertUniqueIds(array $items): void {
		$ids = array_column($items, 'id');
		if (count(array_unique($ids)) !== count($ids)) {
			throw new HandoverException(message: 'Item ids must be unique', status: 422, check: 'items');
		}
	}//end assertUniqueIds()

	/**
	 * One sealed item.
	 *
	 * @param mixed $item The item
	 *
	 * @return array<string, mixed>
	 *
	 * @throws HandoverException 422
	 */
	private function item(mixed $item): array {
		if (is_array($item) === false) {
			throw new HandoverException(message: 'Invalid item', status: 422, check: 'items');
		}

		if (in_array(($item['type'] ?? null), [...self::TYPES, self::ENVIRONMENT_LOGIN], true) === false) {
			throw new HandoverException(
				message: 'Only API keys, client secrets, passwords, logins and environment logins can be handed over',
				status: 422,
				check: 'type'
			);
		}

		$labels = $item['fieldLabels'] ?? [];
		if (is_array($labels) === false) {
			$labels = [];
		}

		$login = [];
		if ($item['type'] === self::ENVIRONMENT_LOGIN) {
			$login = $this->environmentLogin(item: $item);
		}

		return $login + [
			'id' => $this->uuid(value: ($item['id'] ?? null)),
			'secretId' => $this->text(body: $item, key: 'secretId', max: 64),
			'label' => $this->text(body: $item, key: 'label', max: 255),
			'type' => $item['type'],
			'fieldLabels' => array_values(array_map(static fn (mixed $l): string => mb_substr((string)$l, 0, 100), array_slice($labels, 0, 10))),
			'ciphertext' => $this->text(body: $item, key: 'ciphertext', max: 30000),
			'nonce' => $this->text(body: $item, key: 'nonce', max: 32),
			'key' => $this->text(body: $item, key: 'key', max: 64),
		];
	}//end item()

	/**
	 * The username and url an environment login shows before reveal; never the platform admin.
	 *
	 * @param array<string, mixed> $item The item
	 *
	 * @return array{username: string, url: string}
	 *
	 * @throws HandoverException 422 on a missing field or the username `admin`
	 *
	 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-the-platform-admin-stays-with-conduction-the-named-client-admin-goes-to-the-client-req-elh-001
	 */
	private function environmentLogin(array $item): array {
		$username = $this->text(body: $item, key: 'username', max: 255);
		if (mb_strtolower($username) === self::PLATFORM_ADMIN) {
			throw new HandoverException(message: 'The platform admin account is never handed over', status: 422, check: 'platform_admin');
		}

		$url = $this->text(body: $item, key: 'url', max: 2048);
		if (preg_match('#^https://[^\s/]+#', $url) !== 1) {
			throw new HandoverException(message: 'Invalid url', status: 422, check: 'shape');
		}

		return ['username' => $username, 'url' => $url];
	}//end environmentLogin()

	/**
	 * A lowercase UUID chosen by the browser (it is bound into the additional data).
	 *
	 * @param mixed $value The id
	 *
	 * @return string
	 *
	 * @throws HandoverException 422
	 */
	private function uuid(mixed $value): string {
		if (is_string($value) === false || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $value) !== 1) {
			throw new HandoverException(message: 'Invalid item id', status: 422, check: 'items');
		}

		return $value;
	}//end uuid()

	/**
	 * One of the expiry choices.
	 *
	 * @param mixed $value Hours
	 *
	 * @return integer
	 *
	 * @throws HandoverException 422
	 */
	private function expiry(mixed $value): int {
		if (in_array($value, self::EXPIRY_HOURS, true) === false) {
			throw new HandoverException(message: 'Choose 24 hours, 7 days or 30 days', status: 422, check: 'expiry');
		}

		return (int)$value;
	}//end expiry()

	/**
	 * An optional id.
	 *
	 * @param mixed $value The id or null
	 *
	 * @return string|null
	 */
	private function optionalId(mixed $value): ?string {
		if (is_string($value) === false || $value === '') {
			return null;
		}

		return mb_substr($value, 0, 36);
	}//end optionalId()
}//end class
