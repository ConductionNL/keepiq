<?php

/**
 * Unit tests for SuiteCompromiseListener.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Listener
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

namespace OCA\Keepiq\Tests\Unit\Listener;

use DateTime;
use OCA\Keepiq\Db\RotationFlag;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Event\SuiteMigrationCompletedEvent;
use OCA\Keepiq\Listener\SuiteCompromiseListener;
use OCA\Keepiq\Service\NotificationService;
use OCA\Keepiq\Service\RotationPolicyService;
use OCA\Keepiq\Service\ShareQuarantineScanner;
use OCA\Keepiq\Tests\Support\ShareRowJudgeFixture;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for SuiteCompromiseListener.
 */
#[AllowMockObjectsWithoutExpectations]
class SuiteCompromiseListenerTest extends TestCase {
	use ShareRowJudgeFixture;

	/**
	 * Test the listener notifies the source owner for a flagged recipient
	 * copy.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/user-sharing/spec.md#scenario-shared-copy-flagged-during-migration
	 */
	public function testHandleNotifiesSourceOwnerForSharedCopy(): void {
		$secretMapper = $this->createStub(SecretMapper::class);
		$shareTargetMapper = $this->createStub(ShareTargetMapper::class);
		$notificationService = $this->createMock(NotificationService::class);
		$rotationService = $this->createStub(RotationPolicyService::class);
		$listener = new SuiteCompromiseListener(
			secretMapper: $secretMapper,
			rowJudge: $this->shareRowJudge(targets: $shareTargetMapper, secrets: $secretMapper),
			notificationService: $notificationService,
			logger: $this->createStub(LoggerInterface::class),
			rotationService: $rotationService
		);

		$event = new SuiteMigrationCompletedEvent(
			oldSuiteId: 'old',
			newSuiteId: 'new',
			migrationId: 'mig-1'
		);

		// Recipient copy flagged compromised.
		$copy = new Secret();
		$copy->setId('copy-1');
		$copy->setOwnerType('user');
		$copy->setOwnerId('bob');
		$copy->setName('shared-thing');
		$copy->setPossiblyCompromisedAt(new DateTime());
		// Owner copy NOT compromised.
		$other = new Secret();
		$other->setId('copy-2');
		$other->setOwnerId('eve');

		$secretMapper->method('findByEncryptionSuiteId')->willReturn([$copy, $other]);

		$shareTarget = new ShareTarget();
		$shareTarget->setSourceSecretId('src-1');
		$shareTarget->setTargetUserId('bob');
		$shareTarget->setSecretId('copy-1');
		$shareTargetMapper->method('findByRecipientSecret')->willReturn($shareTarget);

		$source = new Secret();
		$source->setId('src-1');
		$source->setOwnerType('user');
		$source->setOwnerId('alice');
		$source->setName('shared-thing-source');
		$secretMapper->method('findById')->willReturn($source);

		// The source is not sealed under the new suite, so nothing else in the
		// migration path stamps or flags it: this listener has to (#805 review).
		$updated = [];
		$secretMapper->method('update')->willReturnCallback(
			static function (Secret $secret) use (&$updated): Secret {
				$updated[] = $secret->getId();
				return $secret;
			}
		);
		$flagged = [];
		// flag() returns a RotationFlag; a callback returning nothing would make
		// the mock throw, which the listener's catch-all swallows mid-loop.
		$rotationService->method('flag')->willReturnCallback(
			static function (string $secretId) use (&$flagged): RotationFlag {
				$flagged[] = $secretId;
				return new RotationFlag();
			}
		);

		// snake_case, as the notifier reads it, pointing at the source alice
		// can open (#805 review).
		$notificationService->expects($this->once())
			->method('notify')
			->with(
				'secret_compromised',
				'alice',
				$this->callback(static fn (array $params): bool => ($params['secret_id'] ?? null) === 'src-1'
					&& ($params['secret_name'] ?? null) === 'shared-thing-source')
			);

		$listener->handle($event);

		$this->assertSame(['src-1'], $updated, 'only the un-stamped source is persisted');
		$this->assertNotNull($source->getPossiblyCompromisedAt(), 'the source must be stamped');
		$this->assertSame(['copy-1', 'src-1'], $flagged, 'the copy and its source are both flagged');
	}//end testHandleNotifiesSourceOwnerForSharedCopy()

