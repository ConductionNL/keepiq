<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Pins what RotationPolicyService::upsertPolicy() stores and audits.
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Service
 * @author   Conduction B.V. <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 *
 * @spec openspec/specs/rotation-expiry-policies/spec.md#requirement-expiry-policies-with-admin-default-and-user-override
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\ExpiryPolicyTerms;
use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Db\ExpiryPolicy;
use OCA\Keepiq\Db\ExpiryPolicyMapper;
use OCA\Keepiq\Db\RotationFlagMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\FolderOwnershipGuard;
use OCP\AppFramework\Db\DoesNotExistException;
use OCA\Keepiq\Service\RotationFlagService;
use OCA\Keepiq\Service\RotationPolicyService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Expiry policy upsert outcomes.
 */
class ExpiryPolicyUpsertTest extends TestCase {

	/**
	 * The policy mapper.
	 *
	 * @var ExpiryPolicyMapper&Stub
	 */
	private ExpiryPolicyMapper $policyMapper;

	/**
	 * The audit events dispatched.
	 *
	 * @var list<AuditEvent>
	 */
	private array $events = [];

	/**
	 * The service under test.
	 *
	 * @var RotationPolicyService
	 */
	private RotationPolicyService $service;

	/**
	 * The folder mapper behind the ownership guard.
	 *
	 * @var FolderMapper&MockObject
	 */
	private FolderMapper $folderMapper;

