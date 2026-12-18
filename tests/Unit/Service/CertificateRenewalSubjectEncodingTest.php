<?php

/**
 * Tests that a CA renewal re-encodes a legacy T61String or BMPString
 * subject name as a UTF8String, and keeps every other name byte for byte.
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

use OCA\Keepiq\Service\CertificateIssuanceService;
use OCA\Keepiq\Service\X509CertificateAssembler;
use phpseclib4\Crypt\RSA;
use phpseclib4\File\ASN1\Types\BaseString;
use phpseclib4\File\ASN1\Types\BMPString;
use phpseclib4\File\ASN1\Types\TeletexString;
use phpseclib4\File\X509;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for the encoding of a renewed suite certificate's subject.
 *
 * @spec openspec/specs/encryption-suites/spec.md#requirement-certificate-distinguished-name
 */
class CertificateRenewalSubjectEncodingTest extends TestCase {
	/**
	 * The DER tag of a UTF8String.
	 *
	 * @var int
	 */
	private const UTF8_STRING = 0x0C;

	/**
	 * The DER tag of a PrintableString.
	 *
	 * @var int
	 */
	private const PRINTABLE_STRING = 0x13;

	/**
	 * The DER tags of a T61String and a BMPString.
	 *
	 * @var list<int>
	 */
	private const LEGACY_STRINGS = [0x14, 0x1E];

	/**
	 * The environment variable that names the tag the host mask gives the
	 * legacy common name, set when the test runs in a child PHP.
	 *
	 * @var string
	 */
	private const LEGACY_TAG = 'KEEPIQ_LEGACY_CN_TAG';

	/**
	 * The environment variable that names the common name to issue, set
	 * when the test runs in a child PHP.
	 *
	 * @var string
	 */
	private const LEGACY_CN = 'KEEPIQ_LEGACY_CN';

	/**
	 * A cloud id with a character outside ASCII but inside Latin-1.
	 *
	 * @var string
	 */
	private const COMMON_NAME = 'jürgen@cloud.example';

	/**
	 * A cloud id with characters above 0xFF, a BMPString under any mask
	 * but utf8only, so a decode that drops a high byte misreads it.
	 *
	 * @var string
	 */
	private const WIDE_COMMON_NAME = '東京@x.example';

	/**
	 * A suite certificate issued with the host's string_mask is renewed
	 * with every T61String or BMPString name as a UTF8String with the same
	 * text, and every other name, the countryName among them, as it was.
	 *
	 * @return void
	 */
	public function testRenewalWritesALegacyNameAsAUtf8String(): void {
		$commonName = self::legacyCommonName();
		$legacy = self::suiteCertificate(options: ['digest_alg' => 'sha256'], commonName: $commonName);
		$renewed = $this->renew(certificate: $legacy);
		$legacyTags = self::subjectTags(pem: $legacy);
		$renewedTags = self::subjectTags(pem: $renewed);
		self::assertLegacyTagAsExpected(legacyTags: $legacyTags);

		$this->assertSame(expected: array_map(self::renewedTag(...), $legacyTags), actual: $renewedTags);
		$this->assertSame(expected: self::UTF8_STRING, actual: $renewedTags['id-at-commonName']);
		$this->assertSame(expected: self::PRINTABLE_STRING, actual: $renewedTags['id-at-countryName']);
		$this->assertSame(expected: $commonName, actual: openssl_x509_parse($renewed)['subject']['CN']);
		$this->assertSame(expected: openssl_x509_parse($legacy)['subject'], actual: openssl_x509_parse($renewed)['subject']);
	}//end testRenewalWritesALegacyNameAsAUtf8String()

	/**
	 * A certificate Keepiq issues now, its names UTF8Strings and its
	 * countryName a PrintableString, is renewed with its subject byte for byte.
	 *
	 * @return void
	 */
	public function testRenewalKeepsAUtf8SubjectByteForByte(): void {
		$current = self::suiteCertificate(options: CertificateIssuanceService::CSR_OPTIONS, commonName: self::COMMON_NAME);
		$renewed = $this->renew(certificate: $current);

		$this->assertSame(expected: self::UTF8_STRING, actual: self::subjectTags(pem: $current)['id-at-commonName']);
		$this->assertSame(
			expected: bin2hex(X509::load($current)->getSubjectDN(X509::DN_ASN1)),
			actual: bin2hex(X509::load($renewed)->getSubjectDN(X509::DN_ASN1))
		);
	}//end testRenewalKeepsAUtf8SubjectByteForByte()