	/**
	 * The pending quarantine scan's verdicts that hold a row back.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function heldBackVerdicts(): array {
		return [
			'quarantined on the spot' => [ShareQuarantineScanner::HELD_QUARANTINED],
			'cannot be judged' => [ShareQuarantineScanner::HELD_UNJUDGED],
		];
	}//end heldBackVerdicts()

	/**
	 * A compromised secret V of Bob's that a held-back row `{S_a, bob, V}`
	 * names is warned about as V itself, to Bob; S_a is neither stamped nor
	 * flagged, and its owner is not told.
	 *
	 * @param string $verdict The scan's verdict on the row
	 *
	 * @return void
	 */
	#[DataProvider('heldBackVerdicts')]
	public function testAHeldBackRowDoesNotTurnTheWarningToItsSource(string $verdict): void {
		$secretMapper = $this->createMock(SecretMapper::class);
		$shareTargetMapper = $this->createStub(ShareTargetMapper::class);
		$notificationService = $this->createMock(NotificationService::class);
		$rotationService = $this->createStub(RotationPolicyService::class);
		$scanner = $this->createStub(ShareQuarantineScanner::class);
		$scanner->method('heldBack')->willReturn($verdict);
		$listener = new SuiteCompromiseListener(
			secretMapper: $secretMapper,
			rowJudge: $this->shareRowJudge(targets: $shareTargetMapper, secrets: $secretMapper, scanner: $scanner),
			notificationService: $notificationService,
			logger: $this->createStub(LoggerInterface::class),
			rotationService: $rotationService
		);

		$v = new Secret();
		$v->setId('V');
		$v->setOwnerType('user');
		$v->setOwnerId('bob');
		$v->setName('bobs-own');
		$v->setPossiblyCompromisedAt(new DateTime());
		$secretMapper->method('findByEncryptionSuiteId')->willReturn([$v]);
		$row = new ShareTarget();
		$row->setId('row-V');
		$row->setSourceSecretId('S_a');
		$row->setTargetUserId('bob');
		$row->setSecretId('V');
		$shareTargetMapper->method('findByRecipientSecret')->willReturn($row);
		$secretMapper->expects($this->never())->method('findById');
		$secretMapper->expects($this->never())->method('update');
		$flagged = [];
		$rotationService->method('flag')->willReturnCallback(
			static function (string $secretId) use (&$flagged): RotationFlag {
				$flagged[] = $secretId;
				return new RotationFlag();
			}
		);
		$notificationService->expects($this->once())
			->method('notify')
			->with(
				'secret_compromised',
				'bob',
				$this->callback(static fn (array $params): bool => ($params['secret_id'] ?? null) === 'V')
			);

		$listener->handle(new SuiteMigrationCompletedEvent(oldSuiteId: 'old', newSuiteId: 'new', migrationId: 'mig-1'));

		$this->assertSame(['V'], $flagged, 'only V is flagged; S_a is not touched');
	}//end testAHeldBackRowDoesNotTurnTheWarningToItsSource()

	/**
	 * A shared copy whose source is gone warns about the copy itself, quietly:
	 * that is an expected state, not an error.
	 *
	 * @return void
	 */
	public function testHandleFallsBackToTheCopyWhenTheSourceIsGone(): void {
		$secretMapper = $this->createStub(SecretMapper::class);
		$shareTargetMapper = $this->createStub(ShareTargetMapper::class);
		$notificationService = $this->createMock(NotificationService::class);
		$logger = $this->createMock(LoggerInterface::class);
		$listener = new SuiteCompromiseListener(
			secretMapper: $secretMapper,
			rowJudge: $this->shareRowJudge(targets: $shareTargetMapper, secrets: $secretMapper),
			notificationService: $notificationService,
			logger: $logger
		);

		$copy = new Secret();
		$copy->setId('copy-1');
		$copy->setOwnerType('user');
		$copy->setOwnerId('bob');
		$copy->setName('shared-thing');
		$copy->setPossiblyCompromisedAt(new DateTime());
		$secretMapper->method('findByEncryptionSuiteId')->willReturn([$copy]);

		$shareTarget = new ShareTarget();
		$shareTarget->setSourceSecretId('src-1');
		$shareTarget->setTargetUserId('bob');
		$shareTarget->setSecretId('copy-1');
		$shareTargetMapper->method('findByRecipientSecret')->willReturn($shareTarget);
		$secretMapper->method('findById')->willThrowException(new DoesNotExistException('source gone'));

		$logger->expects($this->never())->method('warning');
		$notificationService->expects($this->once())
			->method('notify')
			->with(
				'secret_compromised',
				'bob',
				$this->callback(static fn (array $params): bool => ($params['secret_id'] ?? null) === 'copy-1')
			);

		$listener->handle(new SuiteMigrationCompletedEvent(oldSuiteId: 'old', newSuiteId: 'new', migrationId: 'mig-1'));
	}//end testHandleFallsBackToTheCopyWhenTheSourceIsGone()

