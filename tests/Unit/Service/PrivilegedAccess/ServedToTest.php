<?php

/**
 * Unit tests for ServedTo, the user and client path a privileged row is served to.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\PrivilegedAccess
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

namespace OCA\Keepiq\Tests\Unit\Service\PrivilegedAccess;

use OCA\Keepiq\Service\PrivilegedAccess\ServedTo;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/specs/user-sharing/spec.md#requirement-use-of-a-privileged-login-needs-an-approved-time-window
 */
#[CoversClass(ServedTo::class)]
class ServedToTest extends TestCase {

	/**
	 * A new address is not audited and keeps its user and channel.
	 *
	 * @return void
	 */
	public function testANewAddressIsNotAudited(): void {
		$to = new ServedTo(userId: 'bob', channel: 'web');

		$this->assertSame('bob', $to->userId);
		$this->assertSame('web', $to->channel);
		$this->assertFalse($to->isAudited());
	}//end testANewAddressIsNotAudited()

	/**
	 * Audited() returns an audited copy of the same address and leaves the original as it was.
	 *
	 * @return void
	 */
	public function testAuditedReturnsAnAuditedCopyAndLeavesTheOriginal(): void {
		$to      = new ServedTo(userId: 'bob', channel: 'extension');
		$audited = $to->audited();

		$this->assertNotSame($to, $audited);
		$this->assertTrue($audited->isAudited());
		$this->assertSame('bob', $audited->userId);
		$this->assertSame('extension', $audited->channel);
		$this->assertFalse($to->isAudited());
	}//end testAuditedReturnsAnAuditedCopyAndLeavesTheOriginal()
}//end class
