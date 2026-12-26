<?php

/**
 * The answer to a partner's pull of a federated share.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Service\FederatedPullAnswer;
use OCA\Keepiq\Service\FederatedValueFields;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use PHPUnit\Framework\TestCase;

/**
 * A pull is answered only for the recipient's own partner, holding the shared
 * secret, on a live share that still belongs to its secret's owner and whose
 * value fields the pull declared; the answer is the share's fields, then the
 * source secret's.
 *
 * @covers \OCA\Keepiq\Service\FederatedPullAnswer
 * @uses   \OCA\Keepiq\Db\FederatedShare
 * @uses   \OCA\Keepiq\Db\FederationPartner
 * @uses   \OCA\Keepiq\Db\Secret
 * @uses   \OCA\Keepiq\Db\StringPrimaryKey
 */
class FederatedPullAnswerTest extends TestCase {

	private const SHARED_SECRET = 'the-shared-secret';

	/**
	 * The partner URLs the value-field rules were asked about.
	 *
	 * @var list<string>
	 */
	private array $askedPartners = [];

	/**
	 * The answerer, with value-field rules that serve or refuse.
	 *
	 * @param bool $valueFieldsServe Whether the value-field rules allow the pull
	 *
	 * @return FederatedPullAnswer
	 */
	private function answerer(bool $valueFieldsServe = true): FederatedPullAnswer {
		$cloudId = $this->createMock(originalClassName: ICloudId::class);
		$cloudId->method('getId')->willReturn('alice@cloud.example');
		$cloudIds = $this->createMock(originalClassName: ICloudIdManager::class);
		$cloudIds->method('getCloudId')->with('alice', null)->willReturn($cloudId);

		$valueFields = $this->createMock(originalClassName: FederatedValueFields::class);
		$valueFields->method('servable')->willReturnCallback(
			function (FederatedShare $row, array $payload, $logger = null, string $partner = '') use ($valueFieldsServe): bool {
				$this->askedPartners[] = $partner;
				return $valueFieldsServe;
			}
		);

		return new FederatedPullAnswer(cloudIdManager: $cloudIds, valueFields: $valueFields);
	}//end answerer()

	/**
	 * A live share of alice's to partner p1.
	 *
	 * @return FederatedShare
	 */
	private function share(): FederatedShare {
		$row = new FederatedShare();
		$row->setId('fs-1');
		$row->setOwnerId('alice');
		$row->setPartnerId('p1');
		$row->setRecipientCloudId('dave@other.example');
		$row->setRecipientCertFingerprint(str_repeat('a', 64));
		$row->setKey('K-DAVE');
		$row->setLogin('L-DAVE');
		$row->setAdditionalFields('AF');
		$row->setTotp('T');
		$row->setPasskeys('P');
		$row->setSharedSecretHash(hash('sha256', self::SHARED_SECRET));
		$row->setStatus(FederatedShare::STATUS_ACTIVE);
		$row->setUpdatedAt(new DateTime(datetime: '2026-03-01T10:00:00+00:00'));
		return $row;
	}//end share()

	/**
	 * The pull of a partner, by id.
	 *
	 * @param string|null $partnerId    The pulling partner, or null for none known
	 * @param string      $sharedSecret The secret the pull carries
	 * @param string      $sourceOwner  The owner of the source secret now
	 *
	 * @return array{source: Secret, partner: FederationPartner|null, payload: array<string,mixed>}
	 */
	private function pull(?string $partnerId = 'p1', string $sharedSecret = self::SHARED_SECRET, string $sourceOwner = 'alice'): array {
		$source = new Secret();
		$source->setOwnerId($sourceOwner);
		$source->setName('Mail server');
		$source->setUrl('https://mail.example');
		$source->setTypeId('login');

		$partner = null;
		if ($partnerId !== null) {
			$partner = new FederationPartner();
			$partner->setId($partnerId);
			$partner->setBaseUrl('https://other.example');
		}

		return ['source' => $source, 'partner' => $partner, 'payload' => ['sharedSecret' => $sharedSecret]];
	}//end pull()

	/**
	 * The recipient's partner with the shared secret gets the share's fields, then the source's.
	 *
	 * @return void
	 */
	public function testTheRecipientsPartnerGetsTheShareThenTheSource(): void {
		$answer = $this->answerer()->answer(row: $this->share(), pull: $this->pull());

		$this->assertSame(
			expected: [
				'shareId' => 'fs-1',
				'ownerCloudId' => 'alice@cloud.example',
				'recipientCloudId' => 'dave@other.example',
				'recipientCertFingerprint' => str_repeat('a', 64),
				'key' => 'K-DAVE',
				'login' => 'L-DAVE',
				'additionalFields' => 'AF',
				'totp' => 'T',
				'passkeys' => 'P',
				'updatedAt' => '2026-03-01T10:00:00+00:00',
				'name' => 'Mail server',
				'url' => 'https://mail.example',
				'typeId' => 'login',
			],
			actual: $answer
		);
		$this->assertSame(expected: ['https://other.example'], actual: $this->askedPartners);
	}//end testTheRecipientsPartnerGetsTheShareThenTheSource()

	/**
	 * An unknown partner, another partner or a wrong shared secret gets nothing.
	 *
	 * @return void
	 */
	public function testAPullFromTheWrongPartnerOrWithoutTheSecretGetsNothing(): void {
		$answerer = $this->answerer();

		$this->assertNull(actual: $answerer->answer(row: $this->share(), pull: $this->pull(partnerId: null)));
		$this->assertNull(actual: $answerer->answer(row: $this->share(), pull: $this->pull(partnerId: 'p2')));
		$this->assertNull(actual: $answerer->answer(row: $this->share(), pull: $this->pull(sharedSecret: 'guess')));
		$this->assertSame(expected: [], actual: $this->askedPartners, message: 'the value fields are checked last');
	}//end testAPullFromTheWrongPartnerOrWithoutTheSecretGetsNothing()

	/**
	 * A share that is not active, or that an ownership transfer left with the previous owner, is not served.
	 *
	 * @return void
	 */
	public function testAShareThatIsNotLiveIsNotServed(): void {
		$answerer  = $this->answerer();
		$suspended = $this->share();
		$suspended->setStatus(FederatedShare::STATUS_SUSPENDED);

		$this->assertNull(actual: $answerer->answer(row: $suspended, pull: $this->pull()));
		$this->assertNull(actual: $answerer->answer(row: $this->share(), pull: $this->pull(sourceOwner: 'bob')));
	}//end testAShareThatIsNotLiveIsNotServed()

	/**
	 * A pull that did not declare the value fields the share holds is not served.
	 *
	 * @return void
	 */
	public function testAPullWithUndeclaredValueFieldsIsNotServed(): void {
		$this->assertNull(actual: $this->answerer(valueFieldsServe: false)->answer(row: $this->share(), pull: $this->pull()));
		$this->assertSame(expected: ['https://other.example'], actual: $this->askedPartners);
	}//end testAPullWithUndeclaredValueFieldsIsNotServed()
}//end class
