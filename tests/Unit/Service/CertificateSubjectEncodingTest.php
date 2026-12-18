<?php

/**
 * Tests that every certificate Keepiq issues through openssl names its
 * subject in UTF8Strings, whatever the host openssl.cnf's string_mask.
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

use OCA\Keepiq\Db\CACertificate;
use OCA\Keepiq\Db\CACertificateMapper;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Service\CertificateAuthorityService;
use OCA\Keepiq\Service\CertificateAuthorityStatusService;
use OCA\Keepiq\Service\CertificateIssuanceService;
use OCA\Keepiq\Service\RootRenewalRecorder;
use OCA\Keepiq\Service\RootRenewalSignature;
use OCA\Keepiq\Service\X509CertificateAssembler;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for the encoding of the subject names Keepiq issues.
 *
 * @spec openspec/specs/encryption-suites/spec.md#requirement-certificate-distinguished-name
 */
class CertificateSubjectEncodingTest extends TestCase {
	/**
	 * The DER tag of a UTF8String.
	 *
	 * @var int
	 */
	private const UTF8_STRING = 0x0C;

	/**
	 * Keeps the CA keys as they are, as if encrypted at rest.
	 *
	 * @var ICrypto
	 */
	private ICrypto $crypto;

	/**
	 * The root, the intermediate and a user certificate for a cloud id
	 * name their owner in a UTF8String.
	 *
	 * @return void
	 */
	public function testEveryCommonNameIsAUtf8String(): void {
		$this->crypto = $this->createMock(originalClassName: ICrypto::class);
		$this->crypto->method('encrypt')->willReturnCallback(static fn (string $v): string => $v);
		$this->crypto->method('decrypt')->willReturnCallback(static fn (string $v): string => $v);
		$mapper = $this->createMock(originalClassName: CACertificateMapper::class);
		$mapper->method('findRoot')->willThrowException(new DoesNotExistException('No root'));
		$inserted = [];
		$mapper->method('insert')->willReturnCallback(
			static function (CACertificate $entity) use (&$inserted): CACertificate {
				$inserted[$entity->getType()] = $entity;
				return $entity;
			}
		);
		$mapper->method('findActiveIntermediate')->willReturnCallback(
			static function () use (&$inserted): CACertificate {
				return $inserted['intermediate'];
			}
		);
		$issuance = $this->issuance(mapper: $mapper);

		$this->authority(mapper: $mapper, issuance: $issuance)->bootstrap();
		$userKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		openssl_pkey_export($userKey, $userPrivatePem);
		$user = $issuance->signPublicKey(
			openssl_pkey_get_details($userKey)['key'],
			'alice@cloud.example',
			$userPrivatePem
		);

		$this->assertSame(
			expected: ['root' => self::UTF8_STRING, 'intermediate' => self::UTF8_STRING, 'user' => self::UTF8_STRING],
			actual: [
				'root' => self::commonNameTag(pem: (string)$inserted['root']->getCertificate()),
				'intermediate' => self::commonNameTag(pem: (string)$inserted['intermediate']->getCertificate()),
				'user' => self::commonNameTag(pem: $user),
			]
		);
		$this->assertSame(expected: 'alice@cloud.example', actual: openssl_x509_parse($user)['subject']['CN']);
	}//end testEveryCommonNameIsAUtf8String()

	/**
	 * The host string masks that encode a name other than as a UTF8String.
	 *
	 * @return array<string,array{string}>
	 */
	public static function hostStringMasks(): array {
		return [
			'default: a T61String' => ['default'],
			'pkix: a BMPString' => ['pkix'],
		];
	}//end hostStringMasks()

