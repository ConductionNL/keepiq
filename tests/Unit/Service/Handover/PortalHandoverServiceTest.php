<?php

/**
 * Unit tests for PortalHandoverService: one reveal per item, the loser of a
 * race gets nothing, an unopenable key expires the item, and only the
 * recipient who revealed an item confirms it (REQ-PHO-004, REQ-HHD-004,
 * REQ-HST-002).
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

use DateTime;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Portal\PortalSubject;
use OCA\Keepiq\Service\Handover\HandoverAudit;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverNotices;
use OCA\Keepiq\Service\Handover\HandoverSealer;
use OCA\Keepiq\Service\Handover\PortalHandoverService;
use OCA\Keepiq\Service\Handover\PortalItemScope;
use OCA\Keepiq\Service\Handover\RotationRequestService;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Reveal and confirm.
 */
#[AllowMockObjectsWithoutExpectations]
class PortalHandoverServiceTest extends TestCase {
	private const ITEM = '5b0c8f3e-7a1d-4c2e-9f00-1234567890ab';
	private const CLIENT = 'client-zuiddrecht';

	/**
	 * Rows the conditional update still finds.
	 *
	 * @var integer
	 */
	private int $claimable = 1;

	/**
	 * Whether ICrypto can still unwrap.
	 *
	 * @var bool
	 */
	private bool $unwrappable = true;

	/**
	 * The audit writer.
	 *
	 * @var HandoverAudit&MockObject
	 */
	private HandoverAudit $audit;

	/**
	 * The expiry.
	 *
	 * @var HandoverExpiry&MockObject
	 */
	private HandoverExpiry $expiry;

	/**
	 * Every updateWhereStatus call: id, from, set.
	 *
	 * @var array<int, array{0: string, 1: array<int, string>, 2: array<string, mixed>}>
	 */
	private array $updates = [];

	/**
	 * Every staff notice: uid, subject, params, object id.
	 *
	 * @var array<int, array{0: string, 1: string, 2: array<string, string>, 3: string}>
	 */
	private array $staffed = [];

	/**
	 * The item.
	 *
	 * @var HandoverItem
	 */
	private HandoverItem $item;

	/**
	 * The handover.
	 *
	 * @var Handover
	 */
	private Handover $handover;

	/**
	 * Build a sealed item and its handover.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$key   = random_bytes(32);
		$nonce = random_bytes(12);
		$tag   = '';
		$out   = openssl_encrypt('{"fields":[{"label":"API-sleutel","value":"sk-live-1"}]}', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, 'keepiq-handover-v1|' . self::ITEM . '|' . self::CLIENT);

		$this->item = new HandoverItem();
		$this->item->setId(self::ITEM);
		$this->item->setHandoverId('handover-1');
		$this->item->setSecretId('secret-1');
		$this->item->setLabel('API-sleutel OpenRegister');
		$this->item->setStatus('sent');
		$this->item->setExpiresAt(new DateTime('+7 days'));
		$this->item->setCiphertext(base64_encode($out . $tag));
		$this->item->setNonce(base64_encode($nonce));
		$this->item->setWrappedKey('wrapped:' . base64_encode(base64_encode($key)));

		$this->handover = new Handover();
		$this->handover->setId('handover-1');
		$this->handover->setClientOrganisationId(self::CLIENT);
		$this->handover->setClientOrganisationName('Gemeente Zuiddrecht');
		$this->handover->setCreatedBy('noor');
		$this->handover->setConfirmationRequired(true);
		$this->handover->setRecipients((string)json_encode([['subjectRef' => 'portal:fatima', 'name' => 'Fatima el Idrissi'], ['subjectRef' => 'portal:joris', 'name' => 'Joris Smit']]));

		$this->audit  = $this->createMock(HandoverAudit::class);
		$this->expiry = $this->createMock(HandoverExpiry::class);
	}//end setUp()

	/**
	 * The service with fakes.
	 *
	 * @return PortalHandoverService
	 */
	private function service(): PortalHandoverService {
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('decrypt')->willReturnCallback(
			function (string $wrapped): string {
				if ($this->unwrappable === false) {
					throw new RuntimeException('HMAC does not match.');
				}

				return (string)base64_decode(substr($wrapped, 8));
			}
		);
		$scope = $this->createMock(PortalItemScope::class);
		$scope->method('find')->willReturnCallback(fn (): array => [$this->item, $this->handover]);
		$items = $this->createMock(HandoverItemMapper::class);
		$items->method('updateWhereStatus')->willReturnCallback(
			function (string $id, array $from, array $set): int {
				$this->updates[] = [$id, $from, $set];
				$claimed         = $this->claimable;
				$this->claimable = 0;
				return $claimed;
			}
		);

		$notices = $this->createMock(HandoverNotices::class);
		$notices->method('staff')->willReturnCallback(
			function (string $uid, string $subject, array $params, $object): void {
				$this->staffed[] = [$uid, $subject, $params, $object->id];
			}
		);

		return new PortalHandoverService(
			scope: $scope,
			items: $items,
			sealer: new HandoverSealer(crypto: $crypto),
			expiry: $this->expiry,
			audit: $this->audit,
			notices: $notices,
			rotation: $this->createStub(RotationRequestService::class),
		);
	}//end service()

