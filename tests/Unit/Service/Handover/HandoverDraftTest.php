<?php

/**
 * Unit tests for HandoverDraft: one reveal, the four V1 types and the three expiries (REQ-PHO-001, REQ-PHO-012).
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
}//end class
