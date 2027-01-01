<?php

/**
 * Unit tests for FederatedInbound entity.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\FederatedInbound;
use PHPUnit\Framework\TestCase;

/**
 * Tests for FederatedInbound entity.
 */
class FederatedInboundTest extends TestCase {
	/**
	 * An accepted inbound share carrying a shared secret.
	 *
	 * @return FederatedInbound
	 */
	private function share(): FederatedInbound {
		$share = new FederatedInbound();
		$share->setId('fed-1');
		$share->setRecipientUid('bob');
		$share->setSenderCloudId('alice@remote.example');
		$share->setPartnerId('partner-1');
		$share->setRemoteShareId('42');
		$share->setName('Wi-Fi password');
		$share->setSharedSecretEnc('ENCRYPTED-SHARED-SECRET');
		$share->setSecretId('secret-9');
		$share->setStatus(FederatedInbound::STATUS_ACCEPTED);
		$share->setReceivedAt(new DateTime('2026-12-01T10:00:00+00:00'));
		$share->setUpdatedAt(new DateTime('2026-12-02T11:30:00+00:00'));
		return $share;
	}//end share()

	/**
	 * The recipient's list shows the share but never its shared secret.
	 *
	 * @return void
	 */
	public function testSerializationNeverCarriesTheSharedSecret(): void {
		$data = $this->share()->jsonSerialize();

		$this->assertArrayNotHasKey('sharedSecretEnc', $data);
		$this->assertStringNotContainsString('ENCRYPTED-SHARED-SECRET', json_encode($data));
		$this->assertSame(
			['id', 'senderCloudId', 'name', 'secretId', 'status', 'receivedAt', 'updatedAt', 'actions'],
			array_keys($data)
		);
	}//end testSerializationNeverCarriesTheSharedSecret()

	/**
	 * The serialized fields hold the share's own values, dates in ATOM format.
	 *
	 * @return void
	 */
	public function testSerializationCarriesTheShareFields(): void {
		$data = $this->share()->jsonSerialize();

		$this->assertSame('fed-1', $data['id']);
		$this->assertSame('alice@remote.example', $data['senderCloudId']);
		$this->assertSame('Wi-Fi password', $data['name']);
		$this->assertSame('secret-9', $data['secretId']);
		$this->assertSame('accepted', $data['status']);
		$this->assertSame('2026-12-01T10:00:00+00:00', $data['receivedAt']);
		$this->assertSame('2026-12-02T11:30:00+00:00', $data['updatedAt']);
	}//end testSerializationCarriesTheShareFields()

	/**
	 * Each state offers the actions the incoming-shares page may show for it.
	 *
	 * @return void
	 */
	public function testRowActionsFollowTheStatus(): void {
		$share = $this->share();
		$this->assertSame(['open'], $share->jsonSerialize()['actions']);

		$share->setSecretId(null);
		$this->assertSame([], $share->jsonSerialize()['actions']);

		$share->setStatus(FederatedInbound::STATUS_PENDING);
		$this->assertSame(['accept', 'decline'], $share->jsonSerialize()['actions']);

		$share->setStatus(FederatedInbound::STATUS_DECLINED);
		$this->assertSame([], $share->jsonSerialize()['actions']);

		$share->setStatus(FederatedInbound::STATUS_REVOKED);
		$this->assertSame([], $share->jsonSerialize()['actions']);
	}//end testRowActionsFollowTheStatus()

	/**
	 * A share that has not been accepted has no local copy and no dates yet.
	 *
	 * @return void
	 */
	public function testANewShareIsPendingWithoutCopyOrDates(): void {
		$data = (new FederatedInbound())->jsonSerialize();

		$this->assertSame(FederatedInbound::STATUS_PENDING, $data['status']);
		$this->assertNull($data['secretId']);
		$this->assertNull($data['receivedAt']);
		$this->assertNull($data['updatedAt']);
	}//end testANewShareIsPendingWithoutCopyOrDates()

	/**
	 * The four states are the values the recipient's list and the sender's
	 * revocation rely on.
	 *
	 * @return void
	 */
	public function testStatusConstantsHoldTheStoredValues(): void {
		$this->assertSame('pending', FederatedInbound::STATUS_PENDING);
		$this->assertSame('accepted', FederatedInbound::STATUS_ACCEPTED);
		$this->assertSame('declined', FederatedInbound::STATUS_DECLINED);
		$this->assertSame('revoked', FederatedInbound::STATUS_REVOKED);
	}//end testStatusConstantsHoldTheStoredValues()
}//end class
