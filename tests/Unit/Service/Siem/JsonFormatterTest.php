<?php

/**
 * Unit tests for JsonFormatter.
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

use OCA\Keepiq\Service\Siem\JsonFormatter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use OCA\Keepiq\Service\Siem\PayloadView;
use PHPUnit\Framework\TestCase;

/**
 * Tests for JsonFormatter.
 *
 * @covers \OCA\Keepiq\Service\Siem\JsonFormatter
 */
#[CoversClass(JsonFormatter::class)]
#[UsesClass(PayloadView::class)]
class JsonFormatterTest extends TestCase {
	/**
	 * An event is sent as one JSON object with the eight audit fields and nothing else.
	 *
	 * @return void
	 */
	public function testAnEventBecomesOneObjectWithTheAuditFieldsOnly(): void {
		$line = (new JsonFormatter())->format([
			'eventType' => 'secret.read',
			'category' => 'access',
			'actorType' => 'user',
			'actorId' => 'alice',
			'objectType' => 'secret',
			'objectId' => 's-1',
			'occurredAt' => '2026-12-27T10:00:00+00:00',
			'metadata' => ['folder' => 'f-1'],
			'internalNote' => 'must not leave keepiq',
		]);

		$decoded = json_decode($line, true);
		$this->assertSame(
			['eventType', 'category', 'actorType', 'actorId', 'objectType', 'objectId', 'occurredAt', 'metadata'],
			array_keys($decoded)
		);
		$this->assertSame('secret.read', $decoded['eventType']);
		$this->assertSame(['folder' => 'f-1'], $decoded['metadata']);
	}//end testAnEventBecomesOneObjectWithTheAuditFieldsOnly()

	/**
	 * A secret value never reaches the sink, whatever the metadata carries.
	 *
	 * @return void
	 */
	public function testSecretMaterialInTheMetadataIsDropped(): void {
		$line = (new JsonFormatter())->format([
			'eventType' => 'secret.update',
			'metadata' => ['password' => 'hunter2', 'value' => 'x', 'totp' => '123456', 'secretId' => 's-1'],
		]);

		$this->assertStringNotContainsString('hunter2', $line);
		$this->assertSame(['secretId' => 's-1'], json_decode($line, true)['metadata']);
	}//end testSecretMaterialInTheMetadataIsDropped()

	/**
	 * A payload without fields still gives a complete object of empty strings.
	 *
	 * @return void
	 */
	public function testAnEmptyPayloadStillGivesACompleteObject(): void {
		$decoded = json_decode((new JsonFormatter())->format([]), true);

		$this->assertSame('', $decoded['eventType']);
		$this->assertSame([], $decoded['metadata']);
	}//end testAnEmptyPayloadStillGivesACompleteObject()
}//end class
