<?php

/**
 * Unit tests for the members ShareRowVerdict offers through ShareRowVerdictInterface.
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

use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Kernel\Contracts\ShareRowVerdictInterface;
use OCA\Keepiq\Service\ShareRowVerdict;
use PHPUnit\Framework\TestCase;

/**
 * Callers that hold the interface read the state and the trusted row through methods.
 *
 * @covers \OCA\Keepiq\Service\ShareRowVerdict
 */
final class ShareRowVerdictContractTest extends TestCase {
	/**
	 * The state method answers the state the verdict was built with.
	 *
	 * @return void
	 */
	public function testTheStateMethodAnswersTheStoredState(): void {
		$verdict = new ShareRowVerdict(state: ShareRowVerdict::QUARANTINED);

		$this->assertInstanceOf(expected: ShareRowVerdictInterface::class, actual: $verdict);
		$this->assertSame(expected: 'quarantined', actual: $verdict->state());
		$this->assertSame(expected: $verdict->state, actual: $verdict->state());
	}//end testTheStateMethodAnswersTheStoredState()

	/**
	 * The trusted row is handed out only for a trusted verdict.
	 *
	 * @return void
	 */
	public function testTheTrustedRowIsHandedOutOnlyWhenTrusted(): void {
		$row = new ShareTarget();

		$this->assertSame(expected: $row, actual: (new ShareRowVerdict(state: ShareRowVerdict::TRUSTED, row: $row))->trustedRow());
		$this->assertNull(actual: (new ShareRowVerdict(state: ShareRowVerdict::FOREIGN, row: $row))->trustedRow());
		$this->assertNull(actual: (new ShareRowVerdict(state: ShareRowVerdict::NONE))->trustedRow());
	}//end testTheTrustedRowIsHandedOutOnlyWhenTrusted()
}//end class
