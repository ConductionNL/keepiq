<?php

/**
 * Keepiq SecretDeletion Test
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
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\SecretDeletion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A deletion is audited as a delete when a person did it and as a purge, with its reason, when the system did.
 */
#[CoversClass(SecretDeletion::class)]
class SecretDeletionTest extends TestCase {

	/**
	 * A deletion with no purge reason is a plain delete with no metadata.
	 *
	 * @return void
	 */
	public function testAPersonsDeletionIsAPlainDelete(): void {
		$deletion = new SecretDeletion(userId: 'alice', purgeReason: null);

		$this->assertSame(expected: AuditEventTypes::SECRET_DELETED, actual: $deletion->eventType());
		$this->assertSame(expected: [], actual: $deletion->metadata());
		$this->assertFalse(condition: $deletion->byRetention());
		$this->assertSame(expected: 'alice', actual: $deletion->userId);
	}//end testAPersonsDeletionIsAPlainDelete()

	/**
	 * A retention purge is audited as a purge with its reason, and counts as by retention.
	 *
	 * @return void
	 */
	public function testARetentionPurgeIsAuditedAsAPurgeWithItsReason(): void {
		$deletion = new SecretDeletion(userId: 'system', purgeReason: 'retention');

		$this->assertSame(expected: AuditEventTypes::SECRET_PURGED, actual: $deletion->eventType());
		$this->assertSame(expected: ['reason' => 'retention'], actual: $deletion->metadata());
		$this->assertTrue(condition: $deletion->byRetention());
	}//end testARetentionPurgeIsAuditedAsAPurgeWithItsReason()

	/**
	 * A purge for another reason is a purge too, but not by retention.
	 *
	 * @return void
	 */
	public function testAPurgeForAnotherReasonIsNotByRetention(): void {
		$deletion = new SecretDeletion(userId: 'admin', purgeReason: 'compromised');

		$this->assertSame(expected: AuditEventTypes::SECRET_PURGED, actual: $deletion->eventType());
		$this->assertSame(expected: ['reason' => 'compromised'], actual: $deletion->metadata());
		$this->assertFalse(condition: $deletion->byRetention());
	}//end testAPurgeForAnotherReasonIsNotByRetention()
}
