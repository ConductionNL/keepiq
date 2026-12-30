<?php

/**
 * Unit tests for PartnerRootRenewalOffers.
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

use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCA\Keepiq\Service\PartnerRootRenewalNotifier;
use OCA\Keepiq\Service\PartnerRootRenewalOffers;
use OCA\Keepiq\Service\PartnerRootRenewalVerifier;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * An offered root renewal is stored once, reminded about on 7, 5, 3 and 1 days left, and withdrawn when it ends.
 *
 * @covers \OCA\Keepiq\Service\PartnerRootRenewalOffers
 * @uses   \OCA\Keepiq\Db\FederationPartner
 * @uses   \OCA\Keepiq\Db\StringPrimaryKey
 */
#[AllowMockObjectsWithoutExpectations]
class PartnerRootRenewalOffersTest extends TestCase {

	private const NOW = '2026-12-29 12:00:00';

	/** @var FederationPartnerMapper&MockObject */
	private FederationPartnerMapper $mapper;

	/** @var PartnerRootRenewalNotifier&MockObject */
	private PartnerRootRenewalNotifier $admins;

	/**
	 * Fresh doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->mapper = $this->createMock(FederationPartnerMapper::class);
		$this->admins = $this->createMock(PartnerRootRenewalNotifier::class);
	}//end setUp()

	/**
	 * The service, with the clock at NOW.
	 *
	 * @return PartnerRootRenewalOffers
	 */
	private function offers(): PartnerRootRenewalOffers {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime(self::NOW));

