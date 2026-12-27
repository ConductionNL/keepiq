<?php

/**
 * Tests for SuiteMint.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Repair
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

namespace OCA\Keepiq\Tests\Unit\Repair;

use OCA\Keepiq\Repair\SuiteMint;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A suite mint starts with its owner, password and output, and no keys yet.
 */
#[CoversClass(SuiteMint::class)]
class SuiteMintTest extends TestCase {
	/**
	 * The constructor keeps what it is given and leaves the key material empty.
	 *
	 * @return void
	 */
	public function testStartsWithItsOwnerAndNoKeys(): void {
		$output = $this->createMock(originalClassName: IOutput::class);

		$mint = new SuiteMint(userId: 'pieter', masterPassword: 'demo', output: $output);

		$this->assertSame('pieter', $mint->userId);
		$this->assertSame('demo', $mint->masterPassword);
		$this->assertSame($output, $mint->output);
		$this->assertSame('', $mint->privateKeyPem);
		$this->assertSame('', $mint->publicKeyPem);
		$this->assertSame('', $mint->certificate);
	}//end testStartsWithItsOwnerAndNoKeys()
}//end class
