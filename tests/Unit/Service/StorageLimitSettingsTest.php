<?php

/**
 * Unit tests for the attachment limits the storage limit settings persist.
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
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * An absent limit is left alone, a present one must be a positive byte count, and the first refusal stops the write.
 */
#[AllowMockObjectsWithoutExpectations]
class StorageLimitSettingsTest extends TestCase {

	/**
	 * The settings and the writes they made.
	 *
	 * @param array<int,array{0:string,1:int}> $writes Filled with each written key and value.
	 *
	 * @return StorageLimitSettings
	 */
	private function settings(array &$writes): StorageLimitSettings {
		$config = $this->createMock(IAppConfig::class);
		$config->method('setValueInt')->willReturnCallback(
			function (string $app, string $key, int $value) use (&$writes): bool {
				$writes[] = [$key, $value];
				return true;
			}
		);

		return new StorageLimitSettings($config);
	}//end settings()

	/**
	 * Both limits are written, the file limit first.
	 *
	 * @return void
	 */
	public function testBothLimitsArePersisted(): void {
		$writes = [];
		$this->settings(writes: $writes)->updateAttachments(['attachment_user_quota_bytes' => '2000', 'attachment_max_bytes' => 100]);

		$this->assertSame([['attachment_max_bytes', 100], ['attachment_user_quota_bytes', 2000]], $writes);
	}//end testBothLimitsArePersisted()

	/**
	 * A limit that is not in the input is not written.
	 *
	 * @return void
	 */
	public function testAnAbsentLimitIsLeftAlone(): void {
		$writes = [];
		$this->settings(writes: $writes)->updateAttachments(['attachment_user_quota_bytes' => 5]);

		$this->assertSame([['attachment_user_quota_bytes', 5]], $writes);
	}//end testAnAbsentLimitIsLeftAlone()

	/**
	 * A zero file limit is refused by name, and nothing is written.
	 *
	 * @return void
	 */
	public function testAZeroFileLimitIsRefused(): void {
		$writes = [];
		$settings = $this->settings(writes: $writes);

		try {
			$settings->updateAttachments(['attachment_max_bytes' => 0, 'attachment_user_quota_bytes' => 9]);
			$this->fail('A zero file limit must be refused');
		} catch (InvalidArgumentException $refusal) {
			$this->assertSame('attachment_max_bytes must be a positive byte count', $refusal->getMessage());
		}

		$this->assertSame([], $writes);
	}//end testAZeroFileLimitIsRefused()

	/**
	 * A bad quota is refused by name after the valid file limit was written.
	 *
	 * @return void
	 */
	public function testANegativeQuotaIsRefusedAfterTheFileLimit(): void {
		$writes = [];
		$settings = $this->settings(writes: $writes);

		try {
			$settings->updateAttachments(['attachment_max_bytes' => 7, 'attachment_user_quota_bytes' => -3]);
			$this->fail('A negative quota must be refused');
		} catch (InvalidArgumentException $refusal) {
			$this->assertSame('attachment_user_quota_bytes must be a positive byte count', $refusal->getMessage());
		}

		$this->assertSame([['attachment_max_bytes', 7]], $writes);
	}//end testANegativeQuotaIsRefusedAfterTheFileLimit()
}//end class
