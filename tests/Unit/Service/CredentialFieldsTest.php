<?php

/**
 * Unit tests for CredentialFields.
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
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Service\CredentialFields;
use OCA\Keepiq\Service\FederatedValueFields;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Change times, the compromise rule and copy mirroring for a secret's credentials.
 *
 * @spec openspec/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
 */
#[CoversClass(CredentialFields::class)]
#[UsesClass(Secret::class)]
#[UsesClass(FederatedValueFields::class)]
class CredentialFieldsTest extends TestCase {

	/**
	 * The class under test.
	 *
	 * @var CredentialFields
	 */
	private CredentialFields $fields;

	/**
	 * Set up the class under test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->fields = new CredentialFields();
	}//end setUp()

	/**
	 * A secret with the given ciphertexts and change times.
	 *
	 * @param array<string,mixed> $values Property => value, set through the entity's setters
	 *
	 * @return Secret
	 */
	private static function secret(array $values = []): Secret {
		$secret = new Secret();
		foreach ($values as $property => $value) {
			$secret->{'set' . ucfirst($property)}($value);
		}

		return $secret;
	}//end secret()

	/**
	 * A time on the given day of January 2026.
	 *
	 * @param int $day The day
	 *
	 * @return DateTime
	 */
	private static function day(int $day): DateTime {
		return new DateTime(sprintf('2026-01-%02d 12:00:00', $day));
	}//end day()

	/**
	 * The latest of the three change times wins, whichever credential holds it.
	 *
	 * @return void
	 */
	public function testTheLastChangeIsTheLatestOfTheThreeTimes(): void {
		$secret = self::secret(['keyUpdatedAt' => self::day(3), 'totpUpdatedAt' => self::day(9), 'passkeysUpdatedAt' => self::day(5)]);

		$this->assertEquals(self::day(9), $this->fields->lastChangedAt($secret));
		$this->assertNull($this->fields->lastChangedAt(self::secret()));
		$this->assertEquals(self::day(4), $this->fields->lastChangedAt(self::secret(['passkeysUpdatedAt' => self::day(4)])));
		$this->assertEquals(self::day(6), $this->fields->lastChangedAt(self::secret(['keyUpdatedAt' => self::day(6), 'passkeysUpdatedAt' => self::day(2)])));
	}//end testTheLastChangeIsTheLatestOfTheThreeTimes()

	/**
	 * A compromise snapshots the latest change; any other reason snapshots the key's time alone.
	 *
	 * @return void
	 */
	public function testTheProofTimeDependsOnTheReason(): void {
		$secret = self::secret(['keyUpdatedAt' => self::day(3), 'totpUpdatedAt' => self::day(9)]);

		$this->assertEquals(self::day(9), $this->fields->rotationProofAt($secret, 'suite_compromise'));
		$this->assertEquals(self::day(3), $this->fields->rotationProofAt($secret, 'user_flagged'));
	}//end testTheProofTimeDependsOnTheReason()

	/**
	 * Any other reason is proven by a key change after the snapshot, or by any key time when there was no snapshot.
	 *
	 * @return void
	 */
	public function testAPasswordReasonNeedsTheKeyToAdvance(): void {
		$secret = self::secret(['keyUpdatedAt' => self::day(5)]);

		$this->assertTrue($this->fields->provesRotation($secret, 'user_flagged', self::day(4)));
		$this->assertFalse($this->fields->provesRotation($secret, 'user_flagged', self::day(5)));
		$this->assertFalse($this->fields->provesRotation($secret, 'user_flagged', self::day(6)));
		$this->assertTrue($this->fields->provesRotation($secret, 'policy_expiry', null));
		$this->assertFalse($this->fields->provesRotation(self::secret(), 'policy_expiry', null));
	}//end testAPasswordReasonNeedsTheKeyToAdvance()