	/**
	 * A subject.
	 *
	 * @param string $ref The subject ref
	 *
	 * @return PortalSubject
	 */
	private function subject(string $ref = 'portal:fatima'): PortalSubject {
		return new PortalSubject(subjectRef: $ref, clientOrganisationId: self::CLIENT, trust: 'substantial', name: 'Fatima el Idrissi');
	}//end subject()

	/**
	 * The first reveal gets the fields, with a 60 second hide-after.
	 *
	 * @return void
	 */
	public function testTheFirstRevealGetsTheFields(): void {
		$this->audit->expects($this->once())->method('item')->with(AuditEventTypes::HANDOVER_ITEM_REVEALED);
		$answer = $this->service()->reveal(subject: $this->subject(), itemId: self::ITEM);
		$this->assertSame([['label' => 'API-sleutel', 'value' => 'sk-live-1']], $answer['fields']);
		$this->assertSame(60, $answer['hideAfterSeconds']);
	}//end testTheFirstRevealGetsTheFields()

	/**
	 * A reveal answer carries the handover's note, signed by its sender, and the environment and item as the trail.
	 *
	 * @return void
	 */
	public function testARevealCarriesTheSendersNoteAndTheTrail(): void {
		$this->handover->setNote('  Alleen lezen op het register Zaken.  ');
		$this->handover->setCreatedByName('Noor de Vries');
		$this->handover->setEnvironmentLabel('Productie');
		$answer = $this->service()->reveal(subject: $this->subject(), itemId: self::ITEM);
		$this->assertSame(['author' => 'Noor de Vries', 'text' => 'Alleen lezen op het register Zaken.'], $answer['note']);
		$this->assertSame(['Productie', 'API-sleutel OpenRegister'], $answer['trail']);
	}//end testARevealCarriesTheSendersNoteAndTheTrail()

	/**
	 * Without a note there is no note, and an empty environment label drops out of the trail.
	 *
	 * @return void
	 */
	public function testARevealWithoutANoteOrEnvironmentLeavesThemOut(): void {
		$this->handover->setNote('   ');
		$answer = $this->service()->reveal(subject: $this->subject(), itemId: self::ITEM);
		$this->assertArrayNotHasKey('note', $answer);
		$this->assertSame(['API-sleutel OpenRegister'], $answer['trail']);
	}//end testARevealWithoutANoteOrEnvironmentLeavesThemOut()

	/**
	 * Without any label there is no trail at all.
	 *
	 * @return void
	 */
	public function testARevealWithoutLabelsHasNoTrail(): void {
		$this->item->setLabel('');
		$answer = $this->service()->reveal(subject: $this->subject(), itemId: self::ITEM);
		$this->assertArrayNotHasKey('trail', $answer);
	}//end testARevealWithoutLabelsHasNoTrail()

	/**
	 * A reveal claims the sent item for the subject, wipes the sealed material and tells the creator.
	 *
	 * @return void
	 */
	public function testARevealClaimsTheItemAndTellsTheCreator(): void {
		$answer = $this->service()->reveal(subject: $this->subject(), itemId: self::ITEM);

		$this->assertCount(1, $this->updates);
		[$id, $from, $set] = $this->updates[0];
		$this->assertSame(self::ITEM, $id);
		$this->assertSame(['sent'], $from);
		$this->assertSame('shown', $set['status']);
		$this->assertNull($set['ciphertext']);
		$this->assertNull($set['wrapped_key']);
		$this->assertNull($set['nonce']);
		$this->assertSame('portal:fatima', $set['revealed_by']);
		$this->assertSame('Fatima el Idrissi', $set['revealed_by_name']);
		$this->assertInstanceOf(DateTime::class, $set['revealed_at']);
		$this->assertSame($set['revealed_at']->format(DATE_ATOM), $answer['shownAt']);

		$this->assertSame(
			[['noor', 'handover_shown', ['label' => 'API-sleutel OpenRegister', 'client' => 'Gemeente Zuiddrecht', 'contact' => 'Fatima el Idrissi', 'at' => $answer['shownAt']], self::ITEM]],
			$this->staffed
		);
	}//end testARevealClaimsTheItemAndTellsTheCreator()

