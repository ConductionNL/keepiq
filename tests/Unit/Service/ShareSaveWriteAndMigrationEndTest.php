<?php

/**
 * The two value objects a share save and a compromise revoke hand along.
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
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use Error;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Db\SuiteMigration;
use OCA\Keepiq\Service\CompromiseMigrationEnd;
use OCA\Keepiq\Service\ShareSave\ShareSaveEntries;
use OCA\Keepiq\Service\ShareSave\ShareSaveTerms;
use OCA\Keepiq\Service\ShareSave\ShareSaveWrite;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;

/**
 * Each carries exactly what it was given, and nothing can change it afterwards.
 */
#[CoversClass(ShareSaveWrite::class)]
#[CoversClass(CompromiseMigrationEnd::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[UsesClass(SuiteMigration::class)]
#[UsesClass(ShareSaveEntries::class)]
#[UsesClass(ShareSaveTerms::class)]
class ShareSaveWriteAndMigrationEndTest extends TestCase {

	/**
	 * A share save's write carries its patch, lists and terms.
	 *
	 * @return void
	 */
	public function testAShareSaveWriteCarriesItsParts(): void {
		$entries = new ShareSaveEntries(copies: [['secretId' => 'c-bob']]);
		$terms = new ShareSaveTerms(userId: 'alice', savedAt: new DateTime(datetime: '2026-03-01T10:00:00+00:00'));

		$write = new ShareSaveWrite(patch: ['key' => 'K'], entries: $entries, terms: $terms);

		$this->assertSame(expected: ['key' => 'K'], actual: $write->patch);
		$this->assertSame(expected: $entries, actual: $write->entries);
		$this->assertSame(expected: $terms, actual: $write->terms);
	}//end testAShareSaveWriteCarriesItsParts()

	/**
	 * A compromise revoke's migration end carries the migration, its other end, the reason and the administrator.
	 *
	 * @return void
	 */
	public function testAMigrationEndCarriesItsContext(): void {
		$migration = new SuiteMigration();

		$end = new CompromiseMigrationEnd(migration: $migration, otherId: 'suite-2', reason: 'key leaked', adminUid: 'admin');

		$this->assertSame(expected: $migration, actual: $end->migration);
		$this->assertSame(expected: 'suite-2', actual: $end->otherId);
		$this->assertSame(expected: 'key leaked', actual: $end->reason);
		$this->assertSame(expected: 'admin', actual: $end->adminUid);
	}//end testAMigrationEndCarriesItsContext()

	/**
	 * The migration end cannot be changed once made.
	 *
	 * @return void
	 */
	public function testAMigrationEndIsReadOnly(): void {
		$end = new CompromiseMigrationEnd(migration: new SuiteMigration(), otherId: 'suite-2', reason: 'key leaked', adminUid: 'admin');

		$this->expectException(exception: Error::class);
		(function (CompromiseMigrationEnd $end): void {
			$end->reason = 'changed';
		})($end);
	}//end testAMigrationEndIsReadOnly()
}//end class
