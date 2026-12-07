<?php

/**
 * RecipientSecretCopyFactory: the certificate a recipient's copy is sealed to,
 * for one recipient and for many.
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

use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Service\RecipientSecretCopyFactory;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Recipient certificate lookups.
 *
 * @spec openspec/specs/user-sharing/spec.md
 */
#[CoversClass(RecipientSecretCopyFactory::class)]
#[UsesClass(EncryptionSuite::class)]
class RecipientCertificateLookupTest extends TestCase {

	/**
	 * A suite with the given certificate.
	 *
	 * @param string $certificate The certificate
	 *
	 * @return EncryptionSuite
	 */
	private static function suite(string $certificate): EncryptionSuite {
		$suite = new EncryptionSuite();
		$suite->setCertificate($certificate);
		return $suite;
	}//end suite()

	/**
	 * A recipient with an active user suite gets its certificate; one without gets null.
	 *
	 * @return void
	 */
	public function testOneRecipientsCertificate(): void {
		$suites = $this->createMock(EncryptionSuiteMapper::class);
		$suites->method('findActiveByOwner')->willReturnCallback(
			static fn (string $ownerType, string $ownerId): EncryptionSuite => ($ownerType === 'user' && $ownerId === 'bob')
				? self::suite(certificate: 'CERT-BOB')
				: throw new DoesNotExistException('none')
		);
		$factory = new RecipientSecretCopyFactory(secretMapper: $this->createMock(SecretMapper::class), suiteMapper: $suites);

		$this->assertSame('CERT-BOB', $factory->certificateFor(targetUserId: 'bob'));
		$this->assertNull($factory->certificateFor(targetUserId: 'carol'));
	}//end testOneRecipientsCertificate()

	/**
	 * Many recipients are looked up in one call; only those with a suite are in the map.
	 *
	 * @return void
	 */
	public function testManyRecipientsCertificatesInOneLookup(): void {
		$suites = $this->createMock(EncryptionSuiteMapper::class);
		$suites->expects($this->once())->method('findActiveByOwners')
			->with('user', ['bob', 'carol', 'dave'])
			->willReturn(['bob' => self::suite(certificate: 'CERT-BOB'), 'dave' => self::suite(certificate: 'CERT-DAVE')]);
		$factory = new RecipientSecretCopyFactory(secretMapper: $this->createMock(SecretMapper::class), suiteMapper: $suites);

		$this->assertSame(['bob' => 'CERT-BOB', 'dave' => 'CERT-DAVE'], $factory->certificatesFor(targetUserIds: ['bob', 'carol', 'dave']));
	}//end testManyRecipientsCertificatesInOneLookup()
}//end class