		return new PartnerRootRenewalOffers(
			partnerMapper: $this->mapper,
			verifier: $this->createMock(PartnerRootRenewalVerifier::class),
			admins: $this->admins,
			time: $time,
		);
	}//end offers()

	/**
	 * A partner pinned to `old-root`, offering a renewal that ends the given number of seconds after NOW.
	 *
	 * @param int|null $endsInSeconds Seconds from NOW the window ends, or null for no offer
	 * @param int|null $reminded      The reminder already sent
	 *
	 * @return FederationPartner
	 */
	private function partner(?int $endsInSeconds, ?int $reminded=null): FederationPartner {
		$partner = new FederationPartner();
		$partner->setId('partner-1');
		$partner->setRootFingerprint('old-root');
		if ($endsInSeconds !== null) {
			$now = new DateTime(self::NOW);
			$partner->offerRenewal(
				fingerprint: 'new-root',
				verifiedAt: $now,
				windowEndsAt: (clone $now)->modify(sprintf('%+d seconds', $endsInSeconds))
			);
			$partner->setPendingRootReminded($reminded);
		}

		return $partner;
	}//end partner()

	/**
	 * A verified renewal for the given fingerprint ending the given number of days after NOW.
	 *
	 * @param string $fingerprint The renewed root
	 * @param int    $days        Days the window stays open
	 *
	 * @return array{fingerprint:string,windowEndsAt:DateTime}
	 */
	private function verified(string $fingerprint, int $days): array {
		return [
			'fingerprint' => $fingerprint,
			'windowEndsAt' => (new DateTime(self::NOW))->modify('+'.$days.' days'),
		];
	}//end verified()

	/**
	 * A new offer is stored, counted as the reminder its days left fall in, and announced to the administrators.
	 *
	 * @return void
	 */
	public function testOfferStoresTheRenewalAndNotifiesTheAdministrators(): void {
		$partner = $this->partner(endsInSeconds: null);
		$this->mapper->method('findById')->willReturn($partner);
		$this->mapper->expects($this->once())->method('update')->with($partner);
		$this->admins->expects($this->never())->method('dismiss');
		$this->admins->expects($this->once())->method('notifyAdmins')
			->with(PartnerRootRenewalOffers::SUBJECT_OFFERED, $partner, 30);

		$this->offers()->offer(partner: $partner, verified: $this->verified('new-root', 30));

		$this->assertSame('new-root', $partner->getPendingRootFingerprint());
		$this->assertNull($partner->getPendingRootReminded(), 'thirty days left falls in no reminder');
	}//end testOfferStoresTheRenewalAndNotifiesTheAdministrators()

	/**
	 * An offer made with five days left counts as the 5-day reminder, so no reminder repeats it.
	 *
	 * @return void
	 */
	public function testOfferWithFiveDaysLeftCountsAsTheFiveDayReminder(): void {
		$partner = $this->partner(endsInSeconds: null);
		$this->mapper->method('findById')->willReturn($partner);

		$this->offers()->offer(partner: $partner, verified: $this->verified('new-root', 5));

		$this->assertSame(5, $partner->getPendingRootReminded());
	}//end testOfferWithFiveDaysLeftCountsAsTheFiveDayReminder()

	/**
	 * A different renewal replacing an earlier offer dismisses the earlier notifications first.
	 *
	 * @return void
	 */
	public function testOfferReplacingAnEarlierOfferDismissesItsNotifications(): void {
		$partner = $this->partner(endsInSeconds: 10 * 86400);
		$this->mapper->method('findById')->willReturn($partner);
		$this->admins->expects($this->once())->method('dismiss')->with('partner-1');
		$this->admins->expects($this->once())->method('notifyAdmins');

		$this->offers()->offer(partner: $partner, verified: $this->verified('newer-root', 30));

		$this->assertSame('newer-root', $partner->getPendingRootFingerprint());
	}//end testOfferReplacingAnEarlierOfferDismissesItsNotifications()

	/**
	 * The same renewal offered again changes nothing and tells no one.
	 *
	 * @return void
	 */
	public function testOfferOfTheRenewalAlreadyOfferedDoesNothing(): void {
		$partner = $this->partner(endsInSeconds: 30 * 86400);
		$this->mapper->method('findById')->willReturn($partner);
		$this->mapper->expects($this->never())->method('update');
		$this->admins->expects($this->never())->method('notifyAdmins');

		$this->offers()->offer(partner: $partner, verified: $this->verified('new-root', 30));
	}//end testOfferOfTheRenewalAlreadyOfferedDoesNothing()

	/**
	 * A partner re-pinned since the check read it gets no offer.
	 *
	 * @return void
	 */
	public function testOfferForAPartnerRepinnedMeanwhileDoesNothing(): void {
		$read = $this->partner(endsInSeconds: null);
		$current = $this->partner(endsInSeconds: null);
		$current->setRootFingerprint('re-pinned-root');
		$this->mapper->method('findById')->willReturn($current);
		$this->mapper->expects($this->never())->method('update');
		$this->admins->expects($this->never())->method('notifyAdmins');

		$this->offers()->offer(partner: $read, verified: $this->verified('new-root', 30));

		$this->assertNull($current->getPendingRootFingerprint());
	}//end testOfferForAPartnerRepinnedMeanwhileDoesNothing()

	/**
	 * A partner that is gone when the offer is stored gets no offer.
	 *
	 * @return void
	 */
	public function testOfferForAPartnerThatIsGoneDoesNothing(): void {
		$this->mapper->method('findById')->willThrowException(new DoesNotExistException(''));
		$this->mapper->expects($this->never())->method('update');
		$this->admins->expects($this->never())->method('notifyAdmins');

		$this->offers()->offer(partner: $this->partner(endsInSeconds: null), verified: $this->verified('new-root', 30));
	}//end testOfferForAPartnerThatIsGoneDoesNothing()

	/**
	 * Withdrawing clears the offer and its notifications; with no offer it does nothing.
	 *
	 * @return void
	 */
	public function testWithdrawClearsAnOfferAndIgnoresAPartnerWithoutOne(): void {
		$offering = $this->partner(endsInSeconds: 3 * 86400);
		$this->mapper->expects($this->once())->method('update')->with($offering);
		$this->admins->expects($this->once())->method('dismiss')->with('partner-1');

		$this->offers()->withdraw(partner: $offering);
		$this->offers()->withdraw(partner: $this->partner(endsInSeconds: null));

		$this->assertNull($offering->getPendingRootFingerprint());
	}//end testWithdrawClearsAnOfferAndIgnoresAPartnerWithoutOne()

	/**
	 * Only the offered renewal is acceptable, its fingerprint is compared trimmed and lower-cased, and an ended
	 * window is refused.
	 *
	 * @return void
	 */
	public function testOfferedByAcceptsOnlyTheOfferedFingerprintWithinItsWindow(): void {
		$partner = $this->partner(endsInSeconds: 86400);
		$this->mapper->method('findById')->willReturn($partner);

		$this->assertSame($partner, $this->offers()->offeredBy(id: 'partner-1', fingerprint: "  NEW-ROOT \n"));

		$this->expectException(InvalidArgumentException::class);
		$this->offers()->offeredBy(id: 'partner-1', fingerprint: 'other-root');
	}//end testOfferedByAcceptsOnlyTheOfferedFingerprintWithinItsWindow()

	/**
	 * A renewal whose window ended is no longer offered.
	 *
	 * @return void
	 */
	public function testOfferedByRefusesARenewalWhoseWindowEnded(): void {
		$this->mapper->method('findById')->willReturn($this->partner(endsInSeconds: -60));

		$this->expectException(InvalidArgumentException::class);
		$this->offers()->offeredBy(id: 'partner-1', fingerprint: 'new-root');
	}//end testOfferedByRefusesARenewalWhoseWindowEnded()

	/**
	 * Whether an announcement names a new root: not the pinned one and not the one already offered.
	 *
	 * @return void
	 */
	public function testAnnouncesNewRootIgnoresThePinnedAndTheAlreadyOfferedRoot(): void {
		$partner = $this->partner(endsInSeconds: 86400);
		$verifier = $this->createMock(PartnerRootRenewalVerifier::class);
		$verifier->method('announcedFingerprint')->willReturnOnConsecutiveCalls('brand-new', 'old-root', 'new-root', null);
		$time = $this->createMock(ITimeFactory::class);
		$offers = new PartnerRootRenewalOffers($this->mapper, $verifier, $this->admins, $time);

		$this->assertTrue($offers->announcesNewRoot(partner: $partner, announcement: []));
		$this->assertFalse($offers->announcesNewRoot(partner: $partner, announcement: []), 'the pinned root');
		$this->assertFalse($offers->announcesNewRoot(partner: $partner, announcement: []), 'the offered root');
		$this->assertFalse($offers->announcesNewRoot(partner: $partner, announcement: []), 'no readable root');
	}//end testAnnouncesNewRootIgnoresThePinnedAndTheAlreadyOfferedRoot()

	/**
	 * The hourly pass withdraws an ended window and reminds, once each, on the days 7, 5, 3 and 1.
	 *
	 * @return void
	 */
	public function testRemindAndExpireWithdrawsEndedWindowsAndRemindsOncePerThreshold(): void {
		$ended = $this->partner(endsInSeconds: -1);
		$sixDays = $this->partner(endsInSeconds: 6 * 86400 - 3600);
		$alreadyReminded = $this->partner(endsInSeconds: 6 * 86400 - 3600, reminded: 7);
		$twentyDays = $this->partner(endsInSeconds: 20 * 86400);
		$this->mapper->method('findWithOfferedRenewal')
			->willReturn([$ended, $sixDays, $alreadyReminded, $twentyDays]);
		$this->mapper->expects($this->exactly(2))->method('update');
		$this->admins->expects($this->once())->method('dismiss');
		$this->admins->expects($this->once())->method('notifyAdmins')
			->with(PartnerRootRenewalOffers::SUBJECT_REMINDER, $sixDays, 6);

		$this->offers()->remindAndExpire(now: new DateTime(self::NOW));

		$this->assertNull($ended->getPendingRootFingerprint());
		$this->assertSame(7, $sixDays->getPendingRootReminded());
		$this->assertSame(7, $alreadyReminded->getPendingRootReminded());
		$this->assertNull($twentyDays->getPendingRootReminded());
	}//end testRemindAndExpireWithdrawsEndedWindowsAndRemindsOncePerThreshold()

	/**
	 * A reminder moves to the next, nearer threshold when the window closes in.
	 *
	 * @return void
	 */
	public function testRemindAndExpireRemindsAgainAtTheNextThreshold(): void {
		$partner = $this->partner(endsInSeconds: 3 * 86400 - 3600, reminded: 5);
		$this->mapper->method('findWithOfferedRenewal')->willReturn([$partner]);
		$this->admins->expects($this->once())->method('notifyAdmins')
			->with(PartnerRootRenewalOffers::SUBJECT_REMINDER, $partner, 3);

		$this->offers()->remindAndExpire(now: new DateTime(self::NOW));

		$this->assertSame(3, $partner->getPendingRootReminded());
	}//end testRemindAndExpireRemindsAgainAtTheNextThreshold()
}//end class
