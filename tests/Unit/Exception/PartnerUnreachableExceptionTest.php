<?php

/**
 * Unit tests for PartnerUnreachableException.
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

use InvalidArgumentException;
use OCA\Keepiq\Exception\PartnerUnreachableException;
use PHPUnit\Framework\TestCase;

/**
 * Tests for PartnerUnreachableException.
 *
 * @covers \OCA\Keepiq\Exception\PartnerUnreachableException
 */
class PartnerUnreachableExceptionTest extends TestCase {
	/**
	 * The message constant is the sentence an administrator sees.
	 *
	 * @return void
	 */
	public function testMessageConstantIsTheAdministratorSentence(): void {
		$this->assertSame('The partner could not be reached', PartnerUnreachableException::MESSAGE);
	}//end testMessageConstantIsTheAdministratorSentence()

	/**
	 * It is an invalid-argument error, so callers that catch that type see it.
	 *
	 * @return void
	 */
	public function testItIsAnInvalidArgumentExceptionCarryingTheMessage(): void {
		$exception = new PartnerUnreachableException(PartnerUnreachableException::MESSAGE);

		$this->assertInstanceOf(InvalidArgumentException::class, $exception);
		$this->assertSame('The partner could not be reached', $exception->getMessage());
	}//end testItIsAnInvalidArgumentExceptionCarryingTheMessage()
}//end class
