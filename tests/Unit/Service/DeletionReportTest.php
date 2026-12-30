<?php

/**
 * Keepiq DeletionReport Test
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

use OCA\Keepiq\Service\DeletionReport;
use PHPUnit\Framework\TestCase;

/**
 * The counts an account deletion reports to the API and the audit event.
 *
 * @spec openspec/specs/gdpr-compliance/spec.md
 */
class DeletionReportTest extends TestCase {

	/**
	 * A fresh report counts nothing and keeps the settings.
	 *
	 * @return void
	 */
	public function testFreshReportIsAllZero(): void {
		$this->assertSame(
			[
				'secretsDeleted' => 0,
				'secretsTransferred' => 0,
				'sharesDetached' => 0,
				'sharesRemoved' => 0,
				'foldersDeleted' => 0,
				'linkSharesDeleted' => 0,
				'linkSharesMakerForgotten' => 0,
				'requestsDeleted' => 0,
				'suitesDeleted' => 0,
				'settingsDeleted' => false,
				'emergencyContactsDeleted' => 0,
				'passkeysDeleted' => 0,
			],
			(new DeletionReport())->jsonSerialize()
		);
	}//end testFreshReportIsAllZero()

	/**
	 * Every count lands under its own key, including the two whose API name
	 * differs from the property name.
	 *
	 * @return void
	 */
	public function testEveryCountIsReportedUnderItsKey(): void {
		$report = new DeletionReport();
		$report->secretsDeleted = 1;
		$report->secretsTransferred = 2;
		$report->sharesDetached = 3;
		$report->sharesRemoved = 4;
		$report->foldersDeleted = 5;
		$report->linkSharesDeleted = 6;
		$report->linkMakersForgotten = 7;
		$report->requestsDeleted = 8;
		$report->suitesDeleted = 9;
		$report->settingsDeleted = true;
		$report->emergencyDeleted = 10;
		$report->passkeysDeleted = 11;

		$this->assertSame(
			[
				'secretsDeleted' => 1,
				'secretsTransferred' => 2,
				'sharesDetached' => 3,
				'sharesRemoved' => 4,
				'foldersDeleted' => 5,
				'linkSharesDeleted' => 6,
				'linkSharesMakerForgotten' => 7,
				'requestsDeleted' => 8,
				'suitesDeleted' => 9,
				'settingsDeleted' => true,
				'emergencyContactsDeleted' => 10,
				'passkeysDeleted' => 11,
			],
			$report->jsonSerialize()
		);
	}//end testEveryCountIsReportedUnderItsKey()

	/**
	 * json_encode uses the same serialization.
	 *
	 * @return void
	 */
	public function testJsonEncodeUsesTheReport(): void {
		$report = new DeletionReport();
		$report->passkeysDeleted = 2;

		$decoded = json_decode((string)json_encode($report), true);

		$this->assertSame(2, $decoded['passkeysDeleted']);
		$this->assertCount(12, $decoded);
	}//end testJsonEncodeUsesTheReport()
}//end class
