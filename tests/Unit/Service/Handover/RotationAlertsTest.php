<?php

/**
 * Unit tests for RotationAlerts.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Event\Handover\PortalHandoverNoticeEvent;
use OCA\Keepiq\Service\Handover\HandoverNotices;
use OCA\Keepiq\Service\Handover\NoticeObject;
use OCA\Keepiq\Service\Handover\RotationAlerts;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Staff and portal alerts for rotation requests.
 */
#[AllowMockObjectsWithoutExpectations]
class RotationAlertsTest extends TestCase {
	/**
	 * @var HandoverNotices&MockObject
	 */
	private $notices;

	/**
	 * @var SecretMapper&MockObject
	 */
	private $secrets;

	/**
	 * Build the alerts with mocked collaborators.
	 *
	 * @return RotationAlerts
	 */
	private function alerts(): RotationAlerts {
		$this->notices = $this->createMock(HandoverNotices::class);
		$this->secrets = $this->createMock(SecretMapper::class);
		return new RotationAlerts($this->notices, $this->secrets);
	}//end alerts()

	/**
	 * Build a request, optionally an incident.
	 *
	 * @param boolean $incident Whether it is an incident
	 *
	 * @return RotationRequest
	 */
	private function request(bool $incident): RotationRequest {
		$request = new RotationRequest();
		$request->setId('r-1');
		$request->setReference('ROT-1');
		$request->setRequestedByName('Anna');
		$request->setReason('leaked');
		$request->setIncident($incident);
		return $request;
	}//end request()

	/**
	 * Build the item and handover the request is about.
	 *
	 * @return array{0: HandoverItem, 1: Handover}
	 */
	private function target(): array {
		$item = new HandoverItem();
		$item->setId('i-1');
		$item->setLabel('API key');
		$item->setSecretId('s-1');
		$handover = new Handover();
		$handover->setId('h-1');
		$handover->setCreatedBy('alice');
		$handover->setClientOrganisationName('Acme');
		return [$item, $handover];
	}//end target()

	/**
	 * A plain request tells the handover's creator and the portal.
	 *
	 * @return void
	 */
	public function testRequestedTellsTheCreatorAndThePortal(): void {
		$alerts = $this->alerts();
		[$item, $handover] = $this->target();
		$this->notices->expects($this->once())->method('staff')
			->with('alice', 'rotation_requested', $this->anything(), new NoticeObject(id: 'r-1', type: HandoverNotices::OBJECT_REQUEST));
		$this->notices->expects($this->once())->method('portal')
			->with(PortalHandoverNoticeEvent::KIND_ROTATION_PROGRESS, $handover, 0, []);

		$alerts->requested($this->request(false), $item, $handover);
	}//end testRequestedTellsTheCreatorAndThePortal()

	/**
	 * An incident also tells the user who owns the secret.
	 *
	 * @return void
	 */
	public function testIncidentAlsoTellsTheSecretOwner(): void {
		$alerts = $this->alerts();
		[$item, $handover] = $this->target();
		$secret = new Secret();
		$secret->setOwnerType('user');
		$secret->setOwnerId('bob');
		$this->secrets->method('findById')->willReturn($secret);
		$told = [];
		$this->notices->method('staff')->willReturnCallback(
			function (string $uid, string $subject) use (&$told): void {
				$told[$uid] = $subject;
			}
		);

		$alerts->requested($this->request(true), $item, $handover);
		$this->assertSame(['alice' => 'rotation_incident', 'bob' => 'rotation_incident'], $told);
	}//end testIncidentAlsoTellsTheSecretOwner()

	/**
	 * A group-owned or missing secret adds nobody.
	 *
	 * @return void
	 */
	public function testIncidentSkipsGroupOwnedAndMissingSecrets(): void {
		$alerts = $this->alerts();
		[$item, $handover] = $this->target();
		$secret = new Secret();
		$secret->setOwnerType('group');
		$secret->setOwnerId('ops');
		$calls = 0;
		$this->secrets->method('findById')->willReturnCallback(
			function () use (&$calls, $secret): Secret {
				$calls++;
				return $calls === 1 ? $secret : throw new DoesNotExistException('x');
			}
		);
		$this->notices->expects($this->exactly(2))->method('staff')->with('alice');

		$alerts->requested($this->request(true), $item, $handover);
		$alerts->requested($this->request(true), $item, $handover);
	}//end testIncidentSkipsGroupOwnedAndMissingSecrets()
}//end class