	/**
	 * Wire the service with a recording dispatcher.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->policyMapper = $this->createMock(ExpiryPolicyMapper::class);
		$dispatcher = $this->createStub(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function (object $event): void {
			if ($event instanceof AuditEvent) {
				$this->events[] = $event;
			}
		});
		$this->folderMapper = $this->createStub(FolderMapper::class);
		$this->service = new RotationPolicyService(
			policyMapper: $this->policyMapper,
			flagService: new RotationFlagService(
				flagMapper: $this->createStub(RotationFlagMapper::class),
				secretMapper: $this->createStub(SecretMapper::class),
				eventDispatcher: null,
			),
			appConfig: $this->createStub(IAppConfig::class),
			eventDispatcher: $dispatcher,
			folderOwnership: new FolderOwnershipGuard(mapper: $this->folderMapper),
		);
	}//end setUp()

	/**
	 * A first policy for a scope is inserted with its owner, scope and
	 * normalised reminders, and audited once.
	 *
	 * @return void
	 */
	public function testAFirstPolicyIsInsertedAndAudited(): void {
		$this->policyMapper->method('findByOwner')->willReturn([]);
		$this->policyMapper->expects($this->never())->method('update');
		$this->policyMapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$policy = $this->service->upsertPolicy(userId: 'alice', terms: new ExpiryPolicyTerms(scope: 'type', scopeId: 't-1', maxAgeDays: 90, reminderDays: ['7', 0, -3, 30]));

		$this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $policy->getId());
		$this->assertSame(
			['alice', 'type', 't-1', 'alice', 90, '[7,30]'],
			[$policy->getOwnerId(), $policy->getScope(), $policy->getScopeId(), $policy->getCreatedBy(), $policy->getMaxAgeDays(), $policy->getReminderDays()]
		);
		$this->assertNotNull($policy->getCreatedAt());
		$this->assertNotNull($policy->getUpdatedAt());
		$this->assertCount(1, $this->events);
		$this->assertSame(AuditEventTypes::POLICY_EXPIRY_CHANGED, $this->events[0]->getEventType());
		$this->assertSame('alice', $this->events[0]->getActorId());
		$this->assertSame($policy->getId(), $this->events[0]->getObjectId());
		$this->assertSame(['scope' => 'type', 'scopeId' => 't-1'], $this->events[0]->getMetadata());
	}//end testAFirstPolicyIsInsertedAndAudited()

	/**
	 * An existing policy for the same scope is updated in place: its id and
	 * creation stay, its limit and reminders change.
	 *
	 * @return void
	 */
	public function testAnExistingPolicyIsUpdatedInPlace(): void {
		$other = new ExpiryPolicy();
		$other->setId('p-other');
		$other->setScope('type');
		$other->setScopeId('t-2');
		$existing = new ExpiryPolicy();
		$existing->setId('p-1');
		$existing->setScope('type');
		$existing->setScopeId('t-1');
		$existing->setCreatedBy('alice');
		$existing->setCreatedAt(new DateTime('2026-01-01T00:00:00+00:00'));
		$existing->setMaxAgeDays(30);
		$existing->setReminderDays('[1]');
		$this->policyMapper->method('findByOwner')->willReturnMap([['alice', [$other, $existing]]]);
		$this->policyMapper->expects($this->never())->method('insert');
		$this->policyMapper->expects($this->once())->method('update')->with($existing)->willReturnArgument(0);

		$policy = $this->service->upsertPolicy(userId: 'alice', terms: new ExpiryPolicyTerms(scope: 'type', scopeId: 't-1', maxAgeDays: null));

		$this->assertSame($existing, $policy);
		$this->assertSame(['p-1', null, null], [$policy->getId(), $policy->getMaxAgeDays(), $policy->getReminderDays()]);
		$this->assertSame('2026-01-01T00:00:00+00:00', $policy->getCreatedAt()->format(DATE_ATOM));
		$this->assertSame(['scope' => 'type', 'scopeId' => 't-1'], $this->events[0]->getMetadata());
		$this->assertSame('p-1', $this->events[0]->getObjectId());
	}//end testAnExistingPolicyIsUpdatedInPlace()

	/**
	 * Invalid input is refused before any read, in check order.
	 *
	 * @return void
	 */
	public function testInvalidInputIsRefusedBeforeAnyRead(): void {
		$this->policyMapper->expects($this->never())->method('findByOwner');
		$cases = [
			['vault', '', 0, 'scope must be type or folder'],
			['folder', '', 0, 'scopeId is required'],
			['folder', 'f-1', 0, 'maxAgeDays must be positive or null'],
		];
		foreach ($cases as [$scope, $scopeId, $maxAge, $message]) {
			try {
				$this->service->upsertPolicy(userId: 'alice', terms: new ExpiryPolicyTerms(scope: $scope, scopeId: $scopeId, maxAgeDays: $maxAge));
				$this->fail('accepted ' . $scope);
			} catch (InvalidArgumentException $exception) {
				$this->assertSame($message, $exception->getMessage());
			}
		}

		$this->assertSame([], $this->events);
	}//end testInvalidInputIsRefusedBeforeAnyRead()

	/**
	 * A folder policy on a folder that does not exist, or on another user's
	 * folder, is refused as not found and nothing is stored or audited
	 * (keepiq: a non-admin could store a policy on any made-up folder id).
	 *
	 * @return void
	 */
	public function testAFolderPolicyOnAFolderTheCallerDoesNotOwnIsNotFound(): void {
		$foreign = new Folder();
		$foreign->setOwnerType('user');
		$foreign->setOwnerId('bob');
		$this->folderMapper->method('findById')->willReturnCallback(
			static function (string $id) use ($foreign): Folder {
				if ($id === 'f-bob') {
					return $foreign;
				}

				throw new DoesNotExistException('none');
			}
		);
		$this->policyMapper->expects($this->never())->method('insert');
		$this->policyMapper->expects($this->never())->method('update');

		foreach (['f-missing', 'f-bob'] as $folderId) {
			try {
				$this->service->upsertPolicy(userId: 'alice', terms: new ExpiryPolicyTerms(scope: 'folder', scopeId: $folderId, maxAgeDays: 30));
				$this->fail('stored a policy on ' . $folderId);
			} catch (NotFoundException $exception) {
				$this->assertSame('Folder not found', $exception->getMessage());
			}
		}

		$this->assertSame([], $this->events);
	}//end testAFolderPolicyOnAFolderTheCallerDoesNotOwnIsNotFound()

	/**
	 * A folder policy on the caller's own folder is stored.
	 *
	 * @return void
	 */
	public function testAFolderPolicyOnTheCallersOwnFolderIsStored(): void {
		$own = new Folder();
		$own->setOwnerType('user');
		$own->setOwnerId('alice');
		$this->folderMapper->method('findById')->willReturnMap([['f-alice', $own]]);
		$this->policyMapper->method('findByOwner')->willReturn([]);
		$this->policyMapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$policy = $this->service->upsertPolicy(userId: 'alice', terms: new ExpiryPolicyTerms(scope: 'folder', scopeId: 'f-alice', maxAgeDays: 30));

		$this->assertSame(['folder', 'f-alice'], [$policy->getScope(), $policy->getScopeId()]);
	}//end testAFolderPolicyOnTheCallersOwnFolderIsStored()
}//end class