	/**
	 * A lookup that fails for any other reason still falls back to the copy,
	 * but is logged: silently warning the wrong owner is the #802 bug.
	 *
	 * @return void
	 */
	public function testHandleLogsALookupErrorAndFallsBackToTheCopy(): void {
		$secretMapper = $this->createStub(SecretMapper::class);
		$shareTargetMapper = $this->createStub(ShareTargetMapper::class);
		$notificationService = $this->createMock(NotificationService::class);
		$logger = $this->createMock(LoggerInterface::class);
		$listener = new SuiteCompromiseListener(
			secretMapper: $secretMapper,
			rowJudge: $this->shareRowJudge(targets: $shareTargetMapper, secrets: $secretMapper),
			notificationService: $notificationService,
			logger: $logger
		);

		$copy = new Secret();
		$copy->setId('copy-1');
		$copy->setOwnerType('user');
		$copy->setOwnerId('bob');
		$copy->setName('shared-thing');
		$copy->setPossiblyCompromisedAt(new DateTime());
		$secretMapper->method('findByEncryptionSuiteId')->willReturn([$copy]);
		$shareTargetMapper->method('findByRecipientSecret')
			->willThrowException(new RuntimeException('database unavailable'));

		$logger->expects($this->once())
			->method('warning')
			->with($this->stringContains('database unavailable'));
		$notificationService->expects($this->once())
			->method('notify')
			->with('secret_compromised', 'bob', $this->anything());

		$listener->handle(new SuiteMigrationCompletedEvent(oldSuiteId: 'old', newSuiteId: 'new', migrationId: 'mig-1'));
	}//end testHandleLogsALookupErrorAndFallsBackToTheCopy()

	/**
	 * Test the listener falls back to the secret's own owner when the
	 * copy is not a shared one.
	 *
	 * @return void
	 */
	public function testHandleFallsBackToOwnOwnerWhenNotShared(): void {
		$secretMapper = $this->createStub(SecretMapper::class);
		$shareTargetMapper = $this->createStub(ShareTargetMapper::class);
		$notificationService = $this->createMock(NotificationService::class);
		$logger = $this->createStub(LoggerInterface::class);
		$listener = new SuiteCompromiseListener(
			secretMapper: $secretMapper,
			rowJudge: $this->shareRowJudge(targets: $shareTargetMapper, secrets: $secretMapper),
			notificationService: $notificationService,
			logger: $logger
		);

		$event = new SuiteMigrationCompletedEvent(
			oldSuiteId: 'old',
			newSuiteId: 'new',
			migrationId: 'mig-1'
		);

		$copy = new Secret();
		$copy->setId('copy-1');
		$copy->setOwnerType('user');
		$copy->setOwnerId('alice');
		$copy->setName('demo');
		$copy->setPossiblyCompromisedAt(new DateTime());

		$secretMapper->method('findByEncryptionSuiteId')->willReturn([$copy]);
		$shareTargetMapper->method('findByRecipientSecret')
			->willThrowException(new DoesNotExistException('no'));

		$notificationService->expects($this->once())
			->method('notify')
			->with(
				'secret_compromised',
				'alice',
				$this->callback(static fn (array $params): bool => ($params['secret_id'] ?? null) === 'copy-1'
					&& ($params['secret_name'] ?? null) === 'demo')
			);

		$listener->handle($event);
	}//end testHandleFallsBackToOwnOwnerWhenNotShared()

