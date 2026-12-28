<?php

/**
 * Unit tests for ShareSaveTerms.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service\ShareSave;

use DateTime;
use Error;
use OCA\Keepiq\Db\SecretVersion;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Service\ShareSave\ShareSaveTerms;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;

/**
 * The terms of a share save: the caller, the save time, and for a restore the
 * version and the head values it keeps.
 */
#[CoversClass(ShareSaveTerms::class)]
#[UsesClass(SecretVersion::class)]
#[UsesTrait(StringPrimaryKey::class)]
class ShareSaveTermsTest extends TestCase {

	/**
	 * A plain save has no restore version and keeps nothing.
	 *
	 * @return void
	 */
	public function testAPlainSaveHasNoVersionAndKeepsNothing(): void {
		$at = new DateTime('2026-12-26 10:00:00');
		$terms = new ShareSaveTerms(userId: 'alice', savedAt: $at);

		$this->assertSame(expected: 'alice', actual: $terms->userId);
		$this->assertSame(expected: $at, actual: $terms->savedAt);
		$this->assertNull(actual: $terms->version);
		$this->assertSame(expected: [], actual: $terms->kept);
	}//end testAPlainSaveHasNoVersionAndKeepsNothing()

	/**
	 * A restore keeps its version and the head values it leaves out of the patch.
	 *
	 * @return void
	 */
	public function testARestoreKeepsItsVersionAndTheHeadValues(): void {
		$version = new SecretVersion();
		$terms = new ShareSaveTerms(
			userId: 'bob',
			savedAt: new DateTime('2026-12-26 11:00:00'),
			version: $version,
			kept: ['notes' => 'head notes', 'url' => null],
		);

		$this->assertSame(expected: $version, actual: $terms->version);
		$this->assertSame(expected: ['notes' => 'head notes', 'url' => null], actual: $terms->kept);
	}//end testARestoreKeepsItsVersionAndTheHeadValues()

	/**
	 * Built terms cannot be changed afterwards.
	 *
	 * @return void
	 */
	public function testBuiltTermsCannotBeChanged(): void {
		$terms = new ShareSaveTerms(userId: 'alice', savedAt: new DateTime('2026-12-26 10:00:00'));

		$this->expectException(exception: Error::class);
		$terms->userId = 'mallory';
	}//end testBuiltTermsCannotBeChanged()
}//end class