	/**
	 * Under a host openssl.cnf with another string_mask, the names are still
	 * UTF8Strings. openssl reads OPENSSL_CONF once, when PHP starts, so the
	 * test above runs again in a PHP started with such a config.
	 *
	 * @param string $mask The host's string_mask
	 *
	 * @return void
	 */
	#[DataProvider('hostStringMasks')]
	public function testEveryCommonNameIsAUtf8StringUnderAnotherHostStringMask(string $mask): void {
		$config = (string)tempnam(sys_get_temp_dir(), 'keepiq-mask');
		file_put_contents($config, "[req]\ndistinguished_name = dn\nstring_mask = $mask\n\n[dn]\n");
		try {
			[$status, $output] = self::runInPhpWith(config: $config);
		} finally {
			unlink($config);
		}

		$this->assertSame(expected: 0, actual: $status, message: $output);
		$this->assertStringContainsString(needle: 'OK (1 test', haystack: $output);
	}//end testEveryCommonNameIsAUtf8StringUnderAnotherHostStringMask()

	/**
	 * The DER tag of a certificate's subject common name. The subject comes
	 * after the issuer, so it holds the last common name.
	 *
	 * @param string $pem The certificate
	 *
	 * @return int
	 */
	private static function commonNameTag(string $pem): int {
		$der = (string)base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem));
		$oid = "\x06\x03\x55\x04\x03";
		$position = strrpos($der, $oid);
		self::assertNotFalse(condition: $position);

		return ord($der[$position + strlen($oid)]);
	}//end commonNameTag()

	/**
	 * Run the first test of this class in a PHP whose OPENSSL_CONF is the
	 * given config.
	 *
	 * @param string $config The host openssl config
	 *
	 * @return array{int,string} The exit status and the output
	 */
	private static function runInPhpWith(string $config): array {
		$root = dirname(__DIR__, 3);
		$process = proc_open(
			[
				PHP_BINARY, $root . '/vendor/bin/phpunit', '--configuration', $root . '/phpunit.xml',
				'--no-coverage', '--do-not-cache-result', '--filter', '/::testEveryCommonNameIsAUtf8String$/', __FILE__,
			],
			[1 => ['pipe', 'w'], 2 => ['redirect', 1]],
			$pipes,
			$root,
			array_merge(getenv(), ['OPENSSL_CONF' => $config])
		);
		self::assertIsResource(actual: $process);
		$output = (string)stream_get_contents($pipes[1]);
		fclose($pipes[1]);

		return [proc_close($process), $output];
	}//end runInPhpWith()

	/**
	 * The issuer of user and application certificates.
	 *
	 * @param CACertificateMapper $mapper The CA certificates
	 *
	 * @return CertificateIssuanceService
	 */
	private function issuance(CACertificateMapper $mapper): CertificateIssuanceService {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);

		return new CertificateIssuanceService(
			caCertificateMapper: $mapper,
			suiteMapper: $this->createMock(originalClassName: EncryptionSuiteMapper::class),
			crypto: $this->crypto,
			logger: $logger,
			assembler: new X509CertificateAssembler(logger: $logger),
		);
	}//end issuance()

	/**
	 * The CA service, which makes the root and the intermediate.
	 *
	 * @param CACertificateMapper        $mapper   The CA certificates
	 * @param CertificateIssuanceService $issuance The issuer
	 *
	 * @return CertificateAuthorityService
	 */
	private function authority(CACertificateMapper $mapper, CertificateIssuanceService $issuance): CertificateAuthorityService {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);

		return new CertificateAuthorityService(
			caCertificateMapper: $mapper,
			crypto: $this->crypto,
			logger: $logger,
			issuanceService: $issuance,
			statusService: new CertificateAuthorityStatusService(
				caCertificateMapper: $mapper,
				suiteMapper: $this->createMock(originalClassName: EncryptionSuiteMapper::class),
				appConfig: $this->createMock(originalClassName: IAppConfig::class),
			),
			renewals: new RootRenewalRecorder(
				db: $this->createMock(originalClassName: IDBConnection::class),
				dispatcher: $this->createMock(originalClassName: IEventDispatcher::class),
				signatures: new RootRenewalSignature(),
				logger: $logger,
			),
		);
	}//end authority()
}//end class
