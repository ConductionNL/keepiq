<?php

/**
 * Unit tests for ImportService.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\NewFolder;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretUrlMapper;
use OCA\Keepiq\Exception\SuiteBlockedException;
use OCA\Keepiq\Service\FolderService;
use OCA\Keepiq\Service\ImportService;
use OCA\Keepiq\Service\SecretService;
use OCA\Keepiq\Service\SecretUrlService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the chunked encrypted-import commit service.
 */
class ImportServiceTest extends TestCase {
	/**
	 * A 32-byte-plus base64-ish ciphertext stand-in (passes the envelope check).
	 *
	 * @var string
	 */
	private const CIPHER = 'QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVowMTIzNDU2Nzg5';

	/**
	 * A real `rsaEncrypt()` ciphertext from the shared crypto vectors, case `$index`.
	 *
	 * @param int $index The case
	 *
	 * @return string
	 */
	private static function rsaCiphertext(int $index): string {
		$vectors = json_decode((string)file_get_contents(__DIR__ . '/../../vectors/crypto/fields.json'), true);
		return $vectors['cases'][$index]['ciphertext'];
	}//end rsaCiphertext()

	/**
	 * Build a Secret stub with an id.
	 *
	 * @param string $id The id
	 *
	 * @return Secret
	 */
	private function secret(string $id): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setName('x');
		return $secret;
	}//end secret()

	/**
	 * Build a Folder stub.
	 *
	 * @param string $id The id
	 * @param string $name The name
	 * @param string|null $parentId The parent id
	 *
	 * @return Folder
	 */
	private function folder(string $id, string $name, ?string $parentId): Folder {
		$folder = new Folder();
		$folder->setId($id);
		$folder->setName($name);
		$folder->setParentId($parentId);
		$folder->setOwnerType('user');
		$folder->setOwnerId('alice');
		return $folder;
	}//end folder()

	/**
	 * A valid encrypted item.
	 *
	 * @param string $name The name
	 * @param string|null $folder The folder path '/'-joined, or null
	 *
	 * @return array<string,mixed>
	 */
	private function item(string $name, ?string $folder = null): array {
		$item = ['name' => $name, 'key' => self::CIPHER, 'login' => self::CIPHER];
		if ($folder !== null) {
			$item['folderPath'] = explode('/', $folder);
		}

		return $item;
	}//end item()

	/**
	 * Commit returns per-index results; one bad item never fails its neighbours.
	 *
	 * @return void
	 */
	public function testPartialFailureReturnsPerIndexResults(): void {
		$secretService = $this->createMock(SecretService::class);
		$folderService = $this->createMock(FolderService::class);
		$folderService->method('listForUser')->willReturn([]);

		// The first item creates; the second has a missing name -> rejected.
		$secretService->method('assertActiveSuite');
		$secretService->method('create')->willReturnCallback(
			fn (array $data, string $userId) => $this->secret('s-' . $data['name'])
		);

		$service = new ImportService($secretService, $folderService, $this->createMock(LoggerInterface::class));

		$items = [$this->item('Good'), ['key' => self::CIPHER, 'name' => '']];
		$result = $service->commitChunk($items, 'alice');
		$results = $result['results'];

		$this->assertSame('created', $results[0]['status']);
		$this->assertSame('failed', $results[1]['status']);
		$this->assertSame(1, $results[1]['index']);
		$this->assertStringContainsStringIgnoringCase('name', $results[1]['error']);
	}//end testPartialFailureReturnsPerIndexResults()

	/**
	 * A restored login gets its extra website addresses once it is created;
	 * a malformed list fails that item before anything is written.
	 *
	 * @return void
	 */
	public function testExtraAddressesReachTheCreatedLoginAndAMalformedListFailsTheItem(): void {
		$secretService = $this->createMock(SecretService::class);
		$folderService = $this->createMock(FolderService::class);
		$folderService->method('listForUser')->willReturn([]);
		$secretService->expects($this->once())->method('create')->willReturnCallback(
			function (array $data, string $userId): Secret {
				$secret = $this->secret('s-' . $data['name']);
				$secret->setOwnerType('user');
				$secret->setOwnerId($userId);
				return $secret;
			}
		);
		$urlMapper = $this->createMock(SecretUrlMapper::class);
		$urlMapper->expects($this->once())->method('replaceForSecret')
			->with('s-Good', 'alice', ['https://login.example.com', 'https://example.net']);

		$service = new ImportService(
			$secretService,
			$folderService,
			$this->createMock(LoggerInterface::class),
			new SecretUrlService($urlMapper)
		);

		$good = $this->item('Good') + ['additionalUrls' => [' https://login.example.com ', 'https://example.net', 'HTTPS://example.net']];
		$bad  = $this->item('Bad') + ['additionalUrls' => 'https://example.org'];
		$results = $service->commitChunk([$good, $bad], 'alice')['results'];

		$this->assertSame('created', $results[0]['status']);
		$this->assertSame('failed', $results[1]['status']);
		$this->assertStringContainsString('additionalUrls', $results[1]['error']);
	}//end testExtraAddressesReachTheCreatedLoginAndAMalformedListFailsTheItem()

	/**
	 * The owner is the supplied session user; no owner param is honoured.
	 *
	 * @return void
	 */
	public function testOwnerDerivedFromSessionUser(): void {
		$secretService = $this->createMock(SecretService::class);
		$folderService = $this->createMock(FolderService::class);
		$folderService->method('listForUser')->willReturn([]);
		$secretService->method('assertActiveSuite');

		$secretService->expects($this->once())
			->method('create')
			->with($this->anything(), 'alice')
			->willReturn($this->secret('s1'));

		$service = new ImportService($secretService, $folderService, $this->createMock(LoggerInterface::class));
		// An attacker-supplied ownerId in the item must be ignored.
		$item = $this->item('Thing');
		$item['ownerId'] = 'mallory';
		$service->commitChunk([$item], 'alice');
	}//end testOwnerDerivedFromSessionUser()

	/**
	 * No active suite blocks the whole chunk (412-equivalent).
	 *
	 * @return void
	 */
	public function testNoActiveSuiteThrows(): void {
		$secretService = $this->createMock(SecretService::class);
		$folderService = $this->createMock(FolderService::class);
		$secretService->method('assertActiveSuite')
			->willThrowException(new SuiteBlockedException('No active encryption suite'));

		$service = new ImportService($secretService, $folderService, $this->createMock(LoggerInterface::class));

		$this->expectException(SuiteBlockedException::class);
		$service->commitChunk([$this->item('X')], 'alice');
	}//end testNoActiveSuiteThrows()

	/**
	 * A chunk over the item cap is rejected (413-equivalent).
	 *
	 * @return void
	 */
	public function testChunkOverCapThrows(): void {
		$service = new ImportService(
			$this->createMock(SecretService::class),
			$this->createMock(FolderService::class),
			$this->createMock(LoggerInterface::class)
		);

		$items = array_fill(0, (ImportService::MAX_ITEMS + 1), $this->item('X'));
		$this->expectException(\InvalidArgumentException::class);
		$service->commitChunk($items, 'alice');
	}//end testChunkOverCapThrows()

	/**
	 * A name fits the 255-character name column; a longer one is refused per
	 * item instead of failing at the database.
	 *
	 * @spec openspec/specs/item-name-limit/spec.md#requirement-a-name-has-at-most-255-characters
	 * @spec openspec/specs/item-name-limit/spec.md#scenario-import-a-name-that-is-too-long
	 *
	 * @return void
	 */
	public function testNameLongerThanTheColumnIsRefused(): void {
		$secretService = $this->createMock(SecretService::class);
		$folderService = $this->createMock(FolderService::class);
		$folderService->method('listForUser')->willReturn([]);
		$secretService->method('assertActiveSuite');
		$secretService->method('create')->willReturn($this->secret('s'));

		$service = new ImportService($secretService, $folderService, $this->createMock(LoggerInterface::class));

		$fits   = str_repeat('é', 255);
		$result = $service->commitChunk([$this->item($fits), $this->item($fits.'x')], 'alice');
		$this->assertSame('created', $result['results'][0]['status']);
		$this->assertSame('failed', $result['results'][1]['status']);
		$this->assertStringContainsString('255', $result['results'][1]['error']);
	}//end testNameLongerThanTheColumnIsRefused()

	/**
	 * Plaintext-shaped sensitive fields are rejected by the envelope check.
	 *
	 * @return void
	 */
	public function testPlaintextSensitiveFieldRejected(): void {
		$secretService = $this->createMock(SecretService::class);
		$folderService = $this->createMock(FolderService::class);
		$folderService->method('listForUser')->willReturn([]);
		$secretService->method('assertActiveSuite');
		$secretService->method('create')->willReturn($this->secret('s'));

		$service = new ImportService($secretService, $folderService, $this->createMock(LoggerInterface::class));

		// 'hunter2' is short/plaintext -> not a ciphertext envelope.
		$result = $service->commitChunk([['name' => 'X', 'key' => 'hunter2']], 'alice');
		$this->assertSame('failed', $result['results'][0]['status']);
		$this->assertStringContainsStringIgnoringCase('ciphertext', $result['results'][0]['error']);
	}//end testPlaintextSensitiveFieldRejected()

	/**
	 * An item's totp and passkeys reach the create call; an absent field and a
	 * literal '' both arrive as "not set".
	 *
	 * @return void
	 */
	public function testTotpAndPasskeysReachTheCreatedSecret(): void {
		$secretService = $this->createMock(SecretService::class);
		$folderService = $this->createMock(FolderService::class);
		$folderService->method('listForUser')->willReturn([]);
		$secretService->method('assertActiveSuite');

		$sent = [];
		$secretService->method('create')->willReturnCallback(
			function (array $data, string $userId) use (&$sent): Secret {
				$sent[] = $data;
				return $this->secret('s-' . $data['name']);
			}
		);

		$service = new ImportService($secretService, $folderService, $this->createMock(LoggerInterface::class));

		$withBoth = $this->item('Both') + ['totp' => self::rsaCiphertext(0), 'passkeys' => self::rsaCiphertext(1)];
		$cleared  = $this->item('Cleared') + ['totp' => '', 'passkeys' => ''];
		$result   = $service->commitChunk([$withBoth, $this->item('Neither'), $cleared], 'alice');

		$this->assertSame(['created', 'created', 'created'], array_column($result['results'], 'status'));
		$this->assertSame(self::rsaCiphertext(0), $sent[0]['totp']);
		$this->assertSame(self::rsaCiphertext(1), $sent[0]['passkeys']);
		$this->assertNull($sent[1]['totp']);
		$this->assertNull($sent[1]['passkeys']);
		$this->assertSame('', $sent[2]['totp']);
		$this->assertSame('', $sent[2]['passkeys']);
	}//end testTotpAndPasskeysReachTheCreatedSecret()

	/**
	 * A plaintext-shaped totp or passkeys fails the item, and nothing is created.
	 *
	 * @return void
	 */
	public function testPlaintextTotpOrPasskeysRejected(): void {
		$secretService = $this->createMock(SecretService::class);
		$folderService = $this->createMock(FolderService::class);
		$folderService->method('listForUser')->willReturn([]);
		$secretService->method('assertActiveSuite');
		$secretService->expects($this->never())->method('create');

		$service = new ImportService($secretService, $folderService, $this->createMock(LoggerInterface::class));

		// A bare base32 seed and base64 that is no RSA chunk list pass the
		// charset check the older fields get, and are still refused.
		$plaintext = [
			['totp' => 'otpauth://totp/x?secret=JBSWY3DPEHPK3PXP'],
			['totp' => 'JBSWY3DPEHPK3PXP'],
			['totp' => str_repeat('JBSWY3DPEHPK3PXP', 30)],
			['passkeys' => '[{"id":"x"}]'],
			['passkeys' => base64_encode(str_repeat('{"credentialId":"oKGio6SlpqeoqaqrrK2urw"}', 10))],
		];
		$items = array_map(fn (array $field): array => $this->item('X') + $field, $plaintext);
		$result = $service->commitChunk($items, 'alice');

		foreach ($plaintext as $index => $field) {
			$this->assertSame('failed', $result['results'][$index]['status'], (string)json_encode($field));
			$this->assertStringContainsString((string)array_key_first($field), $result['results'][$index]['error']);
		}
	}//end testPlaintextTotpOrPasskeysRejected()

	/**
	 * Folder paths are ensured idempotently: an existing folder is reused, a
	 * nested path is created, and a deeper path created once is cached.
	 *
	 * @return void
	 */
	public function testIdempotentNestedFolderEnsuring(): void {
		$secretService = $this->createMock(SecretService::class);
		$folderService = $this->createMock(FolderService::class);
		$secretService->method('assertActiveSuite');
		$secretService->method('create')->willReturn($this->secret('s'));

		// "Work" already exists; "CI" under it must be created exactly once.
		$existingWork = $this->folder('w1', 'Work', null);
		$folderService->method('listForUser')->willReturn([$existingWork]);

		$created = [];
		$folderService->method('create')->willReturnCallback(
			function (NewFolder $folder, string $userId) use (&$created) {
				$created[] = $folder->name;
				return $this->folder('c-' . $folder->name, $folder->name, $folder->parentId);
			}
		);

		$service = new ImportService($secretService, $folderService, $this->createMock(LoggerInterface::class));

		// Two items both in Work/CI: CI created once, Work never (it exists).
		$result = $service->commitChunk(
			[$this->item('A', 'Work/CI'), $this->item('B', 'Work/CI')],
			'alice'
		);

		$this->assertSame(['CI'], $created, 'CI created once; Work reused');
		$this->assertContains('Work/CI', $result['foldersCreated']);
	}//end testIdempotentNestedFolderEnsuring()

	/**
	 * A root-level item (no folder path) creates no folders.
	 *
	 * @return void
	 */
	public function testRootLevelItemCreatesNoFolders(): void {
		$secretService = $this->createMock(SecretService::class);
		$folderService = $this->createMock(FolderService::class);
		$secretService->method('assertActiveSuite');
		$secretService->method('create')->willReturn($this->secret('s'));
		$folderService->expects($this->never())->method('create');
		$folderService->method('listForUser')->willReturn([]);

		$service = new ImportService($secretService, $folderService, $this->createMock(LoggerInterface::class));
		$result = $service->commitChunk([$this->item('Root')], 'alice');
		$this->assertSame([], $result['foldersCreated']);
	}//end testRootLevelItemCreatesNoFolders()
	/**
	 * A suite that goes away mid-chunk fails the whole request instead of
	 * being reported against the one item.
	 *
	 * @return void
	 */
	public function testSuiteBlockedWhileCreatingAnItemFailsTheChunk(): void {
		$secretService = $this->createMock(SecretService::class);
		$secretService->method('create')->willThrowException(new SuiteBlockedException('Suite revoked'));
		$service = new ImportService($secretService, $this->createMock(FolderService::class), $this->createMock(LoggerInterface::class));

		$this->expectException(SuiteBlockedException::class);
		$this->expectExceptionMessage('Suite revoked');
		$service->commitChunk([$this->item('Root')], 'alice');
	}//end testSuiteBlockedWhileCreatingAnItemFailsTheChunk()

	/**
	 * Oversized names, URLs and ciphertexts, and a missing key, fail their own item with a
	 * specific message, and nothing is created for them.
	 *
	 * @return void
	 */
	public function testOversizedFieldsFailTheirItem(): void {
		$secretService = $this->createMock(SecretService::class);
		$secretService->expects($this->never())->method('create');
		$service = new ImportService($secretService, $this->createMock(FolderService::class), $this->createMock(LoggerInterface::class));

		$items = [
			$this->item(str_repeat('n', ImportService::MAX_NAME_LENGTH + 1)),
			$this->item('Url') + ['url' => str_repeat('u', ImportService::MAX_FIELD_LENGTH + 1)],
			['name' => 'Blob', 'key' => str_repeat('A', ImportService::MAX_BLOB_LENGTH + 1)],
			['name' => 'Keyless', 'key' => ''],
		];
		$results = $service->commitChunk($items, 'alice')['results'];

		$this->assertSame(
			[
				'Name exceeds the maximum length of 255 characters',
				'URL exceeds the maximum length',
				'key ciphertext exceeds the maximum length',
				'Missing encrypted key',
			],
			array_column($results, 'error')
		);
	}//end testOversizedFieldsFailTheirItem()
}//end class
