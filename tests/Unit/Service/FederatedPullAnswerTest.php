<?php

/**
 * FederatedPullAnswer: who may pull a share, and what the answer carries.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Service\FederatedPullAnswer;
use OCA\Keepiq\Service\FederatedValueFields;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
 */
#[AllowMockObjectsWithoutExpectations]
class FederatedPullAnswerTest extends TestCase {

	private const SECRET = 'shared-secret';

	/**
	 * @var ICloudIdManager&Stub
	 */
	private ICloudIdManager $cloudIds;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * @var FederatedPullAnswer
	 */
	private FederatedPullAnswer $answer;

	/**
	 * Build the answer over a cloud id manager that names the owner `alice@home.example`.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$cloudId = $this->createStub(ICloudId::class);
		$cloudId->method('getId')->willReturn('alice@home.example');
		$this->cloudIds = $this->createStub(ICloudIdManager::class);
		$this->cloudIds->method('getCloudId')->willReturn($cloudId);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->answer = new FederatedPullAnswer(cloudIdManager: $this->cloudIds, valueFields: new FederatedValueFields(), logger: $this->logger);
	}//end setUp()

	/**
	 * A live share of alice's, to partner p-1, carrying a TOTP value.
	 *
	 * @return FederatedShare
	 */
	private function share(): FederatedShare {
		$row = new FederatedShare();
		$row->setId('fs-1');
		$row->setOwnerId('alice');
		$row->setPartnerId('p-1');
		$row->setRecipientCloudId('bob@away.example');
		$row->setRecipientCertFingerprint('fp-1');
		$row->setKey('ciphertext-key');
		$row->setLogin('ciphertext-login');
		$row->setTotp('ciphertext-totp');
		$row->setStatus(FederatedShare::STATUS_ACTIVE);
		$row->setSharedSecretHash(hash('sha256', self::SECRET));

		return $row;
	}//end share()

	/**
	 * The pull of the recipient's own partner holding the shared secret and declaring totp.
	 *
	 * @param array<string,mixed> $payload The pull request
	 * @param string $partnerId The pulling partner's id
	 *
	 * @return array{source: Secret, partner: FederationPartner, payload: array<string,mixed>}
	 */
	private function pull(array $payload = ['sharedSecret' => self::SECRET, 'valueFields' => ['totp']], string $partnerId = 'p-1'): array {
		$source = new Secret();
		$source->setOwnerId('alice');
		$source->setName('Intranet');
		$source->setUrl('https://intranet.example');
		$source->setTypeId('login');
		$partner = new FederationPartner();
		$partner->setId($partnerId);
		$partner->setBaseUrl('https://away.example');

		return ['source' => $source, 'partner' => $partner, 'payload' => $payload];
	}//end pull()

	/**
	 * A live share pulled by its own partner with the secret is served: the share's fields first, then the secret's.
	 *
	 * @return void
	 */
	public function testServesTheShareAndTheSourceSecretFields(): void {
		$result = $this->answer->answer(row: $this->share(), pull: $this->pull());

		$this->assertSame(expected: 'fs-1', actual: $result['shareId']);
		$this->assertSame(expected: 'alice@home.example', actual: $result['ownerCloudId']);
		$this->assertSame(expected: 'bob@away.example', actual: $result['recipientCloudId']);
		$this->assertSame(expected: 'fp-1', actual: $result['recipientCertFingerprint']);
		$this->assertSame(expected: 'ciphertext-key', actual: $result['key']);
		$this->assertSame(expected: 'ciphertext-login', actual: $result['login']);
		$this->assertSame(expected: 'ciphertext-totp', actual: $result['totp']);
		$this->assertNull(actual: $result['passkeys']);
		$this->assertNull(actual: $result['updatedAt']);
		$this->assertSame(expected: 'Intranet', actual: $result['name']);
		$this->assertSame(expected: 'https://intranet.example', actual: $result['url']);
		$this->assertSame(expected: 'login', actual: $result['typeId']);
	}//end testServesTheShareAndTheSourceSecretFields()

