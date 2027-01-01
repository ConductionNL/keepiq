<?php

/**
 * Unit tests for GdprService.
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

use DateTime;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Db\QuarantinedShareTargetMapper;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRequestMapper;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Service\GdprService;
use OCA\Keepiq\Service\SettingsService;
use OCA\Keepiq\Tests\Support\ShareTargetDatabase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Tests for GdprService::collectMetadata.
 */
#[AllowMockObjectsWithoutExpectations]
class GdprServiceTest extends TestCase {
	use ShareTargetDatabase;

	/**
	 * Build a service with all collaborator mocks.
	 *
	 * @return array{0:GdprService,1:SecretMapper,2:EncryptionSuiteMapper,3:SettingsService}
	 */
	private function build(): array {
		$secretMapper = $this->createMock(SecretMapper::class);
		$shareMapper = $this->createStub(ShareTargetMapper::class);
		$delegationMapper = $this->createStub(SecretDelegationMapper::class);
		$linkShareMapper = $this->createStub(LinkShareMapper::class);
		$requestMapper = $this->createStub(SecretRequestMapper::class);
		$suiteMapper = $this->createMock(EncryptionSuiteMapper::class);
		$settingsService = $this->createMock(SettingsService::class);

		$service = new GdprService(
			secretMapper: $secretMapper,
			shareMapper: $shareMapper,
			delegationMapper: $delegationMapper,
			linkShareMapper: $linkShareMapper,
			requestMapper: $requestMapper,
			suiteMapper: $suiteMapper,
			settingsService: $settingsService,
		);

		return [$service, $secretMapper, $suiteMapper, $settingsService];
	}//end build()

	/**
	 * collectMetadata returns every documented section and is versioned.
	 *
	 * @return void
	 */
	public function testCollectMetadataHasAllSections(): void {
		[$service, $secretMapper, $suiteMapper, $settingsService] = $this->build();
		$secretMapper->method('findAllByOwner')->willReturn([]);
		$suiteMapper->method('findByOwner')->willReturn([]);
		$settingsService->method('getUserPreferences')->willReturn(['default_view' => 'list']);

		$doc = $service->collectMetadata('alice');

		$this->assertSame('keepiq-gdpr-metadata', $doc['format']);
		$this->assertSame(1, $doc['version']);
		$this->assertSame('alice', $doc['subject']);
		foreach (['suites', 'sharesGiven', 'sharesReceived', 'delegations', 'linkShares', 'requests', 'settings', 'attachments', 'organisation'] as $section) {
			$this->assertArrayHasKey($section, $doc);
		}
		// The two notes say what the document leaves out, and why.
		$this->assertSame(['privateKeyExcluded', 'vaultHalf'], array_keys($doc['notes']));
		$this->assertStringContainsString('private-key blobs are excluded', $doc['notes']['privateKeyExcluded']);
		$this->assertStringContainsString('never produced server-side (ADR-003)', $doc['notes']['vaultHalf']);

		$this->assertSame(['default_view' => 'list'], $doc['settings']);
	}//end testCollectMetadataHasAllSections()

	/**
	 * Suite records exclude the encrypted private-key blob and carry the
	 * exclusion note.
	 *
	 * @return void
	 */
	public function testSuitePrivateKeyExcludedWithNote(): void {
		[$service, $secretMapper, $suiteMapper, $settingsService] = $this->build();
		$secretMapper->method('findAllByOwner')->willReturn([]);
		$settingsService->method('getUserPreferences')->willReturn([]);

		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$suite->setStatus('active');
		$suite->setCertificate('CERT-PEM');
		$suite->setPrivateKey('SUPER-SECRET-ENCRYPTED-KEY');
		$suiteMapper->method('findByOwner')->willReturn([$suite]);

		$doc = $service->collectMetadata('alice');

		$this->assertCount(1, $doc['suites']);
		$this->assertArrayNotHasKey('privateKey', $doc['suites'][0]);
		$this->assertSame('CERT-PEM', $doc['suites'][0]['certificate']);
		// The exclusion is documented inside the package.
		$this->assertArrayHasKey('privateKeyExcluded', $doc['notes']);
		// Defensive: the blob value never appears anywhere in the document.
		$this->assertStringNotContainsString('SUPER-SECRET-ENCRYPTED-KEY', json_encode($doc));
	}//end testSuitePrivateKeyExcludedWithNote()

