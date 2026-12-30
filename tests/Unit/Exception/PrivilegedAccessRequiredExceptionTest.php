<?php

/**
 * Tests for PrivilegedAccessRequiredException.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Exception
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

namespace OCA\Keepiq\Tests\Unit\Exception;

use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\PrivilegedAccessRequiredException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The privileged-access refusal carries the code the client reads.
 */
#[CoversClass(PrivilegedAccessRequiredException::class)]
class PrivilegedAccessRequiredExceptionTest extends TestCase {
	/**
	 * The refusal is a forbidden refusal with the privileged-access code.
	 *
	 * @return void
	 */
	public function testCarriesThePrivilegedAccessCode(): void {
		$exception = new PrivilegedAccessRequiredException('Outside the window');

		$this->assertInstanceOf(ForbiddenException::class, $exception);
		$this->assertSame('privileged_access_required', $exception->policyCode());
		$this->assertSame(PrivilegedAccessRequiredException::CODE, $exception->policyCode());
		$this->assertSame('Outside the window', $exception->getMessage());
	}//end testCarriesThePrivilegedAccessCode()
}//end class
