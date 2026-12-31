<?php

/**
 * Unit tests for ShareRestrictionRules: reading use-only and end-date options from a request, and
 * combining every grant that reaches one copy.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/expiring-shares/spec.md
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Keepiq\Service\ShareRestriction;
use OCA\Keepiq\Service\ShareRestrictionRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Keepiq\Service\ShareRestrictionRules
 */
class ShareRestrictionRulesTest extends TestCase {

	private ShareRestrictionRules $rules;

	private DateTime $now;

	protected function setUp(): void {
		$this->rules = new ShareRestrictionRules();
		$this->now   = new DateTime('2026-12-29T10:00:00+00:00');
	}//end setUp()

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function truthyFlags(): array {
		return [
			'true'   => [true],
			'one'    => [1],
			'"1"'    => ['1'],
			'"true"' => ['true'],
		];
	}//end truthyFlags()

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function falsyFlags(): array {
		return [
			'null'    => [null],
			'false'   => [false],
			'zero'    => [0],
			'"false"' => ['false'],
			'"yes"'   => ['yes'],
		];
	}//end falsyFlags()

	#[DataProvider('truthyFlags')]
	public function testTruthyFlagsMakeTheShareUseOnly(mixed $flag): void {
		$restriction = $this->rules->fromRequest(useOnly: $flag, expiresAt: null, now: $this->now);

		$this->assertTrue($restriction->useOnly);
		$this->assertNull($restriction->expiresAt);
	}//end testTruthyFlagsMakeTheShareUseOnly()

	#[DataProvider('falsyFlags')]
	public function testOtherValuesLeaveTheShareUnrestricted(mixed $flag): void {
		$restriction = $this->rules->fromRequest(useOnly: $flag, expiresAt: '', now: $this->now);

		$this->assertFalse($restriction->useOnly);
		$this->assertNull($restriction->expiresAt);
		$this->assertFalse($restriction->isRestricted());
	}//end testOtherValuesLeaveTheShareUnrestricted()

	public function testAFutureEndDateIsKeptInUtc(): void {
		$restriction = $this->rules->fromRequest(
			useOnly: false,
			expiresAt: '2027-01-01T12:00:00+02:00',
			now: $this->now
		);

		$this->assertNotNull($restriction->expiresAt);
		$this->assertSame('2027-01-01T10:00:00+00:00', $restriction->expiresAt->format(DATE_ATOM));
		$this->assertTrue($restriction->isRestricted());
	}//end testAFutureEndDateIsKeptInUtc()

	public function testAnEndDateThatIsNotAStringIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('expiresAt must be a date');

		$this->rules->fromRequest(useOnly: false, expiresAt: 20270101, now: $this->now);
	}//end testAnEndDateThatIsNotAStringIsRefused()

	public function testAnUnreadableEndDateIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('expiresAt must be a date');

		$this->rules->fromRequest(useOnly: false, expiresAt: 'not a date', now: $this->now);
	}//end testAnUnreadableEndDateIsRefused()

	public function testAnEndDateInThePastIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The end date must be in the future');

		$this->rules->fromRequest(useOnly: false, expiresAt: '2026-12-01T00:00:00+00:00', now: $this->now);
	}//end testAnEndDateInThePastIsRefused()

	public function testAnEndDateEqualToNowIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);

		$this->rules->fromRequest(useOnly: true, expiresAt: '2026-12-29T10:00:00+00:00', now: $this->now);
	}//end testAnEndDateEqualToNowIsRefused()

	public function testNoGrantsGiveAnUnrestrictedResult(): void {
		$combined = $this->rules->combine(grants: []);

		$this->assertFalse($combined->useOnly);
		$this->assertNull($combined->expiresAt);
	}//end testNoGrantsGiveAnUnrestrictedResult()

	public function testACopyIsUseOnlyOnlyWhenEveryGrantIs(): void {
		$both  = $this->rules->combine(grants: [new ShareRestriction(useOnly: true), new ShareRestriction(useOnly: true)]);
		$mixed = $this->rules->combine(grants: [new ShareRestriction(useOnly: true), new ShareRestriction(useOnly: false)]);

		$this->assertTrue($both->useOnly);
		$this->assertFalse($mixed->useOnly);
	}//end testACopyIsUseOnlyOnlyWhenEveryGrantIs()

	public function testAccessEndsAtTheLatestEndDate(): void {
		$early = new DateTime('2027-01-01T00:00:00', new DateTimeZone('UTC'));
		$late  = new DateTime('2027-06-01T00:00:00', new DateTimeZone('UTC'));

		$combined = $this->rules->combine(
			grants: [
				new ShareRestriction(expiresAt: $early),
				new ShareRestriction(expiresAt: $late),
				new ShareRestriction(expiresAt: $early),
			]
		);

		$this->assertSame($late, $combined->expiresAt);
	}//end testAccessEndsAtTheLatestEndDate()

	public function testAGrantWithoutAnEndDateWins(): void {
		$end = new DateTime('2027-01-01T00:00:00', new DateTimeZone('UTC'));

		$combined = $this->rules->combine(
			grants: [new ShareRestriction(expiresAt: $end), new ShareRestriction(), new ShareRestriction(expiresAt: $end)]
		);

		$this->assertNull($combined->expiresAt);
	}//end testAGrantWithoutAnEndDateWins()

	public function testASingleGrantIsReturnedAsItIs(): void {
		$end = new DateTime('2027-01-01T00:00:00', new DateTimeZone('UTC'));

		$combined = $this->rules->combine(grants: [new ShareRestriction(useOnly: true, expiresAt: $end)]);

		$this->assertTrue($combined->useOnly);
		$this->assertSame($end, $combined->expiresAt);
	}//end testASingleGrantIsReturnedAsItIs()
}//end class
