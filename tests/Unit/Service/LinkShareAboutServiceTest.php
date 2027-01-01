<?php

/**
 * Tests for LinkShareAboutService.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretType;
use OCA\Keepiq\Db\SecretTypeMapper;
use OCA\Keepiq\Service\LinkShareAboutService;
use OCA\Keepiq\Service\LinkShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * REQ-KSR-002: the metadata of a live share, never the value, no use counted.
 */
#[AllowMockObjectsWithoutExpectations]
class LinkShareAboutServiceTest extends TestCase {

	private LinkShareService&MockObject $linkShareService;

	private SecretMapper&Stub $secretMapper;

	private IUserManager&MockObject $userManager;

	private LinkShareAboutService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->linkShareService = $this->createMock(LinkShareService::class);
		$this->secretMapper     = $this->createStub(SecretMapper::class);
		$this->userManager      = $this->createMock(IUserManager::class);
		$this->service          = new LinkShareAboutService(
			linkShareService: $this->linkShareService,
			secretMapper: $this->secretMapper,
			userManager: $this->userManager,
		);
	}//end setUp()

	private function share(): LinkShare {
		$share = new LinkShare();
		$share->setSecretId('s-1');
		$share->setCreatedBy('noor');
		$share->setRecipientName('Fatima el Idrissi');
		$share->setEnvironment('Zuiddrecht productie');
		$share->setNote('De login voor de nieuwe omgeving.');
		$share->setEncryptedSecretSnapshot('ciphertext');
		$share->setArgon2idSalt('salt');
		$share->setExpiresAt(new DateTime('2026-12-21T10:00:00+00:00'));
		$share->setCreatedAt(new DateTime('2026-12-14T09:12:00+00:00'));
		return $share;
	}//end share()

	public function testALiveShareAnswersItsMetadataAndNeverTheValue(): void {
		$this->linkShareService->method('getByToken')->willReturnMap([['tok', $this->share()]]);
		$this->linkShareService->expects($this->never())->method('serve');
		$secret = new Secret();
		$secret->setName('Beheeraccount Nextcloud');
		$secret->setTypeId('login');
		$this->secretMapper->method('findById')->willReturnMap([['s-1', $secret]]);
		$this->userManager->method('getDisplayName')->willReturnMap([['noor', 'Noor de Vries']]);

		$about = $this->service->about(token: 'tok');

		$this->assertSame('Noor de Vries', $about['senderName']);
		$this->assertSame('Beheeraccount Nextcloud', $about['label']);
		$this->assertSame('login', $about['type']);
		$this->assertSame('Fatima el Idrissi', $about['recipientName']);
		$this->assertSame('Zuiddrecht productie', $about['environment']);
		$this->assertSame('De login voor de nieuwe omgeving.', $about['note']);
		$this->assertSame('2026-12-21T10:00:00+00:00', $about['expiresAt']);
		$this->assertSame('2026-12-14T09:12:00+00:00', $about['createdAt']);
		$this->assertStringNotContainsString('ciphertext', json_encode($about));
		$this->assertStringNotContainsString('salt', json_encode($about));
	}//end testALiveShareAnswersItsMetadataAndNeverTheValue()

	public function testADeadTokenThrowsLikeServe(): void {
		$this->linkShareService->method('getByToken')->willThrowException(new RuntimeException('Link not found or expired'));

		$this->expectException(RuntimeException::class);
		$this->service->about(token: 'dead');
	}//end testADeadTokenThrowsLikeServe()

	public function testADeletedSecretAndADeletedSenderLeaveTheirFieldsEmpty(): void {
		$share = $this->share();
		$share->setOriginalCreatedBy(LinkShareMapper::DELETED_ACCOUNT_MARKER);
		$this->linkShareService->method('getByToken')->willReturn($share);
		$this->secretMapper->method('findById')->willThrowException(new DoesNotExistException('gone'));
		$this->userManager->expects($this->never())->method('getDisplayName');

		$about = $this->service->about(token: 'tok');

		$this->assertNull($about['senderName']);
		$this->assertNull($about['label']);
		$this->assertSame('Fatima el Idrissi', $about['recipientName']);
	}//end testADeletedSecretAndADeletedSenderLeaveTheirFieldsEmpty()

	public function testTheAnswerNamesTheTypeForThePublicPage(): void {
		$typeMapper = $this->createStub(SecretTypeMapper::class);
		$type       = new SecretType();
		$type->setLabel('API key');
		$typeMapper->method('findById')->willReturnMap([['t-api', $type]]);
		$service = new LinkShareAboutService(
			linkShareService: $this->linkShareService,
			secretMapper: $this->secretMapper,
			userManager: $this->userManager,
			typeMapper: $typeMapper,
		);
		$this->linkShareService->method('getByToken')->willReturn($this->share());
		$secret = new Secret();
		$secret->setName('API-sleutel OpenRegister');
		$secret->setTypeId('t-api');
		$this->secretMapper->method('findById')->willReturn($secret);

		$about = $service->about(token: 'tok');

		$this->assertSame('t-api', $about['type']);
		$this->assertSame('API key', $about['typeName']);
	}//end testTheAnswerNamesTheTypeForThePublicPage()

	public function testAnUnknownTypeHasNoName(): void {
		$typeMapper = $this->createStub(SecretTypeMapper::class);
		$typeMapper->method('findById')->willThrowException(new DoesNotExistException('gone'));
		$service = new LinkShareAboutService(
			linkShareService: $this->linkShareService,
			secretMapper: $this->secretMapper,
			userManager: $this->userManager,
			typeMapper: $typeMapper,
		);
		$this->linkShareService->method('getByToken')->willReturn($this->share());
		$secret = new Secret();
		$secret->setName('Beheeraccount Nextcloud');
		$secret->setTypeId('t-gone');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->assertNull(actual: $service->about(token: 'tok')['typeName']);
	}//end testAnUnknownTypeHasNoName()
}//end class
