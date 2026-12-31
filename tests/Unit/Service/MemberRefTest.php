<?php

/**
 * Keepiq MemberRef Test
 *
 * @category Tests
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

use OCA\Keepiq\Service\MemberRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A member reference keeps the type and ID it is built with.
 */
#[CoversClass(MemberRef::class)]
class MemberRefTest extends TestCase {

	/**
	 * The type and ID are kept as given.
	 *
	 * @return void
	 */
	public function testKeepsTypeAndId(): void {
		$ref = new MemberRef(type: 'group', id: 'finance');

		$this->assertSame(expected: 'group', actual: $ref->type);
		$this->assertSame(expected: 'finance', actual: $ref->id);
	}
}
