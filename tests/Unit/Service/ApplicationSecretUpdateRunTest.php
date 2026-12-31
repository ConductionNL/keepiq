<?php

/**
 * Keepiq ApplicationSecretUpdateRun Test
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/openconnector-secret-store-api/specs/secret-store-api/spec.md
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Service\ApplicationSecretUpdateRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;

/**
 * One machine write-back of a secret: the version it locks on, its pre-update snapshot and what it sends.
 */
#[CoversClass(ApplicationSecretUpdateRun::class)]
#[UsesClass(Secret::class)]
#[UsesTrait(StringPrimaryKey::class)]
class ApplicationSecretUpdateRunTest extends TestCase {

	/**
	 * A stored secret with a key and a version.
	 *
	 * @return Secret
	 */
	private function secret(): Secret {
		$secret = new Secret();
		$secret->setId('secret-1');
		$secret->setKey('key-v1');
		$secret->setUpdatedAt(new DateTime('2026-12-01 10:00:00'));

		return $secret;
	}//end secret()

	/**
	 * The run locks on the version the row was read at and keeps its input.
	 *
	 * @return void
	 */
	public function testTheRunLocksOnTheVersionTheRowWasReadAt(): void {
		$secret = $this->secret();
		$now = new DateTime('2026-12-29 12:00:00');
		$run = new ApplicationSecretUpdateRun(secret: $secret, data: ['data' => 'cipher'], applicationId: 'app-1', now: $now);

		$this->assertSame(expected: '2026-12-01 10:00:00', actual: $run->base->format('Y-m-d H:i:s'));
		$this->assertSame(expected: $secret, actual: $run->secret);
		$this->assertSame(expected: 'app-1', actual: $run->applicationId);
		$this->assertSame(expected: $now, actual: $run->now);
	}//end testTheRunLocksOnTheVersionTheRowWasReadAt()

	/**
	 * A row without a version locks on the epoch, which no stored version matches.
	 *
	 * @return void
	 */
	public function testARowWithoutAVersionLocksOnTheEpoch(): void {
		$secret = new Secret();
		$secret->setKey('key-v1');
		$run = new ApplicationSecretUpdateRun(secret: $secret, data: [], applicationId: 'app-1', now: new DateTime());

		$this->assertSame(expected: 0, actual: $run->base->getTimestamp());
	}//end testARowWithoutAVersionLocksOnTheEpoch()

	/**
	 * The pre-update snapshot is a copy taken before any field is applied.
	 *
	 * @return void
	 */
	public function testThePreUpdateSnapshotIsTakenBeforeTheWrite(): void {
		$secret = $this->secret();
		$run = new ApplicationSecretUpdateRun(secret: $secret, data: ['key' => 'key-v2'], applicationId: 'app-1', now: new DateTime());

		$this->assertFalse(condition: $run->keyChanged());

		$secret->setKey('key-v2');

		$this->assertNotSame(expected: $secret, actual: $run->preUpdate);
		$this->assertSame(expected: 'key-v1', actual: $run->preUpdate->getKey());
		$this->assertTrue(condition: $run->keyChanged());
	}//end testThePreUpdateSnapshotIsTakenBeforeTheWrite()

	/**
	 * A field counts as sent when its key is present, also with a null value.
	 *
	 * @return void
	 */
	public function testSendsLooksAtTheSubmittedKeys(): void {
		$run = new ApplicationSecretUpdateRun(secret: $this->secret(), data: ['data' => 'cipher', 'notes' => null], applicationId: 'app-1', now: new DateTime());

		$this->assertTrue(condition: $run->sends(field: 'data'));
		$this->assertTrue(condition: $run->sends(field: 'notes'));
		$this->assertFalse(condition: $run->sends(field: 'key'));
	}//end testSendsLooksAtTheSubmittedKeys()
}//end class
