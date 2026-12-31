<?php

/**
 * Unit tests for LinkShareService.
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
use InvalidArgumentException;
use OCA\Keepiq\Db\GroupShare;
use OCA\Keepiq\Db\GroupShareMapper;
use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretDelegation;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Service\LinkShareService;
use OCA\Keepiq\Service\NewLinkShare;
use OCA\Keepiq\Service\ShareAuthorizationService;
use OCA\Keepiq\Service\ShareGrantReader;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCA\Keepiq\Service\WriteLockService;
use OCA\Keepiq\Tests\Support\ShareRowJudgeFixture;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\IGroupManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for LinkShareService.
 */
#[AllowMockObjectsWithoutExpectations]
class LinkShareServiceTest extends TestCase {
	use ShareRowJudgeFixture;

	/**
	 * The service under test.
	 *
	 * @var LinkShareService
	 */
	private LinkShareService $service;

	/**
	 * The mocked mapper.
	 *
	 * @var LinkShareMapper
	 */
	private LinkShareMapper $mapper;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(LinkShareMapper::class);
		$logger = $this->createStub(LoggerInterface::class);

		// The REAL authorization service over mocked mappers (keepiq#214):
		// every secret is alice's own unless a test says otherwise.
		$this->secrets = $this->createMock(SecretMapper::class);
		$this->secrets->method('findById')->willReturnCallback(
			fn (string $id): Secret => ($this->secretRows[$id] ?? $this->secret(id: $id, ownerId: 'alice'))
		);
		$this->delegations = $this->createMock(SecretDelegationMapper::class);
		$this->delegations->method('findActiveBySecretAndUser')->willReturnCallback(
			function (string $secretId, string $userId): SecretDelegation {
				if (in_array($secretId . '/' . $userId, $this->delegates, true) === true) {
					return new SecretDelegation();
				}

				throw new DoesNotExistException('none');
			}
		);
		$this->shareTargets = $this->createMock(ShareTargetMapper::class);
		$this->shareTargets->method('findByRecipientSecret')->willReturnCallback(
			function (string $copyId): ShareTarget {
				if (isset($this->copies[$copyId]) === false) {
					throw new DoesNotExistException('not a copy');
				}

				// A real row: its target holds the copy it names.
				$row = new ShareTarget();
				$row->setSourceSecretId($this->copies[$copyId]);
				$row->setTargetUserId((string)($this->secretRows[$copyId] ?? null)?->getOwnerId());
				$row->setSecretId($copyId);
				return $row;
			}
		);
		// A user's own copy of a source: the copies of it whose row they own.
		$this->shareTargets->method('findBySourceSecretAndTargetUser')->willReturnCallback(
			function (string $sourceSecretId, string $targetUserId): ShareTarget {
				$own = array_keys(array_filter(
					$this->copies,
					fn (string $source, string $copyId): bool => $source === $sourceSecretId
						&& ($this->secretRows[$copyId] ?? null)?->getOwnerId() === $targetUserId,
					ARRAY_FILTER_USE_BOTH
				));
				if (count($own) > 1) {
					throw new MultipleObjectsReturnedException('two copies');
				}

				if ($own === []) {
					throw new DoesNotExistException('no copy');
				}

				$row = new ShareTarget();
				$row->setSourceSecretId($sourceSecretId);
				$row->setTargetUserId($targetUserId);
				$row->setSecretId((string)$own[0]);
				$row->setExpiresAt($this->rowEndsAt[$own[0]] ?? null);
				return $row;
			}
		);

