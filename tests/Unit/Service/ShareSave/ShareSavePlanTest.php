<?php

/**
 * Unit tests for ShareSavePlan.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service\ShareSave;

use DateTime;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Service\ShareSave\ShareSaveEntries;
use OCA\Keepiq\Service\ShareSave\ShareSavePath;
use OCA\Keepiq\Service\ShareSave\ShareSavePlan;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The checked inputs of a share save carry exactly what the planner gave them.
 */
#[CoversClass(ShareSavePlan::class)]
#[UsesClass(ShareSavePath::class)]
#[UsesClass(ShareSaveEntries::class)]
class ShareSavePlanTest extends TestCase {

	/**
	 * Every input comes back unchanged from the plan.
	 *
	 * @return void
	 */
	public function testThePlanKeepsEveryInput(): void {
		$row = $this->createStub(type: Secret::class);
		$path = new ShareSavePath(row: $row, source: $row);
		$entries = new ShareSaveEntries();

		$savedAt = new DateTime('@1700000000');

		$plan = new ShareSavePlan(
			path: $path,
			entries: $entries,
			patch: ['title' => 'a'],
			version: null,
			kept: ['k' => 1],
			userId: 'alice',
			savedAt: $savedAt
		);

		$this->assertSame(expected: $path, actual: $plan->path);
		$this->assertSame(expected: $entries, actual: $plan->entries);
		$this->assertSame(expected: ['title' => 'a'], actual: $plan->patch);
		$this->assertNull(actual: $plan->version);
		$this->assertSame(expected: ['k' => 1], actual: $plan->kept);
		$this->assertSame(expected: 'alice', actual: $plan->userId);
		$this->assertSame(expected: $savedAt, actual: $plan->savedAt);
	}//end testThePlanKeepsEveryInput()
}//end class
