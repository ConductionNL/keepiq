<?php

/**
 * Tests for the status a failed outbound request carried.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Support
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

namespace OCA\Keepiq\Tests\Unit\Support;

use OCA\Keepiq\Support\FailedRequestStatus;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The status comes from the failure's response, or is 0.
 */
class FailedRequestStatusTest extends TestCase {

	/**
	 * A failure that holds a response gives that response's status.
	 *
	 * @return void
	 */
	public function testAFailureWithAResponseGivesItsStatus(): void {
		$exception = new class ('refused') extends RuntimeException {
			/**
			 * The remote's answer.
			 *
			 * @return object
			 */
			public function getResponse(): object {
				return new class {
					/**
					 * The status the remote answered.
					 *
					 * @return int
					 */
					public function getStatusCode(): int {
						return 403;
					}//end getStatusCode()
				};
			}//end getResponse()
		};

		$this->assertSame(403, (new FailedRequestStatus())->statusOf(exception: $exception));
	}//end testAFailureWithAResponseGivesItsStatus()

	/**
	 * A failure without a response, such as a refused connection, gives 0.
	 *
	 * @return void
	 */
	public function testAFailureWithoutAResponseGivesZero(): void {
		$this->assertSame(0, (new FailedRequestStatus())->statusOf(exception: new RuntimeException('connection refused')));
	}//end testAFailureWithoutAResponseGivesZero()

	/**
	 * A response without a status gives 0.
	 *
	 * @return void
	 */
	public function testAResponseWithoutAStatusGivesZero(): void {
		$exception = new class ('odd') extends RuntimeException {
			/**
			 * An answer with no status.
			 *
			 * @return null
			 */
			public function getResponse(): mixed {
				return null;
			}//end getResponse()
		};

		$this->assertSame(0, (new FailedRequestStatus())->statusOf(exception: $exception));
	}//end testAResponseWithoutAStatusGivesZero()
}//end class