	/**
	 * A link Alice made that a transfer handed to Dave is in Alice's export,
	 * flagged as handed over, and in Dave's without the flag. Neither export
	 * carries the token or the snapshot.
	 *
	 * @return void
	 */
	public function testAHandedOverLinkIsExportedToItsMakerAndItsHolder(): void {
		$link = new LinkShare();
		$link->setId('link-1');
		$link->setSecretId('sec-1');
		$link->setToken('THE-ACCESS-TOKEN');
		$link->setEncryptedSecretSnapshot('THE-SNAPSHOT');
		$link->setCreatedBy('dave');
		$link->setOriginalCreatedBy('alice');

		$secretMapper = $this->createStub(SecretMapper::class);
		$secretMapper->method('findAllByOwner')->willReturn([]);
		$suiteMapper = $this->createStub(EncryptionSuiteMapper::class);
		$suiteMapper->method('findByOwner')->willReturn([]);
		$settingsService = $this->createStub(SettingsService::class);
		$settingsService->method('getUserPreferences')->willReturn([]);
		$linkShareMapper = $this->createStub(LinkShareMapper::class);
		$linkShareMapper->method('findByCreatedBy')->willReturnCallback(
			static fn (string $userId): array => array_values(array_filter([$link], static fn (LinkShare $row): bool => $row->getCreatedBy() === $userId))
		);
		$linkShareMapper->method('findHeldOrMadeBy')->willReturnCallback(
			static fn (string $userId): array => array_values(array_filter([$link], static fn (LinkShare $row): bool => in_array($userId, [$row->getCreatedBy(), $row->getOriginalCreatedBy()], true)))
		);

		$service = new GdprService(
			secretMapper: $secretMapper,
			shareMapper: $this->createStub(ShareTargetMapper::class),
			delegationMapper: $this->createStub(SecretDelegationMapper::class),
			linkShareMapper: $linkShareMapper,
			requestMapper: $this->createStub(SecretRequestMapper::class),
			suiteMapper: $suiteMapper,
			settingsService: $settingsService,
		);

		$alices = $service->collectMetadata('alice');
		$daves = $service->collectMetadata('dave');

		$this->assertCount(1, $alices['linkShares']);
		$this->assertSame('link-1', $alices['linkShares'][0]['id']);
		$this->assertTrue($alices['linkShares'][0]['handedOver']);
		$this->assertCount(1, $daves['linkShares']);
		$this->assertSame('link-1', $daves['linkShares'][0]['id']);
		$this->assertFalse($daves['linkShares'][0]['handedOver']);
		foreach ([$alices, $daves] as $doc) {
			$this->assertStringNotContainsString('THE-ACCESS-TOKEN', json_encode($doc));
			$this->assertStringNotContainsString('THE-SNAPSHOT', json_encode($doc));
		}
	}//end testAHandedOverLinkIsExportedToItsMakerAndItsHolder()

	/**
	 * The collector is strictly self-scoped: the userId drives every lookup.
	 *
	 * @return void
	 */
	public function testStrictlySelfScoped(): void {
		[$service, $secretMapper, $suiteMapper, $settingsService] = $this->build();
		$secretMapper->expects($this->once())
			->method('findAllByOwner')
			->with('user', 'alice')
			->willReturn([]);
		$suiteMapper->expects($this->once())
			->method('findByOwner')
			->with('user', 'alice')
			->willReturn([]);
		$settingsService->expects($this->once())
			->method('getUserPreferences')
			->with('alice')
			->willReturn([]);

		$service->collectMetadata('alice');
	}//end testStrictlySelfScoped()

	/**
	 * Quarantined share rows (GHSA-m5p9-6pw7-pf3g) that name the subject, as
	 * the owner of their source or as their recipient, are exported and
	 * flagged; live rows are flagged as not quarantined.
	 *
	 * @return void
	 */
	public function testExportsQuarantinedRowsNamingTheSubjectFlagged(): void {
		$this->openDatabase();
		try {
			$subject = $this->user('subject');
			$other   = $this->user('other');
			$now     = new DateTime();
			$source  = $this->insertSecret(ownerId: $subject, createdAt: $now);
			foreach ([false, true] as $quarantined) {
				$recipient = $this->user('recipient');
				$this->insertShareTarget(
					sourceSecretId: $source->getId(),
					targetUserId: $recipient,
					secretId: $this->insertSecret(ownerId: $recipient, createdAt: $now)->getId(),
					createdBy: $subject,
					createdAt: $now,
					quarantined: $quarantined,
				);
			}

			$planted = $this->insertShareTarget(
				sourceSecretId: $this->insertSecret(ownerId: $other, createdAt: $now)->getId(),
				targetUserId: $subject,
				secretId: $this->insertSecret(ownerId: $subject, createdAt: $now)->getId(),
				createdBy: $other,
				createdAt: $now,
				quarantined: true,
			);

			$doc = (new GdprService(
				secretMapper: new SecretMapper(db: $this->db),
				shareMapper: new ShareTargetMapper(db: $this->db),
				delegationMapper: $this->createStub(SecretDelegationMapper::class),
				linkShareMapper: $this->createStub(LinkShareMapper::class),
				requestMapper: $this->createStub(SecretRequestMapper::class),
				suiteMapper: $this->createStub(EncryptionSuiteMapper::class),
				settingsService: $this->createStub(SettingsService::class),
				quarantinedMapper: new QuarantinedShareTargetMapper(db: $this->db),
			))->collectMetadata($subject);

			$this->assertSame([false, true], array_column($doc['sharesGiven'], 'quarantined'));
			$this->assertCount(1, $doc['sharesReceived']);
			$this->assertSame($planted->getSecretId(), $doc['sharesReceived'][0]['recipientCopyId']);
			$this->assertTrue($doc['sharesReceived'][0]['quarantined']);
		} finally {
			$this->closeDatabase();
		}
	}//end testExportsQuarantinedRowsNamingTheSubjectFlagged()
}//end class
