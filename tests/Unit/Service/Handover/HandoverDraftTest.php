<?php

/**
 * Unit tests for HandoverDraft: one reveal, the four V1 types and the three expiries (REQ-PHO-001, REQ-PHO-012), and the environment login rules (REQ-ELH-001, REQ-ELH-002).
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\HandoverDraft;
use PHPUnit\Framework\TestCase;

/**
 * Validation of a create request before anything is written.
 */
class HandoverDraftTest extends TestCase {
	/**
	 * A valid body.
	 *
	 * @param array<string, mixed> $override Fields to change
	 * @param array<string, mixed> $item     Item fields to change
	 *
	 * @return array<string, mixed>
	 */
	private function body(array $override = [], array $item = []): array {
		return array_merge(
			[
				'clientOrganisationId' => 'client-zuiddrecht',
				'environmentRef' => 'zuiddrecht.conduction.cloud',
				'recipients' => ['portal:fatima', 'portal:joris'],
				'items' => [
					array_merge(
						[
							'id' => '5b0c8f3e-7a1d-4c2e-9f00-1234567890ab',
							'secretId' => 'secret-1',
							'label' => 'API-sleutel OpenRegister',
							'type' => 'api_key',
							'fieldLabels' => ['API-sleutel', 'Basis-URL'],
							'ciphertext' => base64_encode(random_bytes(64)),
							'nonce' => base64_encode(random_bytes(12)),
							'key' => base64_encode(random_bytes(32)),
						],
						$item
					),
				],
				'expiryHours' => 168,
				'confirmationRequired' => true,
				'rotationAllowed' => true,
				'note' => 'De sleutel voor de koppeling.',
			],
			$override
		);
	}//end body()

	/**
	 * A valid draft defaults to 7 days and holds its items.
	 *
	 * @return void
	 */
	public function testAValidDraft(): void {
		$draft = new HandoverDraft(body: $this->body());
		$this->assertSame(168, $draft->expiryHours);
		$this->assertCount(1, $draft->items);
		$this->assertSame(['portal:fatima', 'portal:joris'], $draft->recipients);
	}//end testAValidDraft()

	/**
	 * A reveal count above one is refused with 422.
	 *
	 * @return void
	 */
	public function testARevealCountAboveOneIsRefused(): void {
		$this->assertRefused(body: $this->body(override: ['revealCount' => 2]), check: 'reveal_count');
	}//end testARevealCountAboveOneIsRefused()

	/**
	 * A private key is refused with 422.
	 *
	 * @return void
	 */
	public function testAPrivateKeyIsRefused(): void {
		$this->assertRefused(body: $this->body(item: ['type' => 'private_key']), check: 'type');
		$this->assertRefused(body: $this->body(item: ['type' => 'recovery_code']), check: 'type');
	}//end testAPrivateKeyIsRefused()

	/**
	 * Only 24 hours, 7 days or 30 days.
	 *
	 * @return void
	 */
	public function testOnlyThreeExpiries(): void {
		$this->assertRefused(body: $this->body(override: ['expiryHours' => 48]), check: 'expiry');
	}//end testOnlyThreeExpiries()

	/**
	 * Item ids must be browser-made v4 uuids.
	 *
	 * @return void
	 */
	public function testItemIdsMustBeUuids(): void {
		$this->assertRefused(body: $this->body(item: ['id' => '1']), check: 'items');
	}//end testItemIdsMustBeUuids()

	/**
	 * Recipients must be non-empty strings: an empty list, a blank ref or a non-string is refused.
	 *
	 * @return void
	 */
	public function testRecipientsMustBeNonEmptyStrings(): void {
		$this->assertRefused(body: $this->body(override: ['recipients' => []]), check: 'recipients');
		$this->assertRefused(body: $this->body(override: ['recipients' => ['portal:fatima', '']]), check: 'recipients');
		$this->assertRefused(body: $this->body(override: ['recipients' => ['portal:fatima', 7]]), check: 'recipients');
	}//end testRecipientsMustBeNonEmptyStrings()

	/**
	 * A recipient named twice is kept once, in the order first given.
	 *
	 * @return void
	 */
	public function testARecipientNamedTwiceIsKeptOnce(): void {
		$draft = new HandoverDraft(body: $this->body(override: ['recipients' => ['portal:joris', 'portal:fatima', 'portal:joris']]));
		$this->assertSame(expected: ['portal:joris', 'portal:fatima'], actual: $draft->recipients);
	}//end testARecipientNamedTwiceIsKeptOnce()

	/**
	 * Two items with the same id are refused, and so is an empty item list.
	 *
	 * @return void
	 */
	public function testItemIdsMustBeUniqueAndTheListNotEmpty(): void {
		$item = $this->body()['items'][0];
		$this->assertRefused(body: $this->body(override: ['items' => [$item, $item]]), check: 'items');
		$this->assertRefused(body: $this->body(override: ['items' => []]), check: 'items');
	}//end testItemIdsMustBeUniqueAndTheListNotEmpty()

	/**
	 * An environment login carries the named client admin, its username and url (REQ-ELH-001).
	 *
	 * @return void
	 */
	public function testANamedClientAdminIsAccepted(): void {
		$draft = new HandoverDraft(body: $this->body(item: $this->environmentLogin()));
		$this->assertSame(HandoverDraft::ENVIRONMENT_LOGIN, $draft->items[0]['type']);
		$this->assertSame('fatima.elidrissi', $draft->items[0]['username']);
		$this->assertSame('https://zuiddrecht.conduction.cloud', $draft->items[0]['url']);
	}//end testANamedClientAdminIsAccepted()