	/**
	 * A compromise is proven only when every credential the secret still holds changed after the snapshot.
	 *
	 * @return void
	 */
	public function testACompromiseNeedsEveryHeldCredentialToChange(): void {
		$all = self::secret([
			'key' => 'k', 'totp' => 't', 'passkeys' => 'p',
			'keyUpdatedAt' => self::day(8), 'totpUpdatedAt' => self::day(8), 'passkeysUpdatedAt' => self::day(8),
		]);
		$this->assertTrue($this->fields->provesRotation($all, 'suite_compromise', self::day(5)));

		$oneStale = self::secret([
			'key' => 'k', 'totp' => 't',
			'keyUpdatedAt' => self::day(8), 'totpUpdatedAt' => self::day(2),
		]);
		$this->assertFalse($this->fields->provesRotation($oneStale, 'suite_compromise', self::day(5)));

		$noTime = self::secret(['key' => 'k', 'keyUpdatedAt' => null]);
		$this->assertFalse($this->fields->provesRotation($noTime, 'suite_compromise', null), 'A held credential without a change time reads as exposed.');

		$totpNotHeld = self::secret(['key' => 'k', 'keyUpdatedAt' => self::day(8), 'totpUpdatedAt' => self::day(1)]);
		$this->assertTrue($this->fields->provesRotation($totpNotHeld, 'suite_compromise', self::day(5)), 'A credential the secret no longer holds is not asked for.');
	}//end testACompromiseNeedsEveryHeldCredentialToChange()

	/**
	 * Only the fields whose ciphertext differs are reported as changed; the same text reads as unchanged.
	 *
	 * @return void
	 */
	public function testUnchangedNamesTheFieldsLeftAsTheyWere(): void {
		$before = self::secret(['totp' => 'T1', 'passkeys' => 'P1']);

		$this->assertSame(['totp', 'passkeys'], $this->fields->unchanged(self::secret(['totp' => 'T1', 'passkeys' => 'P1']), $before));
		$this->assertSame(['passkeys'], $this->fields->unchanged(self::secret(['totp' => 'T2', 'passkeys' => 'P1']), $before));
		$this->assertSame([], $this->fields->unchanged(self::secret(['totp' => 'T2', 'passkeys' => null]), $before));
	}//end testUnchangedNamesTheFieldsLeftAsTheyWere()

	/**
	 * A write stamps the change time of the totp or passkeys it changed, and only of those.
	 *
	 * @return void
	 */
	public function testAWriteStampsOnlyTheChangedCredentials(): void {
		$now = self::day(20);
		$before = self::secret(['totp' => 'T1', 'passkeys' => 'P1', 'totpUpdatedAt' => self::day(1), 'passkeysUpdatedAt' => self::day(1)]);
		$after = self::secret(['totp' => 'T2', 'passkeys' => 'P1', 'totpUpdatedAt' => self::day(1), 'passkeysUpdatedAt' => self::day(1)]);

		$this->fields->stampChanges($after, $before, $now);

		$this->assertEquals($now, $after->getTotpUpdatedAt());
		$this->assertNotSame($now, $after->getTotpUpdatedAt(), 'The stamp is a copy of the write time.');
		$this->assertEquals(self::day(1), $after->getPasskeysUpdatedAt());
	}//end testAWriteStampsOnlyTheChangedCredentials()

	/**
	 * A restore on a row that is not flagged gives a changed key the time of the restore and clears changed totp and passkeys times.
	 *
	 * @return void
	 */
	public function testARestoreOnAnUnflaggedRowStampsTheKey(): void {
		$now = self::day(20);
		$before = self::secret(['key' => 'K1', 'totp' => 'T1', 'passkeys' => 'P1', 'totpUpdatedAt' => self::day(1), 'passkeysUpdatedAt' => self::day(1)]);
		$after = self::secret(['key' => 'K0', 'totp' => 'T0', 'passkeys' => 'P1', 'totpUpdatedAt' => self::day(1), 'passkeysUpdatedAt' => self::day(1)]);

		$this->fields->stampRestore($after, $before, $now);

		$this->assertEquals($now, $after->getKeyUpdatedAt());
		$this->assertNull($after->getTotpUpdatedAt());
		$this->assertEquals(self::day(1), $after->getPasskeysUpdatedAt());
	}//end testARestoreOnAnUnflaggedRowStampsTheKey()

