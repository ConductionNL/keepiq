<?php

/**
 * Unit tests for the password-protection fields an ephemeral send is created with.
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

use InvalidArgumentException;
use OCA\Keepiq\Db\EphemeralSendMapper;
use OCA\Keepiq\Service\EphemeralSendService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The wrapped key, the salt and hasPassword travel together.
 */
class EphemeralSendPasswordFieldsTest extends TestCase {

	private const NEEDS_BOTH = 'A password-protected send requires wrappedKey and argon2idSalt';

	private const ONLY_WITH_PASSWORD = 'wrappedKey/argon2idSalt are only valid with hasPassword';

	/** @var EphemeralSendMapper&MockObject */
	private EphemeralSendMapper $mapper;

	private EphemeralSendService $service;

	/**
	 * Fresh doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->mapper = $this->createMock(EphemeralSendMapper::class);
		$this->service = new EphemeralSendService(mapper: $this->mapper);
	}//end setUp()

	/**
	 * The create refusals for each wrong combination of the three fields.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function inconsistentFields(): array {
		return [
			'protected, no key and no salt' => [['hasPassword' => true], self::NEEDS_BOTH],
			'protected, key but no salt' => [['hasPassword' => true, 'wrappedKey' => 'WRAPPED'], self::NEEDS_BOTH],
			'protected, salt but no key' => [['hasPassword' => true, 'argon2idSalt' => 'SALT'], self::NEEDS_BOTH],
			'unprotected, key only' => [['wrappedKey' => 'WRAPPED'], self::ONLY_WITH_PASSWORD],
			'unprotected, salt only' => [['argon2idSalt' => 'SALT'], self::ONLY_WITH_PASSWORD],
			'unprotected, key and salt' => [['wrappedKey' => 'WRAPPED', 'argon2idSalt' => 'SALT'], self::ONLY_WITH_PASSWORD],
		];
	}//end inconsistentFields()

	/**
	 * Each wrong combination is refused with the message naming the problem, and nothing is stored.
	 *
	 * @param array<string, mixed> $fields  The password-related create parameters
	 * @param string               $message The refusal expected
	 *
	 * @return void
	 */
	#[DataProvider('inconsistentFields')]
	public function testAnInconsistentCombinationIsRefused(array $fields, string $message): void {
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);

		$this->service->create(ownerId: 'alice', params: ['encryptedPayload' => 'CT'] + $fields);
	}//end testAnInconsistentCombinationIsRefused()

	/**
	 * A protected send with both fields and an unprotected send with neither are stored.
	 *
	 * @return void
	 */
	public function testAConsistentCombinationIsStored(): void {
		$this->mapper->expects($this->exactly(2))->method('insert')->willReturnArgument(0);

		$protected = $this->service->create(
			ownerId: 'alice',
			params: ['encryptedPayload' => 'CT', 'hasPassword' => true, 'wrappedKey' => 'WRAPPED', 'argon2idSalt' => 'SALT']
		);
		$plain = $this->service->create(ownerId: 'alice', params: ['encryptedPayload' => 'CT']);

		$this->assertTrue($protected->getHasPassword());
		$this->assertSame('WRAPPED', $protected->getWrappedKey());
		$this->assertSame('SALT', $protected->getArgon2idSalt());
		$this->assertFalse($plain->getHasPassword());
		$this->assertNull($plain->getWrappedKey());
		$this->assertNull($plain->getArgon2idSalt());
	}//end testAConsistentCombinationIsStored()
}//end class