	/**
	 * The platform admin is refused in any spelling (REQ-ELH-001).
	 *
	 * @return void
	 */
	public function testThePlatformAdminIsRefused(): void {
		$this->assertRefused(body: $this->body(item: $this->environmentLogin(['username' => 'admin'])), check: 'platform_admin');
		$this->assertRefused(body: $this->body(item: $this->environmentLogin(['username' => ' Admin '])), check: 'platform_admin');
	}//end testThePlatformAdminIsRefused()

	/**
	 * An environment login without a username or a https url is refused.
	 *
	 * @return void
	 */
	public function testAnEnvironmentLoginNeedsUsernameAndUrl(): void {
		$this->assertRefused(body: $this->body(item: $this->environmentLogin(['username' => ''])), check: 'shape');
		$this->assertRefused(body: $this->body(item: $this->environmentLogin(['url' => 'zuiddrecht.conduction.cloud'])), check: 'shape');
	}//end testAnEnvironmentLoginNeedsUsernameAndUrl()

	/**
	 * A 30-day expiry is refused for an environment login, accepted for other items (REQ-ELH-002).
	 *
	 * @return void
	 */
	public function testA30DayExpiryIsRefusedForAnEnvironmentLogin(): void {
		$this->assertRefused(body: $this->body(override: ['expiryHours' => 720], item: $this->environmentLogin()), check: 'expiry');
		$this->assertSame(24, (new HandoverDraft(body: $this->body(override: ['expiryHours' => 24], item: $this->environmentLogin())))->expiryHours);
		$this->assertSame(720, (new HandoverDraft(body: $this->body(override: ['expiryHours' => 720])))->expiryHours);
	}//end testA30DayExpiryIsRefusedForAnEnvironmentLogin()

	/**
	 * Confirmation cannot be switched off for an environment login (REQ-ELH-002).
	 *
	 * @return void
	 */
	public function testConfirmationStaysOnForAnEnvironmentLogin(): void {
		$this->assertRefused(body: $this->body(override: ['confirmationRequired' => false], item: $this->environmentLogin()), check: 'confirmation');
		$this->assertFalse((new HandoverDraft(body: $this->body(override: ['confirmationRequired' => false])))->confirmationRequired);
	}//end testConfirmationStaysOnForAnEnvironmentLogin()

	/**
	 * Item fields of an environment login.
	 *
	 * @param array<string, mixed> $override Fields to change
	 *
	 * @return array<string, mixed>
	 */
	private function environmentLogin(array $override = []): array {
		return array_merge(
			[
				'label' => 'Beheerderslogin zuiddrecht.conduction.cloud',
				'type' => HandoverDraft::ENVIRONMENT_LOGIN,
				'fieldLabels' => ['Gebruikersnaam', 'Wachtwoord', 'URL'],
				'username' => 'fatima.elidrissi',
				'url' => 'https://zuiddrecht.conduction.cloud',
			],
			$override
		);
	}//end environmentLogin()

	/**
	 * Assert a 422 refusal with a check.
	 *
	 * @param array<string, mixed> $body  The body
	 * @param string               $check The check
	 *
	 * @return void
	 */
	private function assertRefused(array $body, string $check): void {
		try {
			new HandoverDraft(body: $body);
			$this->fail('The draft was accepted');
		} catch (HandoverException $refused) {
			$this->assertSame(422, $refused->getStatus());
			$this->assertSame($check, $refused->getCheck());
		}
	}//end assertRefused()

	/**
	 * A draft needs at least one contact, each a non-empty string.
	 *
	 * @return void
	 */
	public function testRecipientsMustBeAListOfNamedContacts(): void {
		$this->assertRefused(body: $this->body(override: ['recipients' => []]), check: 'recipients');
		$this->assertRefused(body: $this->body(override: ['recipients' => 'portal:fatima']), check: 'recipients');
		$this->assertRefused(body: $this->body(override: ['recipients' => ['portal:fatima', '']]), check: 'recipients');
		$this->assertRefused(body: $this->body(override: ['recipients' => ['portal:fatima', 7]]), check: 'recipients');
	}//end testRecipientsMustBeAListOfNamedContacts()

	/**
	 * A draft holds between one and the maximum number of items.
	 *
	 * @return void
	 */
	public function testAnEmptyOrOversizedItemListIsRefused(): void {
		$this->assertRefused(body: $this->body(override: ['items' => []]), check: 'items');
		$this->assertRefused(body: $this->body(override: ['items' => 'secret-1']), check: 'items');

		$item = $this->body()['items'][0];
		$many = [];
		for ($n = 0; $n <= HandoverDraft::MAX_ITEMS; $n++) {
			$many[] = array_merge($item, ['id' => sprintf('5b0c8f3e-7a1d-4c2e-9f00-%012d', $n)]);
		}

		$this->assertRefused(body: $this->body(override: ['items' => $many]), check: 'items');
	}//end testAnEmptyOrOversizedItemListIsRefused()

	/**
	 * Two items with one id are refused, and an item that is not an object is invalid.
	 *
	 * @return void
	 */
	public function testItemIdsMustBeUniqueAndEachItemAnObject(): void {
		$item = $this->body()['items'][0];

		$this->assertRefused(body: $this->body(override: ['items' => [$item, $item]]), check: 'items');
		$this->assertRefused(body: $this->body(override: ['items' => ['not-an-item']]), check: 'items');
	}//end testItemIdsMustBeUniqueAndEachItemAnObject()

	/**
	 * Only the secret types the handover allows can be handed over.
	 *
	 * @return void
	 */
	public function testAnUnlistedItemTypeIsRefused(): void {
		$this->assertRefused(body: $this->body(item: ['type' => 'certificate']), check: 'type');
	}//end testAnUnlistedItemTypeIsRefused()
}//end class
