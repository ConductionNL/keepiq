<?php

/**
 * Unit tests for the credential change tracking of a secret.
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
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Service\CredentialFields;
use PHPUnit\Framework\TestCase;

/**
 * Covers which credential changes prove a rotation, how change times are stamped and when a
 * compromise warning counts as answered.
 */
class CredentialFieldsTest extends TestCase {

	private CredentialFields $fields;

	/**
	 * Create the class under test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->fields = new CredentialFields();
	}//end setUp()

	/**
	 * Build a secret with the given credentials and change times.
	 *
	 * @param array<string,mixed> $values Setter values keyed by field name.
	 *
	 * @return Secret
	 */
	private function secret(array $values = []): Secret {
		$secret = new Secret();
		foreach ($values as $field => $value) {
			$secret->{'set' . ucfirst($field)}($value);
		}

		return $secret;
	}//end secret()

	/**
	 * A plain rotation is proven by the key's own change time.
	 *
	 * @return void
	 */
	public function testPlainRotationReadsTheKeyChangeTime(): void {
		$keyAt = new DateTime('2026-12-01');
		$secret = $this->secret(['keyUpdatedAt' => $keyAt, 'totpUpdatedAt' => new DateTime('2026-12-20')]);

		$this->assertSame($keyAt, $this->fields->rotationProofAt(secret: $secret, reason: 'scheduled'));
	}//end testPlainRotationReadsTheKeyChangeTime()

	/**
	 * A compromise is proven by the latest change among all credentials.
	 *
	 * @return void
	 */
	public function testCompromiseRotationReadsTheLatestChange(): void {
		$latest = new DateTime('2026-12-20');
		$secret = $this->secret(['keyUpdatedAt' => new DateTime('2026-12-01'), 'totpUpdatedAt' => $latest]);

		$this->assertSame($latest, $this->fields->rotationProofAt(secret: $secret, reason: 'suite_compromise'));
		$this->assertNull($this->fields->lastChangedAt(secret: $this->secret()));
	}//end testCompromiseRotationReadsTheLatestChange()

	/**
	 * A plain rotation needs a key changed after the freeze, or any change when nothing froze.
	 *
	 * @return void
	 */
	public function testPlainRotationNeedsAKeyChangedAfterTheFreeze(): void {
		$frozen = new DateTime('2026-12-10');
		$after = $this->secret(['keyUpdatedAt' => new DateTime('2026-12-15')]);
		$before = $this->secret(['keyUpdatedAt' => new DateTime('2026-12-05')]);

		$this->assertTrue($this->fields->provesRotation(secret: $after, reason: 'scheduled', frozen: $frozen));
		$this->assertFalse($this->fields->provesRotation(secret: $before, reason: 'scheduled', frozen: $frozen));
		$this->assertTrue($this->fields->provesRotation(secret: $before, reason: 'scheduled', frozen: null));
		$this->assertFalse($this->fields->provesRotation(secret: $this->secret(), reason: 'scheduled', frozen: null));
	}//end testPlainRotationNeedsAKeyChangedAfterTheFreeze()

	/**
	 * A compromise needs every stored credential changed after the freeze; empty ones do not count.
	 *
	 * @return void
	 */
	public function testCompromiseNeedsEveryStoredCredentialChanged(): void {
		$frozen = new DateTime('2026-12-10');
		$late = new DateTime('2026-12-15');
		$early = new DateTime('2026-12-05');

		$allNew = $this->secret(['key' => 'k', 'keyUpdatedAt' => $late, 'totp' => 't', 'totpUpdatedAt' => $late]);
		$totpStale = $this->secret(['key' => 'k', 'keyUpdatedAt' => $late, 'totp' => 't', 'totpUpdatedAt' => $early]);
		$totpNeverStamped = $this->secret(['key' => 'k', 'keyUpdatedAt' => $late, 'totp' => 't']);

		$this->assertTrue($this->fields->provesRotation(secret: $allNew, reason: 'suite_compromise', frozen: $frozen));
		$this->assertFalse($this->fields->provesRotation(secret: $totpStale, reason: 'suite_compromise', frozen: $frozen));
		$this->assertFalse($this->fields->provesRotation(secret: $totpNeverStamped, reason: 'suite_compromise', frozen: $frozen));
	}//end testCompromiseNeedsEveryStoredCredentialChanged()

	/**
	 * Only the credentials that actually changed get a fresh time on an edit.
	 *
	 * @return void
	 */
	public function testStampChangesStampsOnlyChangedCredentials(): void {
		$now = new DateTime('2026-12-29 10:00:00');
		$before = $this->secret(['totp' => 'old', 'passkeys' => 'same']);
		$after = $this->secret(['totp' => 'new', 'passkeys' => 'same']);

		$this->fields->stampChanges(after: $after, before: $before, now: $now);

		$this->assertEquals($now, $after->getTotpUpdatedAt());
		$this->assertNotSame($now, $after->getTotpUpdatedAt());
		$this->assertNull($after->getPasskeysUpdatedAt());
	}//end testStampChangesStampsOnlyChangedCredentials()

