<?php

/**
 * Unit tests for HandoverSubjects.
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

use InvalidArgumentException;
use OCA\Keepiq\Notification\HandoverSubjects;
use OCA\Keepiq\Notification\SubjectRendering;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * HandoverSubjects renders the handover and rotation notifications and links them into the dashboard.
 */
#[CoversClass(HandoverSubjects::class)]
#[UsesClass(SubjectRendering::class)]
#[AllowMockObjectsWithoutExpectations]
class HandoverSubjectsTest extends TestCase {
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
		$this->notification->method('getObjectId')->willReturn('rq-9');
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
	 * A URL generator that answers the dashboard route.
	 *
	 * @return IURLGenerator&MockObject
	 */
	private function urls(): IURLGenerator {
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRoute')->willReturnMap([['keepiq.dashboard.page', '/apps/keepiq/']]);
		$url->method('getAbsoluteURL')->willReturnCallback(static fn (string $p): string => 'https://cloud.example' . $p);
		return $url;
	}//end urls()

	/**
	 * Each subject renders its own subject, message and dashboard path.
	 *
	 * @return array<string, array{string, string, string, string}>
	 */
	public static function subjects(): array {
		return [
			'shown' => ['handover_shown', 'A handover was shown', 'Ann of Acme showed "DB password".', 'handovers'],
			'confirmed' => ['handover_confirmed', 'A handover was confirmed', 'Ann of Acme confirmed "DB password".', 'handovers'],
			'unconfirmed' => ['handover_unconfirmed', 'A handover is not confirmed yet', 'Ann of Acme showed "DB password" 48 hours ago and has not confirmed it.', 'handovers'],
			'throttled' => ['handover_reveal_throttled', 'Repeated reveal attempts', '"DB password" for Acme was tried too often. Check with the client and revoke it if needed.', 'handovers'],
			'unavailable' => ['handover_key_unavailable', 'A handover could not be opened', '"DB password" for Acme could not be opened and has expired. Send it again from the vault.', 'handovers'],
			'rotation' => ['rotation_requested', 'Rotation requested', 'Ann of Acme asks for a new "DB password" (REF-1).', 'handovers/rotation/rq-9'],
			'incident' => ['rotation_incident', 'Suspected misuse reported', 'Ann of Acme suspects misuse of "DB password" (REF-1). Treat it as an incident.', 'handovers/rotation/rq-9'],
			'audit gap' => ['handover_audit_gap', 'Handover audit entries are missing', '3 handover item(s) changed without an audit entry: i1,i2,i3', 'handovers'],
		];
	}//end subjects()

	/**
	 * Every handover subject is rendered and linked.
	 *
	 * @param string $subject The subject.
	 * @param string $title The expected parsed subject.
	 * @param string $message The expected parsed message.
	 * @param string $path The expected dashboard path.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('subjects')]
	public function testRendersEachSubject(string $subject, string $title, string $message, string $path): void {
		$params = ['label' => 'DB password', 'client' => 'Acme', 'contact' => 'Ann', 'reference' => 'REF-1', 'count' => 3, 'itemIds' => 'i1,i2,i3'];

		$this->assertTrue((new HandoverSubjects($this->urls()))->render($this->rendering($subject, $params)));

		$this->assertSame(['subject' => $title, 'message' => $message, 'link' => 'https://cloud.example/apps/keepiq/' . $path], $this->parsed);
	}//end testRendersEachSubject()

	/**
	 * Missing parameters render as empty text rather than failing.
	 *
	 * @return void
	 */
	public function testMissingParametersRenderEmpty(): void {
		(new HandoverSubjects($this->urls()))->render($this->rendering('rotation_requested', []));

		$this->assertSame(' of  asks for a new "" ().', $this->parsed['message']);
	}//end testMissingParametersRenderEmpty()

	/**
	 * A subject that is not a handover subject is left for another renderer, untouched.
	 *
	 * @return void
	 */
	public function testOtherSubjectsAreNotHandled(): void {
		$this->assertFalse((new HandoverSubjects($this->urls()))->render($this->rendering('secret_shared', [])));
		$this->assertSame([], $this->parsed);
		$this->assertContains('handover_audit_gap', HandoverSubjects::SUBJECTS);
		$this->assertCount(8, HandoverSubjects::SUBJECTS);
	}//end testOtherSubjectsAreNotHandled()

	/**
	 * When the link cannot be built the notification is still rendered, without a link.
	 *
	 * @return void
	 */
	public function testAMissingRouteLeavesTheLinkOut(): void {
		$url = $this->createStub(IURLGenerator::class);
		$url->method('linkToRoute')->willThrowException(new InvalidArgumentException('no route'));

		$this->assertTrue((new HandoverSubjects($url))->render($this->rendering('handover_shown', ['label' => 'x'])));

		$this->assertArrayHasKey('subject', $this->parsed);
		$this->assertArrayNotHasKey('link', $this->parsed);
	}//end testAMissingRouteLeavesTheLinkOut()
}//end class