	/**
	 * The legacy name types a renewal re-encodes, with a cloud id and the
	 * encoding OpenSSL writes it in under a string_mask other than utf8only.
	 *
	 * @return array<string,array{class-string<BaseString>,array{cn:string,encoding:string}}>
	 */
	public static function legacyNames(): array {
		return [
			'a Latin-1 T61String' => [TeletexString::class, ['cn' => self::COMMON_NAME, 'encoding' => 'ISO-8859-1']],
			'a Latin-1 BMPString' => [BMPString::class, ['cn' => self::COMMON_NAME, 'encoding' => 'UTF-16BE']],
			'a BMPString above Latin-1' => [BMPString::class, ['cn' => self::WIDE_COMMON_NAME, 'encoding' => 'UTF-16BE']],
		];
	}//end legacyNames()

	/**
	 * A certificate whose common name is a T61String or a BMPString, built
	 * with phpseclib in this PHP whatever the host's string_mask, is renewed
	 * with that name as a UTF8String with the same text.
	 *
	 * @param class-string<BaseString>          $type   The legacy string type
	 * @param array{cn:string,encoding:string} $legacy The cloud id and its encoding in that type
	 *
	 * @return void
	 */
	#[DataProvider('legacyNames')]
	public function testRenewalWritesAPhpseclibLegacyNameAsAUtf8String(string $type, array $legacy): void {
		$legacyCertificate = self::legacyNameCertificate(type: $type, legacy: $legacy);
		$this->assertSame(expected: $type::TYPE, actual: self::subjectTags(pem: $legacyCertificate)['id-at-commonName']);

		$renewed = $this->renew(certificate: $legacyCertificate);
		$this->assertSame(expected: self::UTF8_STRING, actual: self::subjectTags(pem: $renewed)['id-at-commonName']);
		$this->assertSame(expected: $legacy['cn'], actual: openssl_x509_parse($renewed)['subject']['CN']);
	}//end testRenewalWritesAPhpseclibLegacyNameAsAUtf8String()

	/**
	 * The host string masks that encode a cloud id other than as a
	 * UTF8String, with the cloud id and the tag the mask gives it.
	 *
	 * @return array<string,array{string,array{cn:string,tag:int}}>
	 */
	public static function hostStringMasks(): array {
		return [
			'default: a T61String' => ['default', ['cn' => self::COMMON_NAME, 'tag' => 0x14]],
			'pkix: a BMPString' => ['pkix', ['cn' => self::COMMON_NAME, 'tag' => 0x1E]],
			'default: a BMPString above Latin-1' => ['default', ['cn' => self::WIDE_COMMON_NAME, 'tag' => 0x1E]],
		];
	}//end hostStringMasks()

	/**
	 * Under a host openssl.cnf with another string_mask the legacy name is
	 * a T61String or a BMPString, and the renewal still writes a UTF8String.
	 * openssl reads OPENSSL_CONF once, when PHP starts, so the first test
	 * runs again in a PHP started with such a config.
	 *
	 * @param string                     $mask   The host's string_mask
	 * @param array{cn:string,tag:int}   $legacy The common name and the tag that mask gives it
	 *
	 * @return void
	 */
	#[DataProvider('hostStringMasks')]
	public function testRenewalWritesAUtf8StringUnderAnotherHostStringMask(string $mask, array $legacy): void {
		$config = (string)tempnam(sys_get_temp_dir(), 'keepiq-mask');
		file_put_contents($config, "[req]\ndistinguished_name = dn\nstring_mask = $mask\n\n[dn]\n");
		try {
			[$status, $output] = self::runInPhpWith(
				environment: ['OPENSSL_CONF' => $config, self::LEGACY_CN => $legacy['cn'], self::LEGACY_TAG => (string)$legacy['tag']]
			);
		} finally {
			unlink($config);
		}

		$this->assertSame(expected: 0, actual: $status, message: $output);
		$this->assertStringContainsString(needle: 'OK (1 test', haystack: $output);
	}//end testRenewalWritesAUtf8StringUnderAnotherHostStringMask()

	/**
	 * In a child PHP, the legacy common name has the tag the host mask gives
	 * it, so the renewal had a T61String or a BMPString to re-encode.
	 *
	 * @param array<string,int> $legacyTags The tags of the legacy subject
	 *
	 * @return void
	 */
	private static function assertLegacyTagAsExpected(array $legacyTags): void {
		$expected = getenv(self::LEGACY_TAG);
		if ($expected !== false) {
			self::assertSame(expected: (int)$expected, actual: $legacyTags['id-at-commonName']);
		}
	}//end assertLegacyTagAsExpected()

	/**
	 * The cloud id to issue: the child PHP's, else the Latin-1 one.
	 *
	 * @return string
	 */
	private static function legacyCommonName(): string {
		$commonName = getenv(self::LEGACY_CN);
		if ($commonName === false) {
			return self::COMMON_NAME;
		}

		return $commonName;
	}//end legacyCommonName()

