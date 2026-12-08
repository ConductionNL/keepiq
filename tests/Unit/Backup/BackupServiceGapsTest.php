<?php

/**
 * BackupService when the archive it wrote cannot be read back.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Backup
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

namespace OCA\Keepiq\Tests\Unit\Backup;

use OCA\Keepiq\Backup\ArchiveCipher;
use OCA\Keepiq\Backup\ArchiveStore;
use OCA\Keepiq\Backup\ArchiveWriter;
use OCA\Keepiq\Backup\BackupService;
use OCA\Keepiq\Backup\BackupSettings;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Service\AuditService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * An archive that is missing after the write fails the run and stores nothing.
 *
 * @covers \OCA\Keepiq\Backup\BackupService
 */
#[CoversClass(BackupService::class)]
#[UsesClass(AuditEventFactory::class)]
#[UsesClass(AuditEvent::class)]
class BackupServiceGapsTest extends TestCase {

	/**
	 * The written archive cannot be opened: the run fails, is recorded as failed, and no file is stored.
	 *
	 * @return void
	 */
	public function testUnreadableArchiveFailsTheRun(): void {
		$missing = sys_get_temp_dir() . '/keepiq-missing-' . bin2hex(random_bytes(6)) . '/archive.zip';
		$store = $this->createMock(originalClassName: ArchiveStore::class);
		$store->method('tempFolder')->willReturn(sys_get_temp_dir());
		$store->method('tempFile')->willReturn($missing);
		$folder = $this->createMock(originalClassName: ISimpleFolder::class);
		$folder->expects($this->never())->method('newFile');
		$store->method('archives')->willReturn($folder);

		$settings = $this->createMock(originalClassName: BackupSettings::class);
		$settings->method('read')->willReturn([BackupSettings::PUBLIC_KEY => '', BackupSettings::RETENTION => 7]);
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$statuses = [];
		$appConfig->method('setValueString')->willReturnCallback(
			static function (string $app, string $key, string $value) use (&$statuses): bool {
				$statuses[$key] = $value;
				return true;
			}
		);

		$service = new BackupService(
			writer: $this->createMock(originalClassName: ArchiveWriter::class),
			cipher: $this->createMock(originalClassName: ArchiveCipher::class),
			settings: $settings,
			store: $store,
			appConfig: $appConfig,
			time: $this->createMock(originalClassName: ITimeFactory::class),
			audit: $this->createMock(originalClassName: AuditService::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
		);

		// The fopen() call warns on the missing file before returning false; that warning is not under test.
		set_error_handler(static fn (): bool => true, E_WARNING);
		try {
			$service->createBackup();
			$this->fail(message: 'A missing archive must fail the run');
		} catch (RuntimeException $exception) {
			$this->assertSame(expected: 'Cannot read the written archive', actual: $exception->getMessage());
		} finally {
			restore_error_handler();
		}

		$this->assertSame(
			expected: [BackupService::LAST_STATUS => 'failed', BackupService::LAST_ERROR => 'Cannot read the written archive'],
			actual: $statuses
		);
	}//end testUnreadableArchiveFailsTheRun()
}//end class
