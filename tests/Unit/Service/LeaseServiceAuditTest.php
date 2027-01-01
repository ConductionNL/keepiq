<?php

/**
 * The machine-lease audit events (machine-secret-leases).
 *
 * A grant, an expiry and a revoke each record an audit event that names the
 * lease, the application and the secret by id with the lease's lifetime, and
 * nothing of the secret itself. A revoke also raises a rotation flag.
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
 *
 * @spec openspec/specs/machine-secret-leases/spec.md
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use OCA\Keepiq\Db\ApplicationLeasePolicyMapper;
use OCA\Keepiq\Db\MachineLease;
use OCA\Keepiq\Db\MachineLeaseMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\LeasePolicyService;
use OCA\Keepiq\Service\LeaseService;
use OCA\Keepiq\Service\RotationPolicyService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests the audit events and the rotation trigger of LeaseService.
 */
#[AllowMockObjectsWithoutExpectations]
class LeaseServiceAuditTest extends TestCase {

	/**
	 * @var MachineLeaseMapper&MockObject
	 */
	private MachineLeaseMapper&MockObject $leaseMapper;

	/**
	 * @var RotationPolicyService&MockObject
	 */
	private RotationPolicyService&MockObject $rotation;

	/**
	 * The audit events dispatched, in order.
	 *
	 * @var array<int,AuditEvent>
	 */
	private array $events = [];

	/**
	 * The service under test.
	 *
	 * @var LeaseService
	 */
	private LeaseService $service;

	/**
	 * Wire the service with a capturing dispatcher; instance defaults 900/86400.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->leaseMapper = $this->createMock(MachineLeaseMapper::class);
		$this->leaseMapper->method('insert')->willReturnArgument(0);
		$this->leaseMapper->method('update')->willReturnArgument(0);
		$policyMapper = $this->createStub(ApplicationLeasePolicyMapper::class);
		$policyMapper->method('findByApplication')->willThrowException(new DoesNotExistException('none'));
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnCallback(
			static fn (string $app, string $key, int $default = 0): int => $default
		);
		$appConfig->method('getValueBool')->willReturnCallback(
			static fn (string $app, string $key, bool $default = false): bool => $default
		);
		$dispatcher = $this->createStub(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (AuditEvent $event): void {
				$this->events[] = $event;
			}
		);
		$this->rotation = $this->createMock(RotationPolicyService::class);

		$this->service = new LeaseService(
			leaseMapper: $this->leaseMapper,
			policyService: new LeasePolicyService(policyMapper: $policyMapper, appConfig: $appConfig),
			eventDispatcher: $dispatcher,
			rotationService: $this->rotation,
		);
	}//end setUp()

	/**
	 * Assert an event names the lease by ids and lifetime only.
	 *
	 * @param AuditEvent $event The event
	 * @param string $type The expected event type
	 * @param array<int,string> $keys The expected metadata keys
	 *
	 * @return void
	 */
	private function assertIdentifiersOnly(AuditEvent $event, string $type, array $keys): void {
		$this->assertSame($type, $event->getEventType());
		$this->assertSame('lease', $event->getObjectType());
		$metadata = $event->getMetadata();
		$this->assertSame($keys, array_keys($metadata));
		$this->assertSame($event->getObjectId(), $metadata['leaseId']);
		$this->assertSame('sec-1', $metadata['secretId']);
		$this->assertNotEmpty($metadata['expiresAt']);
		foreach (['key', 'login', 'value', 'ciphertext', 'additionalFields', 'totp', 'passkeys'] as $material) {
			$this->assertArrayNotHasKey($material, $metadata);
		}
	}//end assertIdentifiersOnly()

	/**
	 * A grant and its later expiry each record an identifiers-only event, the application as the actor.
	 *
	 * @return void
	 */
	public function testGrantAndExpiryAreAuditedWithoutSecretMaterial(): void {
		$this->leaseMapper->method('findLive')->willReturn(null);
		$lease = $this->service->grantOrReuse(applicationId: 'app-1', secretId: 'sec-1', requestedTtl: 600);

		$granted = $this->events[0];
		$this->assertIdentifiersOnly(event: $granted, type: AuditEventTypes::LEASE_GRANTED, keys: ['leaseId', 'secretId', 'expiresAt', 'ttl']);
		$this->assertSame(AuditEvent::ACTOR_APPLICATION, $granted->getActorType());
		$this->assertSame('app-1', $granted->getActorId());
		$this->assertSame(600, $granted->getMetadata()['ttl']);

		$lease->setExpiresAt(new DateTime('-1 minute'));
		$this->leaseMapper->method('findExpiredActive')->willReturn([$lease]);
		$this->assertSame(1, $this->service->expireDue());

		$this->assertCount(2, $this->events);
		$this->assertIdentifiersOnly(event: $this->events[1], type: AuditEventTypes::LEASE_EXPIRED, keys: ['leaseId', 'secretId', 'expiresAt']);
		$this->assertSame(expected: 'system', actual: $this->events[1]->getActorId(), message: 'an expiry is attributed to the system');
		$this->assertSame($lease->getId(), $this->events[1]->getObjectId());
	}//end testGrantAndExpiryAreAuditedWithoutSecretMaterial()

	/**
	 * An administrator's revoke records the revoker, audits lease.revoked and raises a rotation flag.
	 *
	 * @return void
	 */
	public function testAnAdminRevokeIsAuditedAndRaisesARotationFlag(): void {
		$lease = new MachineLease();
		$lease->setId('lease-1');
		$lease->setApplicationId('app-1');
		$lease->setSecretId('sec-1');
		$lease->setScope('read');
		$lease->setStatus('active');
		$lease->setGrantedAt(new DateTime());
		$lease->setExpiresAt(new DateTime('+15 minutes'));
		$this->rotation->expects($this->once())->method('flag')->with('sec-1', 'lease_revoked');

		$revoked = $this->service->revoke(lease: $lease, actor: 'admin');

		$this->assertSame('revoked', $revoked->getStatus());
		$this->assertSame('admin', $revoked->getRevokedBy());
		$this->assertCount(1, $this->events);
		$this->assertIdentifiersOnly(event: $this->events[0], type: AuditEventTypes::LEASE_REVOKED, keys: ['leaseId', 'secretId', 'expiresAt']);
		$this->assertSame('admin', $this->events[0]->getActorId());
	}//end testAnAdminRevokeIsAuditedAndRaisesARotationFlag()
}//end class