		$this->service = new LinkShareService(
			mapper: $this->mapper,
			logger: $logger,
			writeLockService: $this->createStub(WriteLockService::class),
			shareAuth: new ShareAuthorizationService(
				secretMapper: $this->secrets,
				delegationMapper: $this->delegations,
				rowJudge: $this->shareRowJudge(targets: $this->shareTargets, secrets: $this->secrets),
			),
		);
	}//end setUp()

	/**
	 * Secret rows by id that override the alice-owned default.
	 *
	 * @var array<string,Secret>
	 */
	private array $secretRows = [];

	/**
	 * Active delegations as "secretId/userId".
	 *
	 * @var string[]
	 */
	private array $delegates = [];

	/**
	 * Received copies: copy id => source secret id.
	 *
	 * @var array<string,string>
	 */
	private array $copies = [];

	/**
	 * The end date of a copy's direct share row: copy id => end date.
	 *
	 * @var array<string,DateTime>
	 */
	private array $rowEndsAt = [];

	/**
	 * The mocked secret mapper.
	 *
	 * @var SecretMapper
	 */
	private SecretMapper $secrets;

	/**
	 * The mocked delegation mapper.
	 *
	 * @var SecretDelegationMapper
	 */
	private SecretDelegationMapper $delegations;

	/**
	 * The mocked share-target mapper.
	 *
	 * @var ShareTargetMapper
	 */
	private ShareTargetMapper $shareTargets;

	/**
	 * Build a user-owned secret row.
	 *
	 * @param string $id The secret id
	 * @param string $ownerId The owner
	 *
	 * @return Secret
	 */
	private function secret(string $id, string $ownerId): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setOwnerType('user');
		$secret->setOwnerId($ownerId);
		return $secret;
	}//end secret()

	/**
	 * Create a link share as $userId for $secretId with valid fields.
	 *
	 * @param string $secretId The secret id
	 * @param string $userId The acting user
	 *
	 * @return LinkShare
	 */
	private function createAs(string $secretId, string $userId): LinkShare {
		return $this->service->create(
			link: new NewLinkShare(
				secretId: $secretId,
				encryptedSnapshot: 'the-blob',
				salt: 'the-salt',
				encryptionSuiteId: 'suite-1',
				usageLimit: 1,
				expiresAt: null,
				userId: $userId
			)
		);
	}//end createAs()

	/**
	 * The owner may create a link share (keepiq#214).
	 *
	 * @return void
	 */
	public function testTheOwnerMayCreateALinkShare(): void {
		$this->mapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$this->assertSame('alice', $this->createAs(secretId: 'secret-1', userId: 'alice')->getCreatedBy());
	}//end testTheOwnerMayCreateALinkShare()

	/**
	 * A recipient whose share permits re-sharing (an active delegate) may
	 * create one from their own copy, which is judged by its source.
	 *
	 * @return void
	 */
	public function testADelegateMayCreateALinkShareFromTheirCopy(): void {
		$this->secretRows['copy-bob'] = $this->secret(id: 'copy-bob', ownerId: 'bob');
		$this->copies['copy-bob'] = 'secret-1';
		$this->delegates[] = 'secret-1/bob';
		$this->mapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$this->assertSame('bob', $this->createAs(secretId: 'copy-bob', userId: 'bob')->getCreatedBy());
	}//end testADelegateMayCreateALinkShareFromTheirCopy()

	/**
	 * A delegate who names the SOURCE is judged on their own copy: a use-only
	 * copy may not leave as a link, whichever id the delegate names.
	 *
	 * @return void
	 */
	public function testADelegateNamingTheSourceIsJudgedOnTheirOwnRestrictedCopy(): void {
		$copy = $this->secret(id: 'copy-bob', ownerId: 'bob');
		$copy->setUseOnly(true);
		$this->secretRows['copy-bob'] = $copy;
		$this->copies['copy-bob'] = 'secret-1';
		$this->delegates[] = 'secret-1/bob';
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(\InvalidArgumentException::class);
		$this->createAs(secretId: 'secret-1', userId: 'bob');
	}//end testADelegateNamingTheSourceIsJudgedOnTheirOwnRestrictedCopy()

	/**
	 * A delegate naming another recipient's copy of the same source does not
	 * reach the source through it, as on register-batch: only the delegate's
	 * own copy resolves, so the link row never hangs on someone else's secret.
	 *
	 * @return void
	 */
	public function testADelegateMayNotShareFromAnotherRecipientsCopy(): void {
		$this->secretRows['copy-dave'] = $this->secret(id: 'copy-dave', ownerId: 'dave');
		$this->secretRows['copy-carol'] = $this->secret(id: 'copy-carol', ownerId: 'carol');
		$this->copies['copy-dave'] = 'secret-1';
		$this->copies['copy-carol'] = 'secret-1';
		$this->delegates[] = 'secret-1/dave';
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(DoesNotExistException::class);
		$this->createAs(secretId: 'copy-carol', userId: 'dave');
	}//end testADelegateMayNotShareFromAnotherRecipientsCopy()

	/**
	 * An active delegate who holds no copy of the source (it was revoked or it
	 * expired) has no grant left to share from: refused.
	 *
	 * @return void
	 */
	public function testADelegateWithNoCopyIsRefused(): void {
		$this->delegates[] = 'secret-1/dave';
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(\InvalidArgumentException::class);
		$this->createAs(secretId: 'secret-1', userId: 'dave');
	}//end testADelegateWithNoCopyIsRefused()

	/**
	 * A delegate with two copies of the source has no single grant to judge:
	 * refused.
	 *
	 * @return void
	 */
	public function testADelegateWithTwoCopiesIsRefused(): void {
		$this->secretRows['copy-dave-1'] = $this->secret(id: 'copy-dave-1', ownerId: 'dave');
		$this->secretRows['copy-dave-2'] = $this->secret(id: 'copy-dave-2', ownerId: 'dave');
		$this->copies['copy-dave-1'] = 'secret-1';
		$this->copies['copy-dave-2'] = 'secret-1';
		$this->delegates[] = 'secret-1/dave';
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(\InvalidArgumentException::class);
		$this->createAs(secretId: 'secret-1', userId: 'dave');
	}//end testADelegateWithTwoCopiesIsRefused()

	/**
	 * A link share service whose authorization judges a delegate by the grants
	 * reaching their copy: secret-1 is shared use-only and permanently with
	 * the group `team`, which bob is in.
	 *
	 * @return LinkShareService
	 */
	private function serviceJudgingGrants(): LinkShareService {
		$useOnly = new GroupShare();
		$useOnly->setId('gs-team');
		$useOnly->setSecretId('secret-1');
		$useOnly->setGroupId('team');
		$useOnly->setUseOnly(true);
		$groupShares = $this->createMock(GroupShareMapper::class);
		$groupShares->method('findBySecret')->willReturn([$useOnly]);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->willReturnCallback(static fn (string $userId, string $groupId): bool => $userId === 'bob' && $groupId === 'team');
		$teamFolders = $this->createMock(TeamFolderQueryService::class);
		$teamFolders->method('coveringMemberships')->willReturn([]);

		return new LinkShareService(
			mapper: $this->mapper,
			logger: $this->createStub(LoggerInterface::class),
			writeLockService: $this->createStub(WriteLockService::class),
			shareAuth: new ShareAuthorizationService(
				secretMapper: $this->secrets,
				delegationMapper: $this->delegations,
				rowJudge: $this->shareRowJudge(targets: $this->shareTargets, secrets: $this->secrets),
				grants: new ShareGrantReader(
					secretMapper: $this->secrets,
					groupShareMapper: $groupShares,
					teamFolders: $teamFolders,
					groupManager: $groups,
				),
			),
		);
	}//end serviceJudgingGrants()

	/**
	 * A delegate needs one grant unrestricted on its own (GHSA-m5p9-6pw7-pf3g):
	 * bob's full direct share ends tomorrow and his group's share is use-only
	 * and permanent. His copy combines them into full and permanent, but
	 * neither grant is, so he may not make a link from it.
	 *
	 * @return void
	 */
	public function testADelegateWhoseGrantsAreOnlyUnrestrictedCombinedIsRefused(): void {
		$this->secretRows['copy-bob'] = $this->secret(id: 'copy-bob', ownerId: 'bob');
		$this->copies['copy-bob'] = 'secret-1';
		$this->rowEndsAt['copy-bob'] = new DateTime('+1 day');
		$this->delegates[] = 'secret-1/bob';
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage(Secret::ONWARD_SHARE_REFUSAL);
		$this->serviceJudgingGrants()->create(
			link: new NewLinkShare(
				secretId: 'copy-bob',
				encryptedSnapshot: 'the-blob',
				salt: 'the-salt',
				encryptionSuiteId: 'suite-1',
				usageLimit: 1,
				expiresAt: null,
				userId: 'bob'
			)
		);
	}//end testADelegateWhoseGrantsAreOnlyUnrestrictedCombinedIsRefused()

	/**
	 * The same delegate with a permanent full direct share has a grant
	 * unrestricted on its own, so the use-only group share does not stop them.
	 *
	 * @return void
	 */
	public function testADelegateWithOneUnrestrictedGrantMayCreateALink(): void {
		$this->secretRows['copy-bob'] = $this->secret(id: 'copy-bob', ownerId: 'bob');
		$this->copies['copy-bob'] = 'secret-1';
		$this->delegates[] = 'secret-1/bob';
		$this->mapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$link = $this->serviceJudgingGrants()->create(
			link: new NewLinkShare(
				secretId: 'copy-bob',
				encryptedSnapshot: 'the-blob',
				salt: 'the-salt',
				encryptionSuiteId: 'suite-1',
				usageLimit: 1,
				expiresAt: null,
				userId: 'bob'
			)
		);

		$this->assertSame('bob', $link->getCreatedBy());
	}//end testADelegateWithOneUnrestrictedGrantMayCreateALink()

	/**
	 * A plain recipient owns their copy row, but the copy's source is not
	 * theirs and they hold no delegation: refused, nothing written.
	 *
	 * @return void
	 */
	public function testAPlainRecipientIsRefused(): void {
		$this->secretRows['copy-carol'] = $this->secret(id: 'copy-carol', ownerId: 'carol');
		$this->copies['copy-carol'] = 'secret-1';
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(DoesNotExistException::class);
		$this->createAs(secretId: 'copy-carol', userId: 'carol');
	}//end testAPlainRecipientIsRefused()

	/**
	 * A stranger naming someone else's secret is refused, nothing written.
	 *
	 * @return void
	 */
	public function testAStrangerIsRefused(): void {
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(DoesNotExistException::class);
		$this->createAs(secretId: 'secret-1', userId: 'mallory');
	}//end testAStrangerIsRefused()

	/**
	 * A secret that does not exist gets the same refusal as a foreign one.
	 *
	 * @return void
	 */
	public function testAMissingSecretIsRefusedTheSameWay(): void {
		$secrets = $this->createStub(SecretMapper::class);
		$secrets->method('findById')->willThrowException(new DoesNotExistException('gone'));
		$service = new LinkShareService(
			mapper: $this->mapper,
			logger: $this->createStub(LoggerInterface::class),
			writeLockService: $this->createStub(WriteLockService::class),
			shareAuth: new ShareAuthorizationService(
				secretMapper: $secrets,
				delegationMapper: $this->delegations,
				rowJudge: $this->shareRowJudge(targets: $this->shareTargets, secrets: $secrets),
			),
		);
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(DoesNotExistException::class);
		$service->create(
			link: new NewLinkShare(
				secretId: 'nope',
				encryptedSnapshot: 'the-blob',
				salt: 'the-salt',
				encryptionSuiteId: 'suite-1',
				usageLimit: 1,
				expiresAt: null,
				userId: 'alice'
			)
		);
	}//end testAMissingSecretIsRefusedTheSameWay()

	/**
	 * Build a LinkShare entity with sensible defaults for tests.
	 *
	 * @param array<string,mixed> $overrides Field overrides
	 *
	 * @return LinkShare
	 */
	private function makeShare(array $overrides = []): LinkShare {
		$share = new LinkShare();
		$share->setId($overrides['id'] ?? 'ls-1');
		$share->setSecretId($overrides['secretId'] ?? 'secret-1');
		$share->setToken($overrides['token'] ?? 'tok-1');
		$share->setEncryptedSecretSnapshot($overrides['blob'] ?? 'blob');
		$share->setArgon2idSalt($overrides['salt'] ?? 'salt');
		$share->setEncryptionSuiteId($overrides['suiteId'] ?? 'suite-1');
		$share->setUsageLimit($overrides['usageLimit'] ?? 3);
		$share->setUsageCount($overrides['usageCount'] ?? 0);
		$share->setFailedAttempts($overrides['failedAttempts'] ?? 0);
		$share->setCreatedBy($overrides['createdBy'] ?? 'alice');
		$share->setCreatedAt(new DateTime());
		if (array_key_exists('expiresAt', $overrides) === true) {
			$share->setExpiresAt($overrides['expiresAt']);
		}

		return $share;
	}//end makeShare()

	/**
	 * Test create generates a 32-char hex token and persists the row.
	 *
	 * @return void
	 */
	public function testCreateGeneratesTokenAndPersists(): void {
		$captured = null;
		$this->mapper->expects($this->once())
			->method('insert')
			->willReturnCallback(
				function (LinkShare $share) use (&$captured) {
					$captured = $share;
					return $share;
				}
			);

		$result = $this->service->create(
			link: new NewLinkShare(
				secretId: 'secret-9',
				encryptedSnapshot: 'the-blob',
				salt: 'the-salt',
				encryptionSuiteId: 'suite-42',
				usageLimit: 5,
				expiresAt: null,
				userId: 'alice'
			)
		);

		$this->assertSame('secret-9', $result->getSecretId());
		$this->assertSame(5, $result->getUsageLimit());
		$this->assertSame(0, $result->getUsageCount());
		$this->assertSame('alice', $result->getCreatedBy());
		// 128 bits of entropy = 32 hex chars.
		$this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $result->getToken());
		$this->assertSame($captured, $result);
	}//end testCreateGeneratesTokenAndPersists()

	/**
	 * A link share whose end date has already passed is refused before anything is stored.
	 *
	 * @return void
	 */
	public function testCreateRejectsAnEndDateInThePast(): void {
		$this->mapper->expects($this->never())->method('insert');
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The end date must lie in the future');

		$this->service->create(
			link: new NewLinkShare(
				secretId: 'secret-9',
				encryptedSnapshot: 'the-blob',
				salt: 'the-salt',
				encryptionSuiteId: 'suite-42',
				usageLimit: 1,
				expiresAt: new DateTime('-1 day'),
				userId: 'alice'
			)
		);
	}//end testCreateRejectsAnEndDateInThePast()

	/**
	 * A link share with an end date in the future is stored with that end date.
	 *
	 * @return void
	 */
	public function testCreateKeepsAnEndDateInTheFuture(): void {
		$this->mapper->expects($this->once())->method('insert')->willReturnArgument(0);
		$end = new DateTime('+2 days');

		$result = $this->service->create(
			link: new NewLinkShare(
				secretId: 'secret-9',
				encryptedSnapshot: 'the-blob',
				salt: 'the-salt',
				encryptionSuiteId: 'suite-42',
				usageLimit: 1,
				expiresAt: $end,
				userId: 'alice'
			)
		);

		$this->assertSame($end, $result->getExpiresAt());
	}//end testCreateKeepsAnEndDateInTheFuture()

	/**
	 * Test create rejects a usage limit below the minimum.
	 *
	 * @return void
	 */
	public function testCreateRejectsUsageLimitZero(): void {
		$this->mapper->expects($this->never())->method('insert');
		$this->expectException(InvalidArgumentException::class);

		$this->service->create(
			link: new NewLinkShare(
				secretId: 'secret-1',
				encryptedSnapshot: 'blob',
				salt: 'salt',
				encryptionSuiteId: 'suite-1',
				usageLimit: 0,
				expiresAt: null,
				userId: 'alice'
			)
		);
	}//end testCreateRejectsUsageLimitZero()

	/**
	 * Test create rejects a usage limit above the maximum.
	 *
	 * @return void
	 */
	public function testCreateRejectsUsageLimitEleven(): void {
		$this->mapper->expects($this->never())->method('insert');
		$this->expectException(InvalidArgumentException::class);

		$this->service->create(
			link: new NewLinkShare(
				secretId: 'secret-1',
				encryptedSnapshot: 'blob',
				salt: 'salt',
				encryptionSuiteId: 'suite-1',
				usageLimit: 11,
				expiresAt: null,
				userId: 'alice'
			)
		);
	}//end testCreateRejectsUsageLimitEleven()

	/**
	 * Test create rejects missing required fields.
	 *
	 * @return void
	 */
	public function testCreateRejectsEmptySnapshot(): void {
		$this->mapper->expects($this->never())->method('insert');
		$this->expectException(InvalidArgumentException::class);

		$this->service->create(
			link: new NewLinkShare(
				secretId: 'secret-1',
				encryptedSnapshot: '',
				salt: 'salt',
				encryptionSuiteId: 'suite-1',
				usageLimit: 1,
				expiresAt: null,
				userId: 'alice'
			)
		);
	}//end testCreateRejectsEmptySnapshot()

	/**
	 * Test getByToken returns a valid link share.
	 *
	 * @return void
	 */
	public function testGetByTokenReturnsValidShare(): void {
		$share = $this->makeShare(['token' => 'good', 'usageCount' => 1, 'usageLimit' => 3]);
		$this->mapper->method('findByToken')->willReturnMap([['good', $share]]);

		$result = $this->service->getByToken('good');

		$this->assertSame('good', $result->getToken());
	}//end testGetByTokenReturnsValidShare()

	/**
	 * Test getByToken throws when the token does not exist.
	 *
	 * @return void
	 */
	public function testGetByTokenThrowsWhenMissing(): void {
		$this->mapper->method('findByToken')->willThrowException(new DoesNotExistException('nope'));
		$this->expectException(RuntimeException::class);

		$this->service->getByToken('missing');
	}//end testGetByTokenThrowsWhenMissing()

	/**
	 * Test getByToken deletes and throws when usage is exhausted.
	 *
	 * @return void
	 */
	public function testGetByTokenThrowsAndDeletesWhenUsageExhausted(): void {
		$share = $this->makeShare(['usageCount' => 3, 'usageLimit' => 3]);
		$this->mapper->method('findByToken')->willReturn($share);
		$this->mapper->expects($this->once())->method('delete')->with($share);

		$this->expectException(RuntimeException::class);
		$this->service->getByToken('exhausted');
	}//end testGetByTokenThrowsAndDeletesWhenUsageExhausted()

	/**
	 * Test getByToken deletes and throws when expired.
	 *
	 * @return void
	 */
	public function testGetByTokenThrowsAndDeletesWhenExpired(): void {
		$share = $this->makeShare(['expiresAt' => new DateTime('2000-01-01')]);
		$this->mapper->method('findByToken')->willReturn($share);
		$this->mapper->expects($this->once())->method('delete')->with($share);

		$this->expectException(RuntimeException::class);
		$this->service->getByToken('expired');
	}//end testGetByTokenThrowsAndDeletesWhenExpired()

	/**
	 * Test getByToken deletes and throws when brute-force threshold reached.
	 *
	 * @return void
	 */
	public function testGetByTokenThrowsAndDeletesWhenBruteForced(): void {
		$share = $this->makeShare(['failedAttempts' => 5]);
		$this->mapper->method('findByToken')->willReturn($share);
		$this->mapper->expects($this->once())->method('delete')->with($share);

		$this->expectException(RuntimeException::class);
		$this->service->getByToken('bruteforced');
	}//end testGetByTokenThrowsAndDeletesWhenBruteForced()

	/**
	 * Serving the snapshot counts a use and an attempt before the blob is
	 * returned, and a share with uses left stays.
	 *
	 * @return void
	 */
	public function testServeCountsTheUseBeforeReturningTheBlob(): void {
		$before = $this->makeShare(['usageCount' => 1, 'usageLimit' => 3]);
		$after = $this->makeShare(['usageCount' => 2, 'usageLimit' => 3, 'failedAttempts' => 1]);
		$this->mapper->expects($this->once())
			->method('countServeIfAllowed')
			->with('tok', 5)
			->willReturn(1);
		$this->mapper->method('findByToken')->willReturnOnConsecutiveCalls($before, $after);
		$this->mapper->expects($this->never())->method('delete');

		$payload = $this->service->serve('tok');

		$this->assertSame('blob', $payload['encryptedSecretSnapshot']);
	}//end testServeCountsTheUseBeforeReturningTheBlob()

	/**
	 * After two serves without a confirmed decrypt, three attempts are left (REQ-KSR-003).
	 *
	 * @return void
	 */
	public function testServeSaysHowManyAttemptsAreLeft(): void {
		$before = $this->makeShare(overrides: ['usageCount' => 1, 'usageLimit' => 10, 'failedAttempts' => 1]);
		$after = $this->makeShare(overrides: ['usageCount' => 2, 'usageLimit' => 10, 'failedAttempts' => 2]);
		$this->mapper->method('countServeIfAllowed')->willReturn(1);
		$this->mapper->method('findByToken')->willReturnOnConsecutiveCalls($before, $after);

		$payload = $this->service->serve(token: 'tok');

		$this->assertSame(expected: 3, actual: $payload['attemptsLeft']);
		$this->assertArrayNotHasKey(key: 'failedAttempts', array: $payload);
	}//end testServeSaysHowManyAttemptsAreLeft()

	/**
	 * The serve that reaches the usage limit burns the share: the snapshot
	 * and salt are wiped and the row waits at most a day for its confirm
	 * (REQ-KSR-006). The served payload still carries the snapshot.
	 *
	 * @return void
	 */
	public function testServeBurnsAtTheUsageLimitWithoutAConfirm(): void {
		$before = $this->makeShare(['usageCount' => 0, 'usageLimit' => 1]);
		$after = $this->makeShare(['usageCount' => 1, 'usageLimit' => 1, 'failedAttempts' => 1]);
		$this->mapper->method('countServeIfAllowed')->willReturn(1);
		$this->mapper->method('findByToken')->willReturnOnConsecutiveCalls($before, $after);
		$this->mapper->expects($this->never())->method('delete');
		$this->mapper->expects($this->once())->method('update')->with($after);

		$payload = $this->service->serve('tok');

		$this->assertSame('blob', $payload['encryptedSecretSnapshot']);
		$this->assertSame('', $after->getEncryptedSecretSnapshot());
		$this->assertSame('', $after->getArgon2idSalt());
		$this->assertTrue($after->isBurnt());
		$window = $after->getExpiresAt()->getTimestamp() - time();
		$this->assertGreaterThan(LinkShareService::BURNT_CONFIRM_WINDOW - 60, $window);
		$this->assertLessThanOrEqual(LinkShareService::BURNT_CONFIRM_WINDOW, $window);
	}//end testServeBurnsAtTheUsageLimitWithoutAConfirm()

	/**
	 * A burn keeps an earlier own expiry instead of extending it.
	 *
	 * @return void
	 */
	public function testServeBurnKeepsAnEarlierExpiry(): void {
		$soon = new DateTime('+1 hour');
		$before = $this->makeShare(['usageCount' => 0, 'usageLimit' => 1, 'expiresAt' => $soon]);
		$after = $this->makeShare(['usageCount' => 1, 'usageLimit' => 1, 'expiresAt' => $soon]);
		$this->mapper->method('countServeIfAllowed')->willReturn(1);
		$this->mapper->method('findByToken')->willReturnOnConsecutiveCalls($before, $after);

		$this->service->serve('tok');

		$this->assertSame($soon->getTimestamp(), $after->getExpiresAt()->getTimestamp());
	}//end testServeBurnKeepsAnEarlierExpiry()

	/**
	 * A burnt share answers the generic 404 and is not deleted before its
	 * window has passed, so the confirm can still arrive.
	 *
	 * @return void
	 */
	public function testGetByTokenRefusesABurntShareWithoutDeletingIt(): void {
		$burnt = $this->makeShare(['usageCount' => 1, 'usageLimit' => 1, 'blob' => '', 'salt' => '', 'expiresAt' => new DateTime('+1 hour')]);
		$this->mapper->method('findByToken')->willReturn($burnt);
		$this->mapper->expects($this->never())->method('delete');

		$this->expectException(RuntimeException::class);
		$this->service->getByToken('tok');
	}//end testGetByTokenRefusesABurntShareWithoutDeletingIt()

	/**
	 * The confirm of a burnt share records 'bevestigd' and deletes it.
	 *
	 * @return void
	 */
	public function testConfirmAccessOfABurntShareDeletesIt(): void {
		$burnt = $this->makeShare(['usageCount' => 1, 'usageLimit' => 1, 'blob' => '', 'salt' => '', 'expiresAt' => new DateTime('+1 hour')]);
		$this->mapper->method('findByToken')->willReturn($burnt);
		$this->mapper->expects($this->once())->method('delete')->with($burnt);
		$this->mapper->expects($this->never())->method('resetFailedAttempts');

		$result = $this->service->confirmAccess('tok');

		$this->assertSame('ls-1', $result->getId());
	}//end testConfirmAccessOfABurntShareDeletesIt()

	/**
	 * A confirm after the window has passed deletes the share and throws.
	 *
	 * @return void
	 */
	public function testConfirmAccessAfterTheWindowThrows(): void {
		$burnt = $this->makeShare(['usageCount' => 1, 'usageLimit' => 1, 'blob' => '', 'salt' => '', 'expiresAt' => new DateTime('-1 minute')]);
		$this->mapper->method('findByToken')->willReturn($burnt);
		$this->mapper->expects($this->once())->method('delete')->with($burnt);

		$this->expectException(RuntimeException::class);
		$this->service->confirmAccess('tok');
	}//end testConfirmAccessAfterTheWindowThrows()

	/**
	 * A failed decrypt of the last use deletes the burnt share: no confirm
	 * will come.
	 *
	 * @return void
	 */
	public function testRecordFailedAttemptDeletesABurntShare(): void {
		$burnt = $this->makeShare(['usageCount' => 1, 'usageLimit' => 1, 'blob' => '', 'salt' => '', 'expiresAt' => new DateTime('+1 hour')]);
		$this->mapper->method('findByToken')->willReturn($burnt);
		$this->mapper->expects($this->once())->method('delete')->with($burnt);
		$this->mapper->expects($this->never())->method('update');

		$this->service->recordFailedAttempt('tok');
	}//end testRecordFailedAttemptDeletesABurntShare()

	/**
	 * The sender's list hides a burnt share.
	 *
	 * @return void
	 */
	public function testListBySecretHidesBurntShares(): void {
		$live = $this->makeShare(['id' => 'a']);
		$burnt = $this->makeShare(['id' => 'b', 'usageCount' => 1, 'usageLimit' => 1, 'blob' => '', 'salt' => '']);
		$this->mapper->method('findBySecretId')->willReturn([$live, $burnt]);

		$result = $this->service->listBySecret('secret-1', 'alice');

		$this->assertCount(1, $result);
		$this->assertSame('a', $result[0]->getId());
	}//end testListBySecretHidesBurntShares()

	/**
	 * The fifth serve without a confirmed decrypt burns the share: no
	 * snapshot is left, and a successful decrypt can still confirm.
	 *
	 * @return void
	 */
	public function testServeBurnsAtTheAttemptCap(): void {
		$before = $this->makeShare(['usageCount' => 4, 'usageLimit' => 10, 'failedAttempts' => 4]);
		$after = $this->makeShare(['usageCount' => 5, 'usageLimit' => 10, 'failedAttempts' => 5]);
		$this->mapper->method('countServeIfAllowed')->willReturn(1);
		$this->mapper->method('findByToken')->willReturnOnConsecutiveCalls($before, $after);
		$this->mapper->expects($this->never())->method('delete');
		$this->mapper->expects($this->once())->method('update')->with($after);

		$this->service->serve('tok');

		$this->assertTrue($after->isBurnt());
		$this->assertSame('', $after->getArgon2idSalt());
	}//end testServeBurnsAtTheAttemptCap()

	/**
	 * When the atomic count affects no row, no blob is served.
	 *
	 * @return void
	 */
	public function testServeRefusesWhenTheCountAffectsNoRow(): void {
		$this->mapper->method('findByToken')->willReturn($this->makeShare());
		$this->mapper->method('countServeIfAllowed')->willReturn(0);

		$this->expectException(RuntimeException::class);
		$this->service->serve('tok');
	}//end testServeRefusesWhenTheCountAffectsNoRow()

	/**
	 * A confirm resets the attempts and counts no use.
	 *
	 * @return void
	 */
	public function testConfirmAccessResetsAttemptsAndCountsNoUse(): void {
		$this->mapper->method('findByToken')->willReturn($this->makeShare(['usageCount' => 2, 'failedAttempts' => 1]));
		$this->mapper->expects($this->once())->method('resetFailedAttempts')->with('tok');
		$this->mapper->expects($this->never())->method('incrementUsageIfBelowLimit');

		$result = $this->service->confirmAccess('tok');

		$this->assertSame(2, $result->getUsageCount());
		$this->assertSame(0, $result->getFailedAttempts());
	}//end testConfirmAccessResetsAttemptsAndCountsNoUse()

	/**
	 * A confirm for a share that is gone throws.
	 *
	 * @return void
	 */
	public function testConfirmAccessThrowsWhenTheShareIsGone(): void {
		$this->mapper->method('findByToken')->willThrowException(new DoesNotExistException('gone'));

		$this->expectException(RuntimeException::class);
		$this->service->confirmAccess('tok');
	}//end testConfirmAccessThrowsWhenTheShareIsGone()

	/**
	 * Test recordFailedAttempt increments the counter below the threshold.
	 *
	 * @return void
	 */
	public function testRecordFailedAttemptIncrements(): void {
		$share = $this->makeShare(['failedAttempts' => 2]);
		$this->mapper->method('findByToken')->willReturn($share);
		$this->mapper->expects($this->once())
			->method('update')
			->willReturnCallback(
				function (LinkShare $s) {
					$this->assertSame(3, $s->getFailedAttempts());
					return $s;
				}
			);
		$this->mapper->expects($this->never())->method('delete');

		$this->service->recordFailedAttempt('tok');
	}//end testRecordFailedAttemptIncrements()

	/**
	 * Test recordFailedAttempt deletes the share at the 5th failure.
	 *
	 * @return void
	 */
	public function testRecordFailedAttemptDeletesAtThreshold(): void {
		$share = $this->makeShare(['failedAttempts' => 4]);
		$this->mapper->method('findByToken')->willReturn($share);
		$this->mapper->expects($this->once())->method('delete')->with($share);
		$this->mapper->expects($this->never())->method('update');

		$this->service->recordFailedAttempt('tok');

		$this->assertSame(5, $share->getFailedAttempts());
	}//end testRecordFailedAttemptDeletesAtThreshold()

	/**
	 * Test recordFailedAttempt is a no-op for a non-existent token.
	 *
	 * @return void
	 */
	public function testRecordFailedAttemptNoopForMissingToken(): void {
		$this->mapper->method('findByToken')->willThrowException(new DoesNotExistException('nope'));
		$this->mapper->expects($this->never())->method('update');
		$this->mapper->expects($this->never())->method('delete');

		$this->service->recordFailedAttempt('missing');
	}//end testRecordFailedAttemptNoopForMissingToken()

	/**
	 * Test listBySecret filters to the requesting owner only (IDOR-safe).
	 *
	 * @return void
	 */
	public function testListBySecretFiltersByOwner(): void {
		$mine = $this->makeShare(['id' => 'a', 'createdBy' => 'alice']);
		$theirs = $this->makeShare(['id' => 'b', 'createdBy' => 'bob']);
		$this->mapper->method('findBySecretId')->willReturnMap([['secret-1', [$mine, $theirs]]]);

		$result = $this->service->listBySecret('secret-1', 'alice');

		$this->assertCount(1, $result);
		$this->assertSame('a', $result[0]->getId());
	}//end testListBySecretFiltersByOwner()

	/**
	 * Test delete validates ownership and removes the row.
	 *
	 * @return void
	 */
	public function testDeleteByOwnerSucceeds(): void {
		$share = $this->makeShare(['id' => 'ls-7', 'createdBy' => 'alice']);
		$this->mapper->method('findById')->willReturnMap([['ls-7', $share]]);
		$this->mapper->expects($this->once())->method('delete')->with($share);

		$this->service->delete('ls-7', 'alice');
	}//end testDeleteByOwnerSucceeds()

	/**
	 * Test delete rejects a non-owner with InvalidArgumentException.
	 *
	 * @return void
	 */
	public function testDeleteByNonOwnerRejected(): void {
		$share = $this->makeShare(['id' => 'ls-7', 'createdBy' => 'alice']);
		$this->mapper->method('findById')->willReturn($share);
		$this->mapper->expects($this->never())->method('delete');

		$this->expectException(InvalidArgumentException::class);
		$this->service->delete('ls-7', 'mallory');
	}//end testDeleteByNonOwnerRejected()

	/**
	 * Test delete throws when the link share does not exist.
	 *
	 * @return void
	 */
	public function testDeleteThrowsWhenMissing(): void {
		$this->mapper->method('findById')->willThrowException(new DoesNotExistException('nope'));

		$this->expectException(RuntimeException::class);
		$this->service->delete('missing', 'alice');
	}//end testDeleteThrowsWhenMissing()

	/**
	 * Test deleteBySecretId cascades to the mapper.
	 *
	 * @return void
	 */
	public function testDeleteBySecretIdCascades(): void {
		$this->mapper->expects($this->once())->method('deleteBySecretId')->with('secret-1');

		$this->service->deleteBySecretId('secret-1');
	}//end testDeleteBySecretIdCascades()

	/**
	 * Test deleteMadeBy cascades to the mapper.
	 *
	 * @return void
	 */
	public function testDeleteMadeByCascades(): void {
		$this->mapper->expects($this->once())->method('deleteMadeBy')->with('alice');

		$this->service->deleteMadeBy('alice');
	}//end testDeleteMadeByCascades()

	/**
	 * A created link share stores every field, is logged and is audited with
	 * its expiry.
	 *
	 * @return void
	 */
	public function testCreateStoresLogsAndAuditsTheLinkShare(): void {
		$calls = [];
		$logger = $this->createStub(LoggerInterface::class);
		$logger->method('info')->willReturnCallback(static function (string $message) use (&$calls): void {
			$calls[] = ['info', $message];
		});
		$events = $this->createStub(\OCP\EventDispatcher\IEventDispatcher::class);
		$events->method('dispatchTyped')->willReturnCallback(static function (\OCA\Keepiq\Event\Audit\AuditEvent $event) use (&$calls): void {
			$calls[] = ['audit', $event->getActorId(), $event->getEventType(), $event->getObjectId() !== null, $event->getMetadata()];
		});
		$this->mapper->method('insert')->willReturnCallback(static function (LinkShare $row) use (&$calls): LinkShare {
			$calls[] = ['insert', strlen((string)$row->getId()), $row->getSecretId(), strlen((string)$row->getToken()), $row->getEncryptedSecretSnapshot(), $row->getArgon2idSalt(), $row->getEncryptionSuiteId(), $row->getUsageLimit(), $row->getUsageCount(), $row->getFailedAttempts(), $row->getCreatedBy(), $row->getCreatedAt() !== null, $row->getExpiresAt()?->format('Y-m-d')];
			return $row;
		});
		$service = new LinkShareService(
			mapper: $this->mapper,
			logger: $logger,
			writeLockService: $this->createStub(WriteLockService::class),
			shareAuth: new ShareAuthorizationService(
				secretMapper: $this->secrets,
				delegationMapper: $this->delegations,
				rowJudge: $this->shareRowJudge(targets: $this->shareTargets, secrets: $this->secrets),
			),
			auditTrail: new \OCA\Keepiq\Service\LinkShareAuditTrail(eventDispatcher: $events),
		);

		$service->create(
			link: new NewLinkShare(
				secretId: 'secret-1',
				encryptedSnapshot: 'the-blob',
				salt: 'the-salt',
				encryptionSuiteId: 'suite-7',
				usageLimit: 10,
				expiresAt: new DateTime('2099-05-06T07:08:09+00:00'),
				userId: 'alice'
			)
		);

		$this->assertSame(['insert', 36, 'secret-1', 32, 'the-blob', 'the-salt', 'suite-7', 10, 0, 0, 'alice', true, '2099-05-06'], $calls[0]);
		$this->assertSame(['info', 'Keepiq: link share created for secret secret-1 by alice'], $calls[1]);
		$this->assertSame('audit', $calls[2][0]);
		$this->assertSame('alice', $calls[2][1]);
		$this->assertCount(3, $calls);
		$this->assertSame('2099-05-06T07:08:09+00:00', $calls[2][4]['expiresAt'] ?? null);
	}//end testCreateStoresLogsAndAuditsTheLinkShare()

	/**
	 * Two links on one secret: revoking one leaves the other usable with its own token, salt and limit.
	 *
	 * @return void
	 */
	public function testConcurrentLinksAreIndependent(): void {
		$table = [];
		$this->mapper->method('insert')->willReturnCallback(
			static function (LinkShare $share) use (&$table): LinkShare {
				$table[$share->getId()] = $share;
				return $share;
			}
		);
		$this->mapper->method('findById')->willReturnCallback(
			static function (string $id) use (&$table): LinkShare {
				return $table[$id] ?? throw new DoesNotExistException('gone');
			}
		);
		$this->mapper->method('findByToken')->willReturnCallback(
			static function (string $token) use (&$table): LinkShare {
				foreach ($table as $share) {
					if ($share->getToken() === $token) {
						return $share;
					}
				}

				throw new DoesNotExistException('gone');
			}
		);
		$this->mapper->method('delete')->willReturnCallback(
			static function (LinkShare $share) use (&$table): LinkShare {
				unset($table[$share->getId()]);
				return $share;
			}
		);
		$link = fn (string $salt, int $limit): LinkShare => $this->service->create(
			link: new NewLinkShare(
				secretId: 'secret-9',
				encryptedSnapshot: 'blob-' . $salt,
				salt: $salt,
				encryptionSuiteId: 'suite-42',
				usageLimit: $limit,
				expiresAt: null,
				userId: 'alice'
			)
		);
		$first = $link('salt-a', 1);
		$second = $link('salt-b', 5);
		$this->assertNotSame($first->getId(), $second->getId());
		$this->assertNotSame($first->getToken(), $second->getToken());

		$this->service->delete(id: $first->getId(), userId: 'alice');

		$refused = false;
		try {
			$this->service->getByToken($first->getToken());
		} catch (RuntimeException) {
			$refused = true;
		}

		$this->assertTrue($refused, 'the revoked link still opens');

		$other = $this->service->getByToken($second->getToken());
		$this->assertSame($second->getId(), $other->getId());
		$this->assertSame('salt-b', $other->getArgon2idSalt());
		$this->assertSame('blob-salt-b', $other->getEncryptedSecretSnapshot());
		$this->assertSame(5, $other->getUsageLimit());
	}//end testConcurrentLinksAreIndependent()
}//end class
