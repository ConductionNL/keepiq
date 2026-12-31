<?php

/**
 * Unit tests for ShareSaveCall.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service\ShareSave;

use OCA\Keepiq\Service\ShareSave\ShareSaveCall;
use OCA\Keepiq\Service\ShareSave\ShareSaveEntries;
use OCA\Keepiq\Service\ShareSave\ShareSaveEntryParser;
use OCA\Keepiq\Service\ShareSave\ShareSaveRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A share save call carries exactly the row, request and caller it was given.
 */
#[CoversClass(ShareSaveCall::class)]
#[UsesClass(ShareSaveEntries::class)]
#[UsesClass(ShareSaveEntryParser::class)]
#[UsesClass(ShareSaveRequest::class)]
class ShareSaveCallTest extends TestCase {

	/**
	 * Every input comes back unchanged from the call.
	 *
	 * @return void
	 */
	public function testTheCallKeepsEveryInput(): void {
		$request = new ShareSaveRequest(params: ['baseUpdatedAt' => '2026-01-01T00:00:00+00:00', 'patch' => ['key' => 'K']]);

		$call = new ShareSaveCall(id: 'row-1', request: $request, userId: 'alice');

		$this->assertSame(expected: 'row-1', actual: $call->id);
		$this->assertSame(expected: $request, actual: $call->request);
		$this->assertSame(expected: 'alice', actual: $call->userId);
	}//end testTheCallKeepsEveryInput()
}//end class