	/**
	 * Test the listener no-ops on unrelated events.
	 *
	 * @return void
	 */
	public function testHandleIgnoresUnrelatedEvents(): void {
		$secretMapper = $this->createMock(SecretMapper::class);
		$shareTargetMapper = $this->createStub(ShareTargetMapper::class);
		$notificationService = $this->createStub(NotificationService::class);
		$logger = $this->createStub(LoggerInterface::class);
		$listener = new SuiteCompromiseListener(
			secretMapper: $secretMapper,
			rowJudge: $this->shareRowJudge(targets: $shareTargetMapper, secrets: $secretMapper),
			notificationService: $notificationService,
			logger: $logger
		);

		$secretMapper->expects($this->never())->method('findByEncryptionSuiteId');

		$listener->handle($this->createStub(Event::class));
	}//end testHandleIgnoresUnrelatedEvents()

	/**
	 * Test one owner gets one notification no matter how many of their secrets
	 * the migration flagged.
	 *
	 * This listener has never fired in production: nothing set
	 * `possibly_compromised_at`, so it was inert. Compromise-recovery migration
	 * now sets it on every migrated secret, which switches this code on for the
	 * first time — and a 500-secret vault must not produce 500 notifications.
	 *
	 * @return void
	 */
	public function testHandleDeduplicatesNotificationsAcrossALargeMigration(): void {
		$secretMapper = $this->createStub(SecretMapper::class);
		$shareTargetMapper = $this->createStub(ShareTargetMapper::class);
		$notificationService = $this->createMock(NotificationService::class);
		$listener = new SuiteCompromiseListener(
			secretMapper: $secretMapper,
			rowJudge: $this->shareRowJudge(targets: $shareTargetMapper, secrets: $secretMapper),
			notificationService: $notificationService,
			logger: $this->createStub(LoggerInterface::class)
		);

		// A large migration: 250 of alice's secrets and 250 of bob's, every one
		// of them flagged.
		$flagged = [];
		foreach (['alice', 'bob'] as $ownerId) {
			for ($index = 0; $index < 250; $index++) {
				$secret = new Secret();
				$secret->setId($ownerId . '-secret-' . $index);
				$secret->setOwnerType('user');
				$secret->setOwnerId($ownerId);
				$secret->setName('thing-' . $index);
				$secret->setPossiblyCompromisedAt(new DateTime());
				$flagged[] = $secret;
			}
		}

		$secretMapper->method('findByEncryptionSuiteId')->willReturn($flagged);
		// Not shared copies, so the owner resolves to the secret's own owner.
		$shareTargetMapper->method('findByRecipientSecret')
			->willThrowException(new DoesNotExistException('not shared'));

		$notified = [];
		$notificationService->expects($this->exactly(2))
			->method('notify')
			->willReturnCallback(
				// Must return bool: the listener swallows Throwable, so a
				// callback returning null would abort the walk after the first
				// owner and quietly look like de-duplication working.
				function (string $subject, string $recipientId) use (&$notified): bool {
					$notified[] = $recipientId;
					return true;
				}
			);

		$listener->handle(
			new SuiteMigrationCompletedEvent(
				oldSuiteId: 'old',
				newSuiteId: 'new',
				migrationId: 'mig-1'
			)
		);

		// One per owner, not one per secret.
		$this->assertSame(['alice', 'bob'], $notified);
	}//end testHandleDeduplicatesNotificationsAcrossALargeMigration()

	/**
	 * Test unflagged secrets never produce a notification.
	 *
	 * A record the migration did not touch, or one whose re-encryption failed,
	 * carries no flag and must stay silent.
	 *
	 * @return void
	 */
	public function testHandleIgnoresUnflaggedSecrets(): void {
		$secretMapper = $this->createStub(SecretMapper::class);
		$shareTargetMapper = $this->createStub(ShareTargetMapper::class);
		$notificationService = $this->createMock(NotificationService::class);
		$listener = new SuiteCompromiseListener(
			secretMapper: $secretMapper,
			rowJudge: $this->shareRowJudge(targets: $shareTargetMapper, secrets: $secretMapper),
			notificationService: $notificationService,
			logger: $this->createStub(LoggerInterface::class)
		);

		$unflagged = new Secret();
		$unflagged->setId('secret-1');
		$unflagged->setOwnerType('user');
		$unflagged->setOwnerId('alice');

		$secretMapper->method('findByEncryptionSuiteId')->willReturn([$unflagged]);

		$notificationService->expects($this->never())->method('notify');

		$listener->handle(
			new SuiteMigrationCompletedEvent(
				oldSuiteId: 'old',
				newSuiteId: 'new',
				migrationId: 'mig-1'
			)
		);
	}//end testHandleIgnoresUnflaggedSecrets()
}//end class