	/**
	 * A pull without a known partner is refused.
	 *
	 * @return void
	 */
	public function testRefusesAPullWithoutAPartner(): void {
		$pull = $this->pull();
		$pull['partner'] = null;

		$this->assertNull(actual: $this->answer->answer(row: $this->share(), pull: $pull));
	}//end testRefusesAPullWithoutAPartner()

	/**
	 * Another partner than the one the share was made for gets nothing.
	 *
	 * @return void
	 */
	public function testRefusesAnotherPartnersPull(): void {
		$this->assertNull(actual: $this->answer->answer(row: $this->share(), pull: $this->pull(partnerId: 'p-2')));
	}//end testRefusesAnotherPartnersPull()

	/**
	 * A pull with a wrong or missing shared secret is refused.
	 *
	 * @return void
	 */
	public function testRefusesAWrongOrMissingSharedSecret(): void {
		$wrong = $this->pull(payload: ['sharedSecret' => 'guess', 'valueFields' => ['totp']]);
		$none = $this->pull(payload: ['valueFields' => ['totp']]);

		$this->assertNull(actual: $this->answer->answer(row: $this->share(), pull: $wrong));
		$this->assertNull(actual: $this->answer->answer(row: $this->share(), pull: $none));
	}//end testRefusesAWrongOrMissingSharedSecret()

	/**
	 * A share that is not active is not served.
	 *
	 * @return void
	 */
	public function testRefusesAShareThatIsNotActive(): void {
		foreach ([FederatedShare::STATUS_SUSPENDED, FederatedShare::STATUS_REVOKED, FederatedShare::STATUS_FAILED] as $status) {
			$row = $this->share();
			$row->setStatus($status);

			$this->assertNull(actual: $this->answer->answer(row: $row, pull: $this->pull()), message: $status);
		}
	}//end testRefusesAShareThatIsNotActive()

	/**
	 * A share an ownership transfer left with the previous owner is not served.
	 *
	 * @return void
	 */
	public function testRefusesAShareOfAPreviousOwner(): void {
		$row = $this->share();
		$row->setOwnerId('carol');

		$this->assertNull(actual: $this->answer->answer(row: $row, pull: $this->pull()));
	}//end testRefusesAShareOfAPreviousOwner()

	/**
	 * A pull that did not declare a value field the share holds is refused, and the refusal is logged with the partner.
	 *
	 * @return void
	 */
	public function testRefusesAndLogsAPullThatDidNotDeclareAHeldValueField(): void {
		$this->logger->expects($this->once())->method('warning')->with(
			$this->stringContains(string: 'not served'),
			$this->callback(
				callback: static fn (array $context): bool => $context['share'] === 'fs-1'
					&& $context['partner'] === 'https://away.example'
					&& $context['fields'] === 'totp'
			)
		);

		$older = $this->pull(payload: ['sharedSecret' => self::SECRET]);

		$this->assertNull(actual: $this->answer->answer(row: $this->share(), pull: $older));
	}//end testRefusesAndLogsAPullThatDidNotDeclareAHeldValueField()

	/**
	 * A secret-holding share without value fields is served to a pull that declares none.
	 *
	 * @return void
	 */
	public function testServesAShareWithoutValueFieldsToAPullThatDeclaresNone(): void {
		$row = $this->share();
		$row->setTotp(null);

		$result = $this->answer->answer(row: $row, pull: $this->pull(payload: ['sharedSecret' => self::SECRET]));

		$this->assertNull(actual: $result['totp']);
		$this->assertSame(expected: 'fs-1', actual: $result['shareId']);
	}//end testServesAShareWithoutValueFieldsToAPullThatDeclaresNone()

	/**
	 * A refusal for the secret or partner is never logged: only the undeclared-field refusal is.
	 *
	 * @return void
	 */
	public function testLogsNothingForAWrongSecret(): void {
		$this->logger->expects($this->never())->method('warning');

		$this->answer->answer(row: $this->share(), pull: $this->pull(payload: ['sharedSecret' => 'guess']));
	}//end testLogsNothingForAWrongSecret()
}//end class
