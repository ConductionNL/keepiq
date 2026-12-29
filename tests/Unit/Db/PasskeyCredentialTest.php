<?php

/**
 * Unit tests for the PasskeyCredential entity.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\PasskeyCredential;
use PHPUnit\Framework\TestCase;

/**
 * A passkey credential is one enrolled passkey of a user; its JSON form never carries key material.
 */
class PasskeyCredentialTest extends TestCase {
	/**
	 * A new credential is an active web credential with a counter of zero and no key yet.
	 *
	 * @return void
	 */
	public function testANewCredentialIsAnActiveWebCredential(): void {
		$credential = new PasskeyCredential();

		$this->assertSame('active', $credential->getStatus());
		$this->assertSame('web', $credential->getClientKind());
		$this->assertSame(0, $credential->getSignCount());
		$this->assertSame(1, $credential->getUnlockKeyEpoch());
		$this->assertNull($credential->getPublicKey());
	}//end testANewCredentialIsAnActiveWebCredential()

	/**
	 * The enrolled form hands the credential id, the public key and the counter to the verifier.
	 *
	 * @return void
	 */
	public function testItHandsItsEnrolledFormToTheVerifier(): void {
		$credential = new PasskeyCredential();
		$credential->setCredentialId('cred-abc');
		$credential->setPublicKey('PUBKEY');
		$credential->setSignCount(7);

		$enrolled = $credential->enrolled();

		$this->assertSame('cred-abc', $enrolled->credentialId);
		$this->assertSame('PUBKEY', $enrolled->publicKey);
		$this->assertSame(7, $enrolled->counter);
	}//end testItHandsItsEnrolledFormToTheVerifier()

	/**
	 * A credential without a public key enrolls with an empty one.
	 *
	 * @return void
	 */
	public function testAMissingPublicKeyEnrollsAsEmpty(): void {
		$credential = new PasskeyCredential();
		$credential->setCredentialId('cred-abc');

		$this->assertSame('', $credential->enrolled()->publicKey);
	}//end testAMissingPublicKeyEnrollsAsEmpty()

	/**
	 * The JSON form shows what the user manages and leaves the key, the salt and the wrapped key out.
	 *
	 * @return void
	 */
	public function testItSerializesWithoutKeyMaterial(): void {
		$credential = new PasskeyCredential();
		$credential->setId('pk-1');
		$credential->setLabel('Laptop');
		$credential->setTransports('usb,nfc');
		$credential->setAaguid('guid-1');
		$credential->setCredentialId('cred-abc');
		$credential->setPublicKey('PUBKEY');
		$credential->setPrfSalt('SALT');
		$credential->setWrappedUnlockKey('WRAPPED');
		$credential->setLastUsedAt(new DateTime('2026-12-02T08:00:00+00:00'));

		$data = $credential->jsonSerialize();

		$this->assertSame(
			[
				'id'         => 'pk-1',
				'label'      => 'Laptop',
				'transports' => 'usb,nfc',
				'aaguid'     => 'guid-1',
				'clientKind' => 'web',
				'status'     => 'active',
				'lastUsedAt' => '2026-12-02T08:00:00+00:00',
				'createdAt'  => null,
			],
			$data
		);
	}//end testItSerializesWithoutKeyMaterial()
}//end class
