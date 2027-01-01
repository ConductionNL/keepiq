<?php

/**
 * Tests for the Keepiq reference provider and item lookup.
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Reference
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Reference;

use OCA\Keepiq\Db\Application;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Reference\KeepiqItemLookup;
use OCA\Keepiq\Reference\KeepiqLink;
use OCA\Keepiq\Reference\KeepiqLinkParser;
use OCA\Keepiq\Reference\KeepiqReferenceProvider;
use OCA\Keepiq\Service\ApplicationService;
use OCA\Keepiq\Service\FolderOwnershipGuard;
use OCA\Keepiq\Service\SecretService;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(KeepiqReferenceProvider::class)]
#[CoversClass(KeepiqItemLookup::class)]
#[UsesClass(KeepiqLink::class)]
#[UsesClass(KeepiqLinkParser::class)]
#[UsesClass(Secret::class)]
#[UsesClass(Folder::class)]
#[UsesClass(Application::class)]
final class KeepiqReferenceProviderTest extends TestCase {

	private const BASE = 'https://cloud.example.nl/apps/keepiq/';

	private SecretService&MockObject $secrets;
	private FolderOwnershipGuard&MockObject $folders;
	private KeepiqReferenceProvider $provider;

	protected function setUp(): void {
		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturnCallback(static fn (string $p): string => $p === '/' ? 'https://cloud.example.nl/' : 'https://cloud.example.nl' . $p);
		$urls->method('imagePath')->willReturn('/apps/keepiq/img/app-dark.svg');
		$l10n = $this->createStub(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$this->secrets = $this->createMock(SecretService::class);
		$this->folders = $this->createMock(FolderOwnershipGuard::class);
		$lookup = new KeepiqItemLookup(
			$this->secrets,
			$this->folders,
			$this->createStub(ApplicationService::class),
			$this->createStub(IGroupManager::class),
			$l10n,
		);
		$this->provider = new KeepiqReferenceProvider(new KeepiqLinkParser($urls), $lookup, $session, $urls, $l10n);
	}

	public function testSecretCardCarriesNameAndTypeAndNoSecretField(): void {
		$secret = new Secret();
		$secret->setName('Supplier portal');
		$secret->setUrl('https://portal.example.com/login');
		$secret->setLogin('enc:login');
		$secret->setKey('enc:key');
		$secret->setAdditionalFields('enc:fields');
		$secret->setTotp('enc:totp');
		$this->secrets->expects(self::once())->method('findReadable')->with('s-1', 'alice')->willReturn($secret);
		$this->secrets->expects(self::never())->method('get');

		$reference = $this->provider->resolveReference(self::BASE . 'secrets/s-1');

		self::assertSame('Supplier portal', $reference?->getTitle());
		self::assertSame('Secret', $reference?->getDescription());
		self::assertSame(KeepiqReferenceProvider::RICH_OBJECT_TYPE, $reference?->getRichObjectType());
		$serialised = json_encode($reference?->jsonSerialize());
		foreach (['portal.example.com', 'enc:login', 'enc:key', 'enc:fields', 'enc:totp'] as $field) {
			self::assertStringNotContainsString($field, (string) $serialised);
		}
	}

	public function testHiddenAndMissingSecretsGetTheSameNoAccessCard(): void {
		$this->secrets->method('findReadable')->willReturnCallback(static function (string $id): Secret {
			throw $id === 'hidden' ? new ForbiddenException('x') : new NotFoundException('x');
		});

		$hidden = $this->provider->resolveReference(self::BASE . 'secrets/hidden');
		$missing = $this->provider->resolveReference(self::BASE . 'secrets/missing');

		self::assertSame(KeepiqReferenceProvider::NO_ACCESS_TYPE, $hidden?->getRichObjectType());
		self::assertSame('No access', $hidden?->getTitle());
		self::assertSame(['app' => 'keepiq'], $hidden?->getRichObject());
		self::assertSame($hidden?->getRichObject(), $missing?->getRichObject());
		self::assertSame($hidden?->getTitle(), $missing?->getTitle());
	}

	public function testBearerLinksAreMatchedButNeverRead(): void {
		$this->secrets->expects(self::never())->method(self::anything());
		$this->folders->expects(self::never())->method(self::anything());

		foreach (['send/tok1', 'share/link/tok2', 'share/request/tok3'] as $route) {
			self::assertTrue($this->provider->matchReference(self::BASE . $route));
			$reference = $this->provider->resolveReference(self::BASE . $route);
			self::assertSame(KeepiqReferenceProvider::NO_ACCESS_TYPE, $reference?->getRichObjectType());
		}
	}

	public function testFolderCardAndCacheKeys(): void {
		$folder = new Folder();
		$folder->setName('Finance');
		$this->folders->expects(self::once())->method('requireOwned')->with('f-1', 'alice')->willReturn($folder);

		$reference = $this->provider->resolveReference(self::BASE . 'folders/f-1');

		self::assertSame('Finance', $reference?->getTitle());
		self::assertSame('Folder', $reference?->getDescription());
		self::assertSame('folder/f-1', $this->provider->getCachePrefix(self::BASE . 'folders/f-1'));
		self::assertSame('alice', $this->provider->getCacheKey(self::BASE . 'folders/f-1'));
	}

	public function testApplicationCardUsesTheAdminFlagAndHidesRefusals(): void {
		$application = new Application();
		$application->setName('Billing API');
		$applications = $this->createMock(ApplicationService::class);
		$applications->method('get')->willReturnCallback(static function (string $applicationId, string $userId, bool $isAdmin) use ($application): Application {
			if ($applicationId !== 'a-1' || $userId !== 'alice' || $isAdmin !== true) {
				throw new \InvalidArgumentException('Not authorized to view this application');
			}
			return $application;
		});
		$groups = $this->createStub(IGroupManager::class);
		$groups->method('isAdmin')->willReturn(true);
		$l10n = $this->createStub(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$lookup = new KeepiqItemLookup($this->secrets, $this->folders, $applications, $groups, $l10n);

		self::assertSame(['name' => 'Billing API', 'type' => 'Application'], $lookup->find(new KeepiqLink(KeepiqLink::KIND_APPLICATION, 'a-1'), 'alice'));
		self::assertNull($lookup->find(new KeepiqLink(KeepiqLink::KIND_APPLICATION, 'a-2'), 'alice'));
		self::assertNull($lookup->find(new KeepiqLink(KeepiqLink::KIND_BEARER, 'tok'), 'alice'));
	}

	public function testUnrelatedUrlIsNotMatched(): void {
		self::assertFalse($this->provider->matchReference('https://cloud.example.nl/apps/files/'));
		self::assertNull($this->provider->resolveReference('https://cloud.example.nl/apps/files/'));
	}
}
