<?php

/**
 * Unit tests for CompromiseNoticeSender.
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

use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Service\CompromiseBlastRadius;
use OCA\Keepiq\Service\CompromiseNoticeSender;
use OCA\Keepiq\Service\NotificationService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Each warning is aggregated per person, counted on the tally, and contains its own failure.
 */
#[AllowMockObjectsWithoutExpectations]
class CompromiseNoticeSenderTest extends TestCase {

	/** @var NotificationService&MockObject */
	private NotificationService $notifications;

	/** @var LoggerInterface&MockObject */
	private LoggerInterface $logger;

	/**
	 * Fresh doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->notifications = $this->createMock(NotificationService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The sender under test.
	 *
	 * @return CompromiseNoticeSender
	 */
	private function sender(): CompromiseNoticeSender {
		return new CompromiseNoticeSender(notificationService: $this->notifications, logger: $this->logger);
	}//end sender()

	/**
	 * A secret with the given id, name and owner.
	 *
	 * @param string $id    The secret id
	 * @param string $name  The secret name
	 * @param string $owner The owner id
	 *
	 * @return Secret
	 */
	private function secret(string $id, string $name, string $owner = 'alice'): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setName($name);
		$secret->setOwnerId($owner);
		return $secret;
	}//end secret()

	/**
	 * An owner with three sealed secrets gets one notice naming the first and counting the other two.
	 *
	 * @return void
	 */
	public function testAnOwnerIsWarnedOnceForAllTheirSealedSecrets(): void {
		$radius = new CompromiseBlastRadius();
		foreach (['s1', 's2', 's3'] as $id) {
			$secret = $this->secret(id: $id, name: 'Secret ' . $id);
			$radius->addSealed(secret: $secret, target: $secret);
		}

		$suite = new EncryptionSuite();
		$suite->setId('suite-a');
		$calls = [];
		$this->notifications->expects($this->once())->method('notify')->willReturnCallback(
			function (string $subject, string $recipientId, array $params, string $objectType, string $objectId) use (&$calls): bool {
				$calls[] = [$subject, $recipientId, $params, $objectType, $objectId];
				return true;
			}
		);

		$tally = ['stamped' => 0, 'notified' => 0, 'failed' => 0];
		$this->sender()->warnOwners(radius: $radius, suite: $suite, revokedBy: 'admin', tally: $tally);

		$this->assertSame(1, $tally['notified']);
		$this->assertSame(0, $tally['failed']);
		$this->assertSame('secret_compromised', $calls[0][0]);
		$this->assertSame('alice', $calls[0][1]);
		$this->assertSame(2, $calls[0][2]['other_count']);
		$this->assertSame('Secret s1', $calls[0][2]['secret_name']);
		$this->assertSame('suite-a', $calls[0][2]['suiteId']);
		$this->assertSame('admin', $calls[0][2]['revokedBy']);
		$this->assertSame(['secret', 's1'], [$calls[0][3], $calls[0][4]]);
	}//end testAnOwnerIsWarnedOnceForAllTheirSealedSecrets()

	/**
	 * Each holder of copies is warned once; a notice that throws is a counted failure and the next holder is still warned.
	 *
	 * @return void
	 */
	public function testAFailingRecipientNoticeIsCountedAndTheNextHolderIsStillWarned(): void {
		$radius = new CompromiseBlastRadius();
		$radius->addOutbound(recipientId: 'bob', copy: $this->secret(id: 'c1', name: 'One', owner: 'bob'));
		$radius->addOutbound(recipientId: 'bob', copy: $this->secret(id: 'c2', name: 'Two', owner: 'bob'));
		$radius->addOutbound(recipientId: 'carol', copy: $this->secret(id: 'c3', name: 'Three', owner: 'carol'));

		$this->notifications->method('notify')->willReturnCallback(
			function (string $subject, string $recipientId): bool {
				if ($recipientId === 'bob') {
					throw new RuntimeException('mail down');
				}

				return true;
			}
		);
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(
			function (string $message) use (&$warnings): void {
				$warnings[] = $message;
			}
		);

		$tally = ['stamped' => 0, 'notified' => 0, 'failed' => 0];
		$this->sender()->warnRecipients(radius: $radius, tally: $tally);

		$this->assertSame(1, $tally['notified']);
		$this->assertSame(1, $tally['failed']);
		$this->assertSame(['Keepiq: could not send shared_secret_compromised to bob: mail down'], $warnings);
	}//end testAFailingRecipientNoticeIsCountedAndTheNextHolderIsStillWarned()

	/**
	 * A grantor listed twice is warned once, naming the grantee.
	 *
	 * @return void
	 */
	public function testAGrantorListedTwiceIsWarnedOnce(): void {
		$radius = new CompromiseBlastRadius();
		$radius->addGrantor(grantorId: 'dave', granteeId: 'alice');
		$radius->addGrantor(grantorId: 'dave', granteeId: 'alice');
		$this->notifications->expects($this->once())->method('notify')->with(
			'emergency_grantee_compromised',
			'dave',
			['granteeUserId' => 'alice'],
			'emergency_contact',
			'alice'
		)->willReturn(true);

		$tally = ['stamped' => 0, 'notified' => 0, 'failed' => 0];
		$this->sender()->warnGrantors(radius: $radius, tally: $tally);

		$this->assertSame(1, $tally['notified']);
	}//end testAGrantorListedTwiceIsWarnedOnce()
}//end class