	/**
	 * A restore on a flagged row gives the restored key no change time, so it reads as exposed;
	 * an open compromise flag counts as flagged even when the warning is gone.
	 *
	 * @return void
	 */
	public function testARestoreOnAFlaggedRowLeavesTheKeyWithoutATime(): void {
		$before = self::secret(['key' => 'K1', 'possiblyCompromisedAt' => self::day(2)]);
		$after = self::secret(['key' => 'K0', 'keyUpdatedAt' => self::day(1)]);
		$this->fields->stampRestore($after, $before, self::day(20));
		$this->assertNull($after->getKeyUpdatedAt());

		$beforeFlagOnly = self::secret(['key' => 'K1']);
		$afterFlagOnly = self::secret(['key' => 'K0', 'keyUpdatedAt' => self::day(1)]);
		$this->fields->stampRestore($afterFlagOnly, $beforeFlagOnly, self::day(20), true);
		$this->assertNull($afterFlagOnly->getKeyUpdatedAt());

		$sameKey = self::secret(['key' => 'K1', 'keyUpdatedAt' => self::day(1)]);
		$this->fields->stampRestore($sameKey, self::secret(['key' => 'K1']), self::day(20));
		$this->assertEquals(self::day(1), $sameKey->getKeyUpdatedAt(), 'A key the restore leaves alone keeps its time.');
	}//end testARestoreOnAFlaggedRowLeavesTheKeyWithoutATime()

	/**
	 * A write answers the warning when it replaces a credential and leaves none of the three exposed.
	 *
	 * @return void
	 */
	public function testAWriteAnswersTheWarningWhenNothingStaysExposed(): void {
		$flagged = self::day(10);
		$before = self::secret(['key' => 'K1', 'totp' => 'T1', 'possiblyCompromisedAt' => $flagged]);

		$allReplaced = self::secret(['key' => 'K2', 'totp' => 'T2', 'keyUpdatedAt' => self::day(11), 'totpUpdatedAt' => self::day(11)]);
		$this->assertTrue($this->fields->answersCompromiseWarning($allReplaced, $before));

		$totpKept = self::secret(['key' => 'K2', 'totp' => 'T1', 'keyUpdatedAt' => self::day(11), 'totpUpdatedAt' => self::day(3)]);
		$this->assertFalse($this->fields->answersCompromiseWarning($totpKept, $before), 'A kept credential that predates the warning stays exposed.');

		$nothingChanged = self::secret(['key' => 'K1', 'totp' => 'T1', 'keyUpdatedAt' => self::day(11), 'totpUpdatedAt' => self::day(11)]);
		$this->assertFalse($this->fields->answersCompromiseWarning($nothingChanged, $before), 'Nothing was replaced.');

		$unflagged = self::secret(['key' => 'K1']);
		$this->assertFalse($this->fields->answersCompromiseWarning(self::secret(['key' => 'K2']), $unflagged), 'There is no warning to answer.');
	}//end testAWriteAnswersTheWarningWhenNothingStaysExposed()

	/**
	 * A field written back from a version does not count as replaced, so a restore alone does not answer the warning.
	 *
	 * @return void
	 */
	public function testARestoredFieldDoesNotAnswerTheWarning(): void {
		$before = self::secret(['key' => 'K1', 'possiblyCompromisedAt' => self::day(10)]);
		$after = self::secret(['key' => 'K0', 'keyUpdatedAt' => self::day(11)]);

		$this->assertTrue($this->fields->answersCompromiseWarning($after, $before));
		$this->assertFalse($this->fields->answersCompromiseWarning($after, $before, ['key']));
	}//end testARestoredFieldDoesNotAnswerTheWarning()

	/**
	 * A copy that holds a credential the source lacks, or lacks one the source holds, does not mirror it.
	 *
	 * @return void
	 */
	public function testACopyThatDiffersInHoldingACredentialIsNotMirrored(): void {
		$source = self::secret(['totp' => 'T1']);

		$this->assertSame([], $this->fields->notMirrored($source, ['totp' => 'other-ciphertext']), 'Both hold a totp: mirrored.');
		$this->assertSame(['totp'], $this->fields->notMirrored($source, []), 'The copy lacks the totp the source holds.');
		$this->assertSame(['totp'], $this->fields->notMirrored($source, ['totp' => '']));
		$this->assertSame(['passkeys'], $this->fields->notMirrored($source, ['totp' => 'T1', 'passkeys' => 'P9']), 'The copy carries passkeys the source does not hold.');
	}//end testACopyThatDiffersInHoldingACredentialIsNotMirrored()
}//end class