	/**
	 * A restored key is stamped, unless the row is flagged, when it reads as exposed.
	 *
	 * @return void
	 */
	public function testStampRestoreLeavesAFlaggedRestoredKeyExposed(): void {
		$now = new DateTime('2026-12-29 10:00:00');

		$plainBefore = $this->secret(['key' => 'old']);
		$plainAfter = $this->secret(['key' => 'restored']);
		$this->fields->stampRestore(after: $plainAfter, before: $plainBefore, now: $now);
		$this->assertEquals($now, $plainAfter->getKeyUpdatedAt());

		$flaggedBefore = $this->secret(['key' => 'old', 'possiblyCompromisedAt' => new DateTime('2026-12-01')]);
		$flaggedAfter = $this->secret(['key' => 'restored', 'keyUpdatedAt' => new DateTime('2026-12-02')]);
		$this->fields->stampRestore(after: $flaggedAfter, before: $flaggedBefore, now: $now);
		$this->assertNull($flaggedAfter->getKeyUpdatedAt());

		$openFlagBefore = $this->secret(['key' => 'old']);
		$openFlagAfter = $this->secret(['key' => 'restored']);
		$this->fields->stampRestore(after: $openFlagAfter, before: $openFlagBefore, now: $now, compromiseFlagOpen: true);
		$this->assertNull($openFlagAfter->getKeyUpdatedAt());
	}//end testStampRestoreLeavesAFlaggedRestoredKeyExposed()

	/**
	 * A restore clears the time of a changed totp or passkey set instead of stamping it.
	 *
	 * @return void
	 */
	public function testStampRestoreClearsChangedSecondFactors(): void {
		$now = new DateTime('2026-12-29 10:00:00');
		$before = $this->secret(['totp' => 'old', 'passkeys' => 'same']);
		$after = $this->secret(['totp' => 'back', 'totpUpdatedAt' => new DateTime('2026-12-02'), 'passkeys' => 'same', 'passkeysUpdatedAt' => new DateTime('2026-12-03')]);

		$this->fields->stampRestore(after: $after, before: $before, now: $now);

		$this->assertNull($after->getTotpUpdatedAt());
		$this->assertNotNull($after->getPasskeysUpdatedAt());
	}//end testStampRestoreClearsChangedSecondFactors()

	/**
	 * The unchanged list names the second factors whose value is the same.
	 *
	 * @return void
	 */
	public function testUnchangedListsTheSameSecondFactors(): void {
		$before = $this->secret(['totp' => 'a', 'passkeys' => 'b']);
		$after = $this->secret(['totp' => 'a', 'passkeys' => 'c']);

		$this->assertSame(['totp'], $this->fields->unchanged(after: $after, before: $before));
	}//end testUnchangedListsTheSameSecondFactors()

	/**
	 * A compromise warning is answered only when something was replaced and what is left was changed after the flag.
	 *
	 * @return void
	 */
	public function testAnswersCompromiseWarning(): void {
		$flag = new DateTime('2026-12-10');
		$late = new DateTime('2026-12-15');
		$before = $this->secret(['key' => 'old', 'totp' => 't', 'totpUpdatedAt' => $late, 'possiblyCompromisedAt' => $flag]);

		$replaced = $this->secret(['key' => 'new', 'keyUpdatedAt' => $late, 'totp' => 't', 'totpUpdatedAt' => $late]);
		$this->assertTrue($this->fields->answersCompromiseWarning(after: $replaced, before: $before));

		$unflagged = $this->secret(['key' => 'old']);
		$this->assertFalse($this->fields->answersCompromiseWarning(after: $replaced, before: $unflagged));

		$nothingReplaced = $this->secret(['key' => 'old', 'keyUpdatedAt' => $late, 'totp' => 't', 'totpUpdatedAt' => $late]);
		$this->assertFalse($this->fields->answersCompromiseWarning(after: $nothingReplaced, before: $before));

		$staleLeftover = $this->secret(['key' => 'new', 'keyUpdatedAt' => $late, 'totp' => 't', 'totpUpdatedAt' => new DateTime('2026-12-05')]);
		$this->assertFalse($this->fields->answersCompromiseWarning(after: $staleLeftover, before: $before));
	}//end testAnswersCompromiseWarning()

	/**
	 * A restored credential is not counted as replaced.
	 *
	 * @return void
	 */
	public function testRestoredCredentialIsNotAReplacement(): void {
		$flag = new DateTime('2026-12-10');
		$late = new DateTime('2026-12-15');
		$before = $this->secret(['key' => 'old', 'possiblyCompromisedAt' => $flag]);
		$after = $this->secret(['key' => 'new', 'keyUpdatedAt' => $late]);

		$this->assertTrue($this->fields->answersCompromiseWarning(after: $after, before: $before));
		$this->assertFalse($this->fields->answersCompromiseWarning(after: $after, before: $before, restored: ['key']));
	}//end testRestoredCredentialIsNotAReplacement()
}//end class
