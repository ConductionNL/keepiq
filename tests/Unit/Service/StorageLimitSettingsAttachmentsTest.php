<?php

/**
 * Unit tests for the attachment limits the storage settings validate and persist.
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

use InvalidArgumentException;
use OCA\Keepiq\Service\StorageLimitSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Both attachment limits are stored as given when positive, left alone when absent, and refused otherwise.
 */
#[CoversClass(StorageLimitSettings::class)]
final class StorageLimitSettingsAttachmentsTest extends TestCase {
	/**
	 * Both limits are persisted as integers, the per-file limit first.
	 *
	 * @return void
	 */
	public function testBothLimitsArePersistedInOrder(): void {
		$config = $this->createMock(IAppConfig::class);
		$stored = [];
		$config->method('setValueInt')->willReturnCallback(
			function (string $app, string $key, int $value) use (&$stored): bool {
				$stored[] = [$app, $key, $value];
				return true;
			}
		);

		(new StorageLimitSettings(appConfig: $config))->updateAttachments(
			data: ['attachment_user_quota_bytes' => '2048', 'attachment_max_bytes' => 1024]
		);

		$this->assertSame([['keepiq', 'attachment_max_bytes', 1024], ['keepiq', 'attachment_user_quota_bytes', 2048]], $stored);
	}//end testBothLimitsArePersistedInOrder()

	/**
	 * An absent limit writes nothing.
	 *
	 * @return void
	 */
	public function testAnAbsentLimitIsLeftAlone(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->never())->method('setValueInt');

		(new StorageLimitSettings(appConfig: $config))->updateAttachments(data: []);
	}//end testAnAbsentLimitIsLeftAlone()

	/**
	 * A non-positive limit is refused by name, and the limit before it stays stored.
	 *
	 * @return void
	 */
	public function testANonPositiveQuotaIsRefusedByName(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('setValueInt')->with('keepiq', 'attachment_max_bytes', 10);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('attachment_user_quota_bytes must be a positive byte count');

		(new StorageLimitSettings(appConfig: $config))->updateAttachments(
			data: ['attachment_max_bytes' => 10, 'attachment_user_quota_bytes' => 0]
		);
	}//end testANonPositiveQuotaIsRefusedByName()
}//end class
