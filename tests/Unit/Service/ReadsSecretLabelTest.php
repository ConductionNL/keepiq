<?php

/**
 * Unit tests for the ReadsSecretLabel trait.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Service\ReadsSecretLabel;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The label and type of a shared secret, and nothing else, with null for both once the secret is gone.
 */
class ReadsSecretLabelTest extends TestCase {
	/**
	 * A host class for the trait holding a mapper like the share services do.
	 *
	 * @param SecretMapper $mapper The secret mapper.
	 *
	 * @return object
	 */
	private function host(SecretMapper $mapper): object {
		return new class($mapper) {
			use ReadsSecretLabel;

			/**
			 * @param SecretMapper $secretMapper The secret mapper.
			 */
			public function __construct(private SecretMapper $secretMapper) {
			}//end __construct()

			/**
			 * @param string $secretId The secret id.
			 *
			 * @return array{0: ?string, 1: ?string}
			 */
			public function read(string $secretId): array {
				return $this->secretLabelAndType($secretId);
			}//end read()
		};
	}//end host()

	/**
	 * The name and type id of an existing secret.
	 *
	 * @return void
	 */
	public function testReturnsTheNameAndTypeOfAnExistingSecret(): void {
		$secret = new Secret();
		$secret->setName('Production database');
		$secret->setTypeId('password');
		$mapper = $this->createMock(SecretMapper::class);
		$mapper->expects($this->once())->method('findById')->with('s1')->willReturn($secret);

		$this->assertSame(['Production database', 'password'], $this->host($mapper)->read('s1'));
	}//end testReturnsTheNameAndTypeOfAnExistingSecret()

	/**
	 * A deleted secret gives null for both, so a share snapshot outlives it.
	 *
	 * @return void
	 */
	public function testReturnsNullsWhenTheSecretIsGone(): void {
		$mapper = $this->createMock(SecretMapper::class);
		$mapper->method('findById')->willThrowException(new DoesNotExistException('gone'));

		$this->assertSame([null, null], $this->host($mapper)->read('missing'));
	}//end testReturnsNullsWhenTheSecretIsGone()

	/**
	 * Any failure reading the secret degrades to nulls rather than breaking the share page.
	 *
	 * @return void
	 */
	public function testAnyReadFailureDegradesToNulls(): void {
		$mapper = $this->createMock(SecretMapper::class);
		$mapper->method('findById')->willThrowException(new RuntimeException('database down'));

		$this->assertSame([null, null], $this->host($mapper)->read('s1'));
	}//end testAnyReadFailureDegradesToNulls()
}//end class
