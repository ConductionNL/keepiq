<?php

/**
 * Unit tests for DepositFolders: one customer-service folder per client (REQ-ELH-004).
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use OCA\Keepiq\Service\Handover\DepositFolders;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * The folder map is set, read and cleared per client.
 */
class DepositFoldersTest extends TestCase {
	/**
	 * A client's folder is set, read and cleared without touching another client's.
	 *
	 * @return void
	 */
	public function testADepositFolderPerClient(): void {
		$values = [];
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use (&$values): string {
				return (string)($values[$key] ?? $default);
			}
		);
		$config->method('setValueString')->willReturnCallback(
			static function (string $app, string $key, string $value) use (&$values): bool {
				$values[$key] = $value;
				return true;
			}
		);

		$folders = new DepositFolders(appConfig: $config);
		$this->assertNull($folders->folder(clientOrganisationId: 'client-zuiddrecht'));
		$folders->set(clientOrganisationId: 'client-zuiddrecht', folderId: 'folder-klanten-zuiddrecht');
		$folders->set(clientOrganisationId: 'client-noordwijk', folderId: 'folder-klanten-noordwijk');
		$this->assertSame('folder-klanten-zuiddrecht', $folders->folder(clientOrganisationId: 'client-zuiddrecht'));
		$folders->set(clientOrganisationId: 'client-zuiddrecht', folderId: null);
		$this->assertNull($folders->folder(clientOrganisationId: 'client-zuiddrecht'));
		$this->assertSame('folder-klanten-noordwijk', $folders->folder(clientOrganisationId: 'client-noordwijk'));
	}//end testADepositFolderPerClient()
}//end class