	/**
	 * Two reveals at the same moment: exactly one gets the fields.
	 *
	 * @return void
	 */
	public function testTwoRevealsAtOnceGiveOneAnswer(): void {
		$first  = $this->service();
		$answer = $first->reveal(subject: $this->subject(), itemId: self::ITEM);
		$this->assertNotEmpty($answer['fields']);

		try {
			$this->service()->reveal(subject: $this->subject(ref: 'portal:joris'), itemId: self::ITEM);
			$this->fail('The second reveal got an answer');
		} catch (HandoverException $refused) {
			$this->assertSame(404, $refused->getStatus());
			$this->assertSame('race', $refused->getCheck());
		}
	}//end testTwoRevealsAtOnceGiveOneAnswer()

	/**
	 * A shown item answers 404 to every later reveal.
	 *
	 * @return void
	 */
	public function testAShownItemIsNotFound(): void {
		$this->item->setStatus('shown');
		$this->expectException(HandoverException::class);
		$this->service()->reveal(subject: $this->subject(ref: 'portal:joris'), itemId: self::ITEM);
	}//end testAShownItemIsNotFound()

	/**
	 * An unopenable key expires the item with reason key_unavailable.
	 *
	 * @return void
	 */
	public function testAnUnopenableKeyExpiresTheItem(): void {
		$this->unwrappable = false;
		$this->audit->expects($this->once())->method('item')->with(AuditEventTypes::HANDOVER_ITEM_REVEAL_FAILED, $this->anything(), $this->anything(), ['check' => 'key_unavailable']);
		$this->expiry->expects($this->once())->method('expire')->with($this->anything(), $this->anything(), HandoverExpiry::REASON_KEY_UNAVAILABLE, $this->anything());

		try {
			$this->service()->reveal(subject: $this->subject(), itemId: self::ITEM);
			$this->fail('An unopenable item answered');
		} catch (HandoverException $refused) {
			$this->assertSame(404, $refused->getStatus());
		}
	}//end testAnUnopenableKeyExpiresTheItem()

	/**
	 * An item past its expiry is expired at access time and answers 404.
	 *
	 * @return void
	 */
	public function testAnItemPastItsExpiryIsExpiredAtAccess(): void {
		$this->item->setExpiresAt(new DateTime('-1 minute'));
		$this->expiry->expects($this->once())->method('expire')->with($this->anything(), $this->anything(), HandoverExpiry::REASON_UNSEEN, $this->anything());
		$this->expectException(HandoverException::class);
		$this->service()->reveal(subject: $this->subject(), itemId: self::ITEM);
	}//end testAnItemPastItsExpiryIsExpiredAtAccess()

	/**
	 * The recipient who revealed confirms; another recipient gets 404.
	 *
	 * @return void
	 */
	public function testOnlyTheRevealerConfirms(): void {
		$this->item->setStatus('shown');
		$this->item->setRevealedBy('portal:fatima');

		try {
			$this->service()->confirm(subject: $this->subject(ref: 'portal:joris'), itemId: self::ITEM, statement: true);
			$this->fail('Another recipient confirmed');
		} catch (HandoverException $refused) {
			$this->assertSame(404, $refused->getStatus());
		}

		$answer = $this->service()->confirm(subject: $this->subject(), itemId: self::ITEM, statement: true);
		$this->assertSame('confirmed', $answer['status']);
	}//end testOnlyTheRevealerConfirms()

	/**
	 * Without the statement nothing is confirmed; an expired item cannot be confirmed.
	 *
	 * @return void
	 */
	public function testConfirmNeedsTheStatementAndAShownItem(): void {
		$this->item->setStatus('shown');
		$this->item->setRevealedBy('portal:fatima');
		try {
			$this->service()->confirm(subject: $this->subject(), itemId: self::ITEM, statement: false);
			$this->fail('Confirmed without the statement');
		} catch (HandoverException $refused) {
			$this->assertSame(422, $refused->getStatus());
		}

		$this->item->setStatus('expired');
		$this->expectException(HandoverException::class);
		$this->service()->confirm(subject: $this->subject(), itemId: self::ITEM, statement: true);
	}//end testConfirmNeedsTheStatementAndAShownItem()
}//end class
