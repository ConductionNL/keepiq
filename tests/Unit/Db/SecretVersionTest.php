<?php

/**
 * SecretVersion: the history row of a secret and what each serialisation exposes.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\SecretVersion;
use PHPUnit\Framework\TestCase;

/**
 * The plain serialisation leaves the encrypted blobs out; the blob serialisation adds them.
 */
class SecretVersionTest extends TestCase {

	/**
	 * A version with every field set.
	 *
	 * @return SecretVersion
	 */
	private static function version(): SecretVersion {
		$version = new SecretVersion();
		$version->setId('ver-1');
		$version->setSecretId('sec-1');
		$version->setVersionNumber(3);
		$version->setName('Mail account');
		$version->setUrl('https://mail.example');
		$version->setKey('key-blob');
		$version->setLogin('login-blob');
		$version->setAdditionalFields('fields-blob');
		$version->setTotp('totp-blob');
		$version->setPasskeys('passkeys-blob');
		$version->setActorType('user');
		$version->setActorId('alice');
		$version->setCreatedAt(new DateTime('2026-12-01T10:00:00+00:00'));

		return $version;
	}//end version()

	/**
	 * The plain serialisation names the row and its actor, and never the encrypted blobs.
	 *
	 * @return void
	 */
	public function testJsonSerializeLeavesTheEncryptedBlobsOut(): void {
		$data = self::version()->jsonSerialize();

		$expected = [
			'id' => 'ver-1',
			'secretId' => 'sec-1',
			'versionNumber' => 3,
			'name' => 'Mail account',
			'url' => 'https://mail.example',
			'actorType' => 'user',
			'actorId' => 'alice',
			'createdAt' => '2026-12-01T10:00:00+00:00',
		];
		$this->assertSame(expected: $expected, actual: $data);
		foreach (['key', 'login', 'additionalFields', 'totp', 'passkeys'] as $blob) {
			$this->assertArrayNotHasKey(key: $blob, array: $data);
		}
	}//end testJsonSerializeLeavesTheEncryptedBlobsOut()

	/**
	 * The blob serialisation adds the five encrypted blobs to the plain one.
	 *
	 * @return void
	 */
	public function testJsonSerializeWithBlobsAddsTheEncryptedBlobs(): void {
		$version = self::version();
		$data = $version->jsonSerializeWithBlobs();

		$this->assertSame(expected: 'key-blob', actual: $data['key']);
		$this->assertSame(expected: 'login-blob', actual: $data['login']);
		$this->assertSame(expected: 'fields-blob', actual: $data['additionalFields']);
		$this->assertSame(expected: 'totp-blob', actual: $data['totp']);
		$this->assertSame(expected: 'passkeys-blob', actual: $data['passkeys']);
		$this->assertSame(expected: 'ver-1', actual: $data['id']);
		$blobs = array_flip(['key', 'login', 'additionalFields', 'totp', 'passkeys']);
		$this->assertSame(expected: array_diff_key($data, $blobs), actual: $version->jsonSerialize());
	}//end testJsonSerializeWithBlobsAddsTheEncryptedBlobs()

	/**
	 * A new version has empty strings, no optional values and no creation time.
	 *
	 * @return void
	 */
	public function testANewVersionStartsEmpty(): void {
		$version = new SecretVersion();
		$data = $version->jsonSerializeWithBlobs();

		$this->assertSame(expected: '', actual: $data['secretId']);
		$this->assertSame(expected: 0, actual: $data['versionNumber']);
		$this->assertNull(actual: $data['url']);
		$this->assertNull(actual: $data['login']);
		$this->assertNull(actual: $data['totp']);
		$this->assertNull(actual: $data['createdAt']);
	}//end testANewVersionStartsEmpty()
}//end class
