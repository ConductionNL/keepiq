<?php

/**
 * Keepiq RootRenewalRecorder Test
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

use OCA\Keepiq\Event\RootRenewedEvent;
use OCA\Keepiq\Service\RootRenewalRecorder;
use OCA\Keepiq\Service\RootRenewalSignature;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Reading the previous root's key, signing the new root, and storing and
 * announcing a renewal in one transaction.
 *
 * @spec openspec/changes/partner-root-renewal-announcement/specs/federated-sharing/spec.md#requirement-a-renewed-root-is-announced-to-partners
 */
class RootRenewalRecorderTest extends TestCase {

	/**
	 * Calls made on the database, the dispatcher and the logger, in order.
	 *
	 * @var array<int,string>
	 */
	private array $calls = [];

	/**
	 * The signature the signer answers.
	 *
	 * @var string|null
	 */
	private ?string $signature = 'c2lnbmF0dXJl';

	/**
	 * A recorder whose collaborators write what they are asked into $calls.
	 *
	 * @return RootRenewalRecorder
	 */
	private function recorder(): RootRenewalRecorder {
		$calls = &$this->calls;

		$db = $this->createMock(IDBConnection::class);
		foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
			$db->method($method)->willReturnCallback(static function () use (&$calls, $method): bool {
				$calls[] = $method;
				return true;
			});
		}

		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(static function (object $event) use (&$calls): void {
			$calls[] = 'dispatch:' . $event::class;
		});

		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string $message) use (&$calls): void {
			$calls[] = 'warning';
		});

		$signatures = $this->createMock(RootRenewalSignature::class);
		$signatures->method('sign')->willReturnCallback(function (string $newRootPem) use (&$calls): ?string {
			$calls[] = 'sign:' . $newRootPem;
			return $this->signature;
		});

		return new RootRenewalRecorder(db: $db, dispatcher: $dispatcher, signatures: $signatures, logger: $logger);
	}//end recorder()

	/**
	 * A fresh RSA private key in PEM form.
	 *
	 * @return string
	 */
	private function privatePem(): string {
		$key = openssl_pkey_new(options: ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$this->assertNotFalse($key);
		openssl_pkey_export(key: $key, output: $pem);

		return $pem;
	}//end privatePem()

	/**
	 * A readable previous key is returned and nothing is logged.
	 *
	 * @return void
	 */
	public function testPreviousKeyReadsTheDecryptedKey(): void {
		$pem = $this->privatePem();

		$key = $this->recorder()->previousKey(decrypt: static fn (): string => $pem);

		$this->assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
		$this->assertSame([], $this->calls);
	}//end testPreviousKeyReadsTheDecryptedKey()

	/**
	 * A key that is not a key answers null with one warning.
	 *
	 * @spec openspec/changes/partner-root-renewal-announcement/specs/federated-sharing/spec.md#scenario-a-root-whose-key-cannot-be-read-is-renewed-unannounced
	 *
	 * @return void
	 */
	public function testPreviousKeyIsNullForUnreadableKey(): void {
		$this->assertNull($this->recorder()->previousKey(decrypt: static fn (): string => 'not a key'));
		$this->assertSame(['warning'], $this->calls);
	}//end testPreviousKeyIsNullForUnreadableKey()

	/**
	 * A decrypt that throws, as after a changed instance secret, answers null
	 * with one warning instead of failing the renewal.
	 *
	 * @spec openspec/changes/partner-root-renewal-announcement/specs/federated-sharing/spec.md#scenario-a-root-whose-key-cannot-be-read-is-renewed-unannounced
	 *
	 * @return void
	 */
	public function testPreviousKeyIsNullWhenDecryptThrows(): void {
		$decrypt = static function (): string {
			throw new \Exception('HMAC does not match');
		};

		$this->assertNull($this->recorder()->previousKey(decrypt: $decrypt));
		$this->assertSame(['warning'], $this->calls);
	}//end testPreviousKeyIsNullWhenDecryptThrows()

	/**
	 * Signing answers the signer's signature for the new root.
	 *
	 * @return void
	 */
	public function testSignAnswersTheSignature(): void {
		$key = openssl_pkey_get_private(private_key: $this->privatePem());

		$this->assertSame('c2lnbmF0dXJl', $this->recorder()->sign(newRootPem: 'NEW-ROOT', previousKey: $key));
		$this->assertSame(['sign:NEW-ROOT'], $this->calls);
	}//end testSignAnswersTheSignature()

	/**
	 * A signer that cannot sign makes signing throw.
	 *
	 * @return void
	 */
	public function testSignThrowsWhenSigningFails(): void {
		$this->signature = null;
		$key = openssl_pkey_get_private(private_key: $this->privatePem());

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Failed to sign the new root CA');
		$this->recorder()->sign(newRootPem: 'NEW-ROOT', previousKey: $key);
	}//end testSignThrowsWhenSigningFails()

	/**
	 * Recording stores inside one transaction and announces after the commit.
	 *
	 * @return void
	 */
	public function testRecordStoresThenAnnounces(): void {
		$calls = &$this->calls;

		$this->recorder()->record(store: static function () use (&$calls): void {
			$calls[] = 'store';
		});

		$this->assertSame(['beginTransaction', 'store', 'commit', 'dispatch:' . RootRenewedEvent::class], $this->calls);
	}//end testRecordStoresThenAnnounces()

	/**
	 * A failing store rolls back and announces nothing.
	 *
	 * @return void
	 */
	public function testFailingStoreRollsBackAndAnnouncesNothing(): void {
		$recorder = $this->recorder();
		$store = static function (): void {
			throw new RuntimeException('insert failed');
		};

		try {
			$recorder->record(store: $store);
			$this->fail('The store failure must reach the caller.');
		} catch (RuntimeException $exception) {
			$this->assertSame('insert failed', $exception->getMessage());
		}

		$this->assertSame(['beginTransaction', 'rollBack'], $this->calls);
	}//end testFailingStoreRollsBackAndAnnouncesNothing()

	/**
	 * An unannounced renewal stores in one transaction and tells no partner.
	 *
	 * @spec openspec/changes/partner-root-renewal-announcement/specs/federated-sharing/spec.md#scenario-a-root-whose-key-cannot-be-read-is-renewed-unannounced
	 *
	 * @return void
	 */
	public function testRecordUnannouncedDoesNotDispatch(): void {
		$calls = &$this->calls;

		$this->recorder()->recordUnannounced(store: static function () use (&$calls): void {
			$calls[] = 'store';
		});

		$this->assertSame(['beginTransaction', 'store', 'commit'], $this->calls);
	}//end testRecordUnannouncedDoesNotDispatch()
}//end class
