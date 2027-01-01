<?php

/**
 * Tests for the SIEM payload formats the transport reaches.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Siem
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

namespace OCA\Keepiq\Tests\Unit\Service\Siem;

use OCA\Keepiq\Service\Siem\PayloadFormats;
use PHPUnit\Framework\TestCase;

/**
 * Each format is the vendor line or row for the payload.
 *
 * @spec openspec/specs/siem-vendor-connectors/spec.md
 */
class PayloadFormatsTest extends TestCase {

	/**
	 * A fixed suite revocation payload.
	 *
	 * @return array<string,mixed>
	 */
	private static function payload(): array {
		return [
			'eventType' => 'suite.revoked',
			'category' => 'suite',
			'actorType' => 'user',
			'actorId' => 'admin',
			'objectType' => 'suite',
			'objectId' => 'suite-9',
			'occurredAt' => '2026-10-02T12:00:00+00:00',
			'metadata' => ['suiteId' => 'suite-9'],
		];
	}//end payload()

	/**
	 * The CEF format is the CEF line with the given version.
	 *
	 * @return void
	 */
	public function testCefIsTheCefLine(): void {
		$this->assertSame(
			'CEF:0|Conduction|Keepiq|0.3.4|suite.revoked|suite revoked|8|rt=1790942400000 cat=suite act=suite.revoked suser=admin'
			. ' cs1Label=actorType cs1=user cs2Label=objectType cs2=suite cs3Label=objectId cs3=suite-9 msg={"suiteId":"suite-9"}',
			(new PayloadFormats())->cef(payload: self::payload(), appVersion: '0.3.4')
		);
	}//end testCefIsTheCefLine()

	/**
	 * The Splunk format names the host and carries the event type.
	 *
	 * @return void
	 */
	public function testSplunkIsAnEventForTheHost(): void {
		$event = (new PayloadFormats())->splunk(payload: self::payload(), host: 'nc-host', options: []);

		$this->assertSame('nc-host', $event['host']);
		$this->assertSame('suite.revoked', $event['event']['eventType']);
	}//end testSplunkIsAnEventForTheHost()

	/**
	 * The Sentinel format is one row stamped with the payload's moment.
	 *
	 * @return void
	 */
	public function testSentinelRowIsStampedWithTheMoment(): void {
		$row = (new PayloadFormats())->sentinelRow(payload: self::payload());

		$this->assertSame('2026-10-02T12:00:00Z', $row['TimeGenerated']);
	}//end testSentinelRowIsStampedWithTheMoment()
}//end class