	/**
	 * The tag a renewal gives a name: a UTF8String for a T61String or a
	 * BMPString, else the tag it had.
	 *
	 * @param int $tag The tag of the name before the renewal
	 *
	 * @return int
	 */
	private static function renewedTag(int $tag): int {
		if (in_array($tag, self::LEGACY_STRINGS, true) === true) {
			return self::UTF8_STRING;
		}

		return $tag;
	}//end renewedTag()

	/**
	 * Re-sign a certificate with a test intermediate, as a CA renewal does,
	 * and check the renewal verifies against that intermediate.
	 *
	 * @param string $certificate The certificate to renew
	 *
	 * @return string The renewed certificate
	 */
	private function renew(string $certificate): string {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$dn = array_merge(CertificateIssuanceService::DEFAULT_DN, ['commonName' => 'Keepiq Test Intermediate']);
		$csr = openssl_csr_new($dn, $key, CertificateIssuanceService::CSR_OPTIONS);
		openssl_x509_export(openssl_csr_sign($csr, null, $key, 30, CertificateIssuanceService::CSR_OPTIONS, 1), $intermediatePem);
		openssl_pkey_export($key, $intermediateKeyPem);

		$assembler = new X509CertificateAssembler(logger: $this->createMock(originalClassName: LoggerInterface::class));
		$renewed = $assembler->resignPreservingSubject($certificate, $intermediatePem, $intermediateKeyPem);
		$this->assertNotNull(actual: $renewed);
		$this->assertSame(expected: 1, actual: openssl_x509_verify($renewed, $intermediatePem));

		return $renewed;
	}//end renew()

	/**
	 * A self-signed suite certificate for a cloud id.
	 *
	 * @param array<string,string> $options    The openssl_csr_new() options
	 * @param string               $commonName The cloud id
	 *
	 * @return string The certificate
	 */
	private static function suiteCertificate(array $options, string $commonName): string {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$dn = array_merge(CertificateIssuanceService::DEFAULT_DN, ['commonName' => $commonName]);
		openssl_x509_export(openssl_csr_sign(openssl_csr_new($dn, $key, $options), null, $key, 30, $options, 2), $pem);

		return $pem;
	}//end suiteCertificate()

	/**
	 * A self-signed certificate whose only subject name is the cloud id as
	 * the given legacy string type, built with phpseclib so the host's
	 * string_mask plays no part.
	 *
	 * @param class-string<BaseString>          $type   The legacy string type
	 * @param array{cn:string,encoding:string} $legacy The cloud id and its encoding in that type
	 *
	 * @return string The certificate
	 */
	private static function legacyNameCertificate(string $type, array $legacy): string {
		$key = RSA::createKey(2048)->withPadding(RSA::SIGNATURE_PKCS1);
		$certificate = new X509($key->getPublicKey());
		$name = new $type(mb_convert_encoding($legacy['cn'], $legacy['encoding'], 'UTF-8'));
		$certificate->setSubjectDN(['rdnSequence' => [[['type' => 'id-at-commonName', 'value' => $name]]]]);
		$certificate->setIssuerDN($certificate->getSubjectDN(X509::DN_ARRAY));
		$key->withHash('sha256')->sign($certificate);

		return $certificate->toString();
	}//end legacyNameCertificate()

	/**
	 * The DER tag of each subject name, by attribute.
	 *
	 * @param string $pem The certificate
	 *
	 * @return array<string,int>
	 */
	private static function subjectTags(string $pem): array {
		$tags = [];
		foreach (X509::load($pem)->getSubjectDN(X509::DN_ARRAY)['rdnSequence'] as $rdn) {
			$tags[$rdn[0]['type']->name] = $rdn[0]['value']::TYPE;
		}

		return $tags;
	}//end subjectTags()

	/**
	 * Run the first test of this class in a PHP with the given environment.
	 *
	 * @param array<string,string> $environment The variables to set
	 *
	 * @return array{int,string} The exit status and the output
	 */
	private static function runInPhpWith(array $environment): array {
		$root = dirname(__DIR__, 3);
		$command = [
			PHP_BINARY, $root . '/vendor/bin/phpunit', '--configuration', $root . '/phpunit.xml', '--no-coverage',
			'--do-not-cache-result', '--filter', '/::testRenewalWritesALegacyNameAsAUtf8String$/', __FILE__,
		];
		$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $root, array_merge(getenv(), $environment));
		self::assertIsResource(actual: $process);
		$output = (string)stream_get_contents($pipes[1]);
		fclose($pipes[1]);

		return [proc_close($process), $output];
	}//end runInPhpWith()
}//end class
