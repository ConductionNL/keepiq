<?php

/**
 * Unit tests for UnlinkedSubjects.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Notification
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

namespace OCA\Keepiq\Tests\Unit\Notification;

use OCA\Keepiq\Notification\SubjectRendering;
use OCA\Keepiq\Notification\UnlinkedSubjects;
use OCP\IL10N;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * UnlinkedSubjects renders the team folder and emergency subjects without a link.
 */
#[CoversClass(UnlinkedSubjects::class)]
#[UsesClass(SubjectRendering::class)]
#[AllowMockObjectsWithoutExpectations]
class UnlinkedSubjectsTest extends TestCase {
	/**
	 * The notification whose parsed fields are recorded.
	 *
	 * @var INotification&MockObject
	 */
	private INotification $notification;

	/**
	 * The parsed subject, message and link set on the notification.
	 *
	 * @var array<string, string>
	 */
	private array $parsed = [];

	/**
	 * Build a notification that records what is set on it.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->parsed = [];
		$this->notification = $this->createMock(INotification::class);
		foreach (['setParsedSubject' => 'subject', 'setParsedMessage' => 'message', 'setLink' => 'link'] as $method => $key) {
			$this->notification->method($method)->willReturnCallback(
				function (string $value) use ($key): INotification {
					$this->parsed[$key] = $value;
					return $this->notification;
				}
			);
		}
	}//end setUp()

	/**
	 * A rendering of the subject with the given parameters and a pass-through translator.
	 *
	 * @param string $subject The subject.
	 * @param array<string, mixed> $params The parameters.
	 *
	 * @return SubjectRendering
	 */
	private function rendering(string $subject, array $params): SubjectRendering {
		$l10n = $this->createStub(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $p = []): string => vsprintf($text, $p)
		);

		return new SubjectRendering($this->notification, $subject, $params, $l10n);
	}//end rendering()

	/**
	 * Each subject with its parameters, the subject and message it renders.
	 *
	 * @return array<string, array{string, array<string, string>, string, string}>
	 */
	public static function subjects(): array {
		return [
			'team folder shared' => [
				'team_folder_shared',
				['sharedBy' => 'ann'],
				'Team folder shared with you',
				'ann shared a team folder with you. Its secrets are now in your vault.',
			],
			'team folder shared, no sharer' => [
				'team_folder_shared',
				[],
				'Team folder shared with you',
				'a user shared a team folder with you. Its secrets are now in your vault.',
			],
			'join request' => [
				'team_folder_join_request',
				['newMemberId' => 'bob', 'groupId' => 'finance'],
				'Team folder join request',
				'bob joined the group "finance" — approve to share your team folder with them.',
			],
			'grantee compromised, by name' => [
				'emergency_grantee_compromised',
				['grantee_name' => 'Carol', 'granteeUserId' => 'carol'],
				'Emergency contact compromised',
				'Carol had approved emergency access to your vault. Their encryption key was revoked as compromised, so start a key rotation.',
			],
			'access used, by user id' => [
				'emergency_access_accessed',
				['granteeUserId' => 'carol'],
				'Emergency access used',
				'carol accessed your vault through emergency access.',
			],
			'access used, nobody named' => [
				'emergency_access_accessed',
				[],
				'Emergency access used',
				'a trusted contact accessed your vault through emergency access.',
			],
		];
	}//end subjects()

	/**
	 * Every subject renders its subject and message and sets no link.
	 *
	 * @param string $subject The subject.
	 * @param array<string, string> $params The parameters.
	 * @param string $title The expected parsed subject.
	 * @param string $message The expected parsed message.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('subjects')]
	public function testRendersWithoutLink(string $subject, array $params, string $title, string $message): void {
		$rendered = (new UnlinkedSubjects())->render(r: $this->rendering(subject: $subject, params: $params));

		self::assertTrue($rendered);
		self::assertSame(['subject' => $title, 'message' => $message], $this->parsed);
	}//end testRendersWithoutLink()

	/**
	 * Another subject is not recognised and nothing is set.
	 *
	 * @return void
	 */
	public function testOtherSubjectIsNotRendered(): void {
		$rendered = (new UnlinkedSubjects())->render(r: $this->rendering(subject: 'secret_shared', params: []));

		self::assertFalse($rendered);
		self::assertSame([], $this->parsed);
	}//end testOtherSubjectIsNotRendered()
}//end class
