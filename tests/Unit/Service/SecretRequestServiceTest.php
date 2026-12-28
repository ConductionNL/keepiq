<?php

/**
 * Unit tests for SecretRequestService.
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
use OCA\Keepiq\Db\Application;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRequest;
use OCA\Keepiq\Db\SecretRequestMapper;
use OCA\Keepiq\Db\SecretType;
use OCA\Keepiq\Db\SecretTypeMapper;
use OCA\Keepiq\Event\SuiteMigrationAbortedEvent;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\StaleWriteException;
use OCA\Keepiq\Exception\ViewOnlyCopyException;
use OCA\Keepiq\Listener\SuiteMigrationAbortedListener;
use OCA\Keepiq\Service\NotificationService;
use OCA\Keepiq\Service\RequestedFields;
use OCA\Keepiq\Service\SecretPlaceholderCleaner;
use OCA\Keepiq\Service\SecretRequestOutbox;
use OCA\Keepiq\Service\SecretRequestPolicy;
use OCA\Keepiq\Service\SecretRequestService;
use OCA\Keepiq\Service\SecretRequestSuiteLockService;
use OCA\Keepiq\Service\SecretService;
use OCA\Keepiq\Service\ViewOnlyCopyGuard;
use OCA\Keepiq\Service\WriteLockService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for SecretRequestService.
 */
class SecretRequestServiceTest extends TestCase {

	/**
	 * Service under test.
	 *
	 * @var SecretRequestService
	 */
	private SecretRequestService $service;

	/**
	 * Mock mapper.
	 *
	 * @var SecretRequestMapper
	 */
	private SecretRequestMapper $mapper;

	/**
	 * Suite-lock service under test.
	 *
	 * @var SecretRequestSuiteLockService
	 */
	private SecretRequestSuiteLockService $suiteLockService;

	/**
	 * Set up fixtures.
	 *
	 * @return void
	 */
	/**
	 * Reads the Secret a filled request writes to.
	 *
	 * @var SecretMapper&MockObject
	 */
	private SecretMapper&MockObject $secretMapper;

	/**
	 * Hands out the SecretService double.
	 *
	 * SecretService is resolved from the container at call time rather than
	 * injected, because it declares an optional SecretRequestService of its own
	 * and a constructor dependency would close an autowiring cycle.
	 *
	 * @var ContainerInterface&MockObject
	 */
	private ContainerInterface&MockObject $container;

	/**
	 * The write path a fill is expected to go through.
	 *
	 * @var SecretService&MockObject
	 */
	private SecretService&MockObject $secretService;

	protected function setUp(): void {
		$this->secretMapper = $this->createMock(SecretMapper::class);
		$this->secretService = $this->createMock(SecretService::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->container->method('get')->willReturn($this->secretService);

		$this->mapper = $this->createMock(originalClassName: SecretRequestMapper::class);
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$this->service = new SecretRequestService(
			mapper: $this->mapper,
			policy: new SecretRequestPolicy(
				mapper: $this->mapper,
				suiteMapper: $this->activeSuites(),
				typeMapper: $this->namedTypes()
			),
			outbox: new SecretRequestOutbox(),
			logger: $logger,
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$this->suiteLockService = new SecretRequestSuiteLockService(
			mapper: $this->mapper,
			logger: $logger,
		);
	}//end setUp()

	/**
	 * Test create generates a token and inserts a pending request.
	 *
	 * @return void
	 */
	public function testCreateGeneratesTokenAndPersists(): void {
		$captured = null;
		$this->mapper->expects($this->once())
			->method('insert')
			->willReturnCallback(
				static function (SecretRequest $entity) use (&$captured) {
					$captured = $entity;
					return $entity;
				}
			);

		$result = $this->service->create(
			secretId: 'sec-1',
			encryptionSuiteId: 'suite-1',
			requestedFields: new RequestedFields(names: ['password', 'login']),
			isReRequest: false,
			expiresAt: null,
			userId: 'alice'
		);

		$this->assertSame($captured, $result);
		$this->assertSame('sec-1', $result->getSecretId());
		$this->assertSame('suite-1', $result->getEncryptionSuiteId());
		$this->assertSame(SecretRequest::STATUS_PENDING, $result->getStatus());
		$this->assertFalse($result->getIsReRequest());
		$this->assertSame('["password","login"]', $result->getRequestedFields());
		$this->assertSame(32, strlen($result->getToken()), '32-char hex token expected');
		$this->assertSame('alice', $result->getCreatedBy());
		$this->assertNotNull($result->getCreatedAt());
	}//end testCreateGeneratesTokenAndPersists()

	/**
	 * Field names that cannot be written as JSON are stored as an empty list
	 * rather than failing the request.
	 *
	 * @return void
	 */
	public function testCreateStoresAnEmptyListForFieldNamesThatAreNotJson(): void {
		$this->mapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$result = $this->service->create(
			secretId: 'sec-1',
			encryptionSuiteId: 'suite-1',
			requestedFields: new RequestedFields(names: ["\xff\xfe"]),
			isReRequest: false,
			expiresAt: null,
			userId: 'alice'
		);

		$this->assertSame('[]', $result->getRequestedFields());
	}//end testCreateStoresAnEmptyListForFieldNamesThatAreNotJson()

	/**
	 * Test create rejects empty requestedFields.
	 *
	 * @return void
	 */
	public function testCreateRejectsEmptyFields(): void {
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('requestedFields cannot be empty');

		$this->service->create(
			secretId: 'sec-1',
			encryptionSuiteId: 'suite-1',
			requestedFields: new RequestedFields(names: []),
			isReRequest: false,
			expiresAt: null,
			userId: 'alice'
		);
	}//end testCreateRejectsEmptyFields()

	/**
	 * Test create stores the schemas of the requested custom fields and returns them.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	public function testCreateStoresTheFieldSchemas(): void {
		$this->mapper->method('insert')->willReturnArgument(0);

		$result = $this->service->create(
			secretId: 'sec-1',
			encryptionSuiteId: 'suite-1',
			requestedFields: new RequestedFields(names: ['key', 'PIN'], schemas: ['PIN' => ['type' => 'string', 'pattern' => '^[0-9]{4,6}$', 'hidden' => true]]),
			isReRequest: false,
			expiresAt: null,
			userId: 'alice',
		);

		$this->assertSame(
			expected: ['PIN' => ['type' => 'string', 'pattern' => '^[0-9]{4,6}$', 'hidden' => true]],
			actual: json_decode(json: (string)$result->getFieldSchemas(), associative: true)
		);
		$this->assertEquals(
			expected: (object)['PIN' => ['type' => 'string', 'pattern' => '^[0-9]{4,6}$', 'hidden' => true]],
			actual: $result->jsonSerialize()['fieldSchemas']
		);
	}//end testCreateStoresTheFieldSchemas()

	/**
	 * Test create refuses a schema for a field the request does not ask for.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	public function testCreateRefusesASchemaForAFieldNotRequested(): void {
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(exception: InvalidArgumentException::class);

		$this->service->create(
			secretId: 'sec-1',
			encryptionSuiteId: 'suite-1',
			requestedFields: new RequestedFields(names: ['key'], schemas: ['PIN' => ['type' => 'string']]),
			isReRequest: false,
			expiresAt: null,
			userId: 'alice',
		);
	}//end testCreateRefusesASchemaForAFieldNotRequested()

	/**
	 * A request for an application's secret is refused when it names a field
	 * schema: the fill writes the application's blob as sealed, so the schema
	 * could never reach the secret. Without one the request is stored.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	public function testARequestForAnApplicationsSecretRefusesFieldSchemas(): void {
		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('application');
		$secret->setOwnerId('app-1');
		$this->secretMapper->method('findById')->willReturn($secret);
		$this->mapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$stored = $this->service->create(
			secretId: 'sec-1',
			encryptionSuiteId: 'suite-1',
			requestedFields: new RequestedFields(names: ['key', 'PIN']),
			isReRequest: false,
			expiresAt: null,
			userId: 'alice',
		);
		$this->assertSame('sec-1', $stored->getSecretId());

		try {
			$this->service->create(
				secretId: 'sec-1',
				encryptionSuiteId: 'suite-1',
				requestedFields: new RequestedFields(names: ['key', 'PIN'], schemas: ['PIN' => ['type' => 'string', 'hidden' => true]]),
				isReRequest: false,
				expiresAt: null,
				userId: 'alice',
			);
			$this->fail('A field schema on an application\'s secret was accepted');
		} catch (InvalidArgumentException $e) {
			$this->assertSame("A request for an application's secret cannot carry field schemas", $e->getMessage());
			$this->assertSame(400, $e->getCode());
		}
	}//end testARequestForAnApplicationsSecretRefusesFieldSchemas()

	/**
	 * Test approve flips a pending request to fulfilled and sets the timestamp.
	 *
	 * @return void
	 */
	public function testApprovePendingMarksFulfilled(): void {
		$entity = new SecretRequest();
		$entity->setId('req-1');
		$entity->setSecretId('sec-1');
		$entity->setStatus(SecretRequest::STATUS_PENDING);
		$entity->setCreatedBy('alice');

		$this->mapper->expects($this->once())
			->method('findById')
			->with('req-1')
			->willReturn($entity);

		$this->mapper->expects($this->once())
			->method('update')
			->willReturnArgument(0);

		$result = $this->service->approve(requestId: 'req-1', userId: 'alice');

		$this->assertSame(SecretRequest::STATUS_FULFILLED, $result->getStatus());
		$this->assertNotNull($result->getFulfilledAt());
	}//end testApprovePendingMarksFulfilled()

	/**
	 * Test approve rejects requests created by someone else.
	 *
	 * @return void
	 */
	public function testApproveRejectsNonOwner(): void {
		$entity = new SecretRequest();
		$entity->setId('req-1');
		$entity->setStatus(SecretRequest::STATUS_PENDING);
		$entity->setCreatedBy('alice');

		$this->mapper->expects($this->once())
			->method('findById')
			->willReturn($entity);

		$this->mapper->expects($this->never())->method('update');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Not authorized');

		$this->service->approve(requestId: 'req-1', userId: 'mallory');
	}//end testApproveRejectsNonOwner()

	/**
	 * Test approve rejects expired requests.
	 *
	 * @return void
	 */
	public function testApproveRejectsExpired(): void {
		$entity = new SecretRequest();
		$entity->setId('req-1');
		$entity->setStatus(SecretRequest::STATUS_PENDING);
		$entity->setCreatedBy('alice');
		$entity->setExpiresAt(new DateTime('2000-01-01T00:00:00+00:00'));

		$this->mapper->expects($this->once())
			->method('findById')
			->willReturn($entity);

		$this->mapper->expects($this->never())->method('update');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Request has expired');

		$this->service->approve(requestId: 'req-1', userId: 'alice');
	}//end testApproveRejectsExpired()

	/**
	 * Test approve rejects requests that are not pending.
	 *
	 * @return void
	 */
	public function testApproveRejectsAlreadyFulfilled(): void {
		$entity = new SecretRequest();
		$entity->setId('req-1');
		$entity->setStatus(SecretRequest::STATUS_FULFILLED);
		$entity->setCreatedBy('alice');

		$this->mapper->expects($this->once())
			->method('findById')
			->willReturn($entity);

		$this->mapper->expects($this->never())->method('update');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('not pending');

		$this->service->approve(requestId: 'req-1', userId: 'alice');
	}//end testApproveRejectsAlreadyFulfilled()

	/**
	 * Test decline flips a pending request to declined.
	 *
	 * @return void
	 */
	public function testDeclinePendingMarksDeclined(): void {
		$entity = new SecretRequest();
		$entity->setId('req-1');
		$entity->setStatus(SecretRequest::STATUS_PENDING);
		$entity->setCreatedBy('alice');

		$this->mapper->expects($this->once())
			->method('findById')
			->willReturn($entity);

		$this->mapper->expects($this->once())
			->method('update')
			->willReturnArgument(0);

		$result = $this->service->decline(requestId: 'req-1', userId: 'alice');

		$this->assertSame(SecretRequest::STATUS_DECLINED, $result->getStatus());
	}//end testDeclinePendingMarksDeclined()

	/**
	 * Test 404 when the request does not exist.
	 *
	 * @return void
	 */
	public function testApproveThrowsWhenNotFound(): void {
		$this->mapper->expects($this->once())
			->method('findById')
			->willThrowException(new DoesNotExistException('nope'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Request not found');

		$this->service->approve(requestId: 'missing', userId: 'alice');
	}//end testApproveThrowsWhenNotFound()

	/**
	 * getByToken returns the entity for a healthy pending request.
	 *
	 * @return void
	 */
	public function testGetByTokenReturnsPendingEntity(): void {
		$entity = $this->buildPending();

		$this->mapper->expects($this->once())
			->method('findByToken')
			->with('tok-good')
			->willReturn($entity);

		$this->assertSame($entity, $this->service->getByToken(token: 'tok-good'));
	}//end testGetByTokenReturnsPendingEntity()

	/**
	 * getByToken throws 404 when no row exists.
	 *
	 * @return void
	 */
	public function testGetByTokenThrows404OnUnknown(): void {
		$this->mapper->method('findByToken')->willThrowException(new DoesNotExistException('nope'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionCode(404);

		$this->service->getByToken(token: 'tok-bogus');
	}//end testGetByTokenThrows404OnUnknown()

	/**
	 * getByToken throws 423 for locked requests.
	 *
	 * @return void
	 */
	public function testGetByTokenThrows423OnLocked(): void {
		$entity = $this->buildPending();
		$entity->setStatus(SecretRequest::STATUS_LOCKED);
		$this->mapper->method('findByToken')->willReturn($entity);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionCode(423);

		$this->service->getByToken(token: 'tok-locked');
	}//end testGetByTokenThrows423OnLocked()

	/**
	 * getByToken throws 410 for fulfilled requests.
	 *
	 * @return void
	 */
	public function testGetByTokenThrows410OnFulfilled(): void {
		$entity = $this->buildPending();
		$entity->setStatus(SecretRequest::STATUS_FULFILLED);
		$this->mapper->method('findByToken')->willReturn($entity);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionCode(410);

		$this->service->getByToken(token: 'tok-done');
	}//end testGetByTokenThrows410OnFulfilled()

	/**
	 * getByToken throws 408 when the request has expired.
	 *
	 * @return void
	 */
	public function testGetByTokenThrows408OnExpired(): void {
		$entity = $this->buildPending();
		$entity->setExpiresAt(new DateTime('2020-01-01'));
		$this->mapper->method('findByToken')->willReturn($entity);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionCode(408);

		$this->service->getByToken(token: 'tok-stale');
	}//end testGetByTokenThrows408OnExpired()

	/**
	 * fill flips status to fulfilled + dispatches request_fulfilled.
	 *
	 * @return void
	 */
	public function testFillMarksFulfilledAndNotifies(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['key', 'login']));

		// First lookup via getByToken, second atomic re-read.
		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);

		$this->mapper->expects($this->once())
			->method('update')
			->willReturnArgument(0);

		$notifier = $this->createMock(originalClassName: NotificationService::class);
		$notifier->expects($this->once())
			->method('notify')
			->with(
				$this->equalTo('request_fulfilled'),
				$this->equalTo('requester'),
				$this->arrayHasKey('secret_id'),
				$this->equalTo('secret'),
				$this->equalTo('sec-1'),
			)
			->willReturn(true);

		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$service = new SecretRequestService(
			mapper: $this->mapper,
			policy: new SecretRequestPolicy(
				mapper: $this->mapper,
				suiteMapper: $this->activeSuites(),
				typeMapper: $this->namedTypes()
			),
			outbox: new SecretRequestOutbox(notificationService: $notifier),
			logger: $logger,
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		// The linked Secret, user-owned.
		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('requester');
		$this->secretMapper->method('findById')->willReturn($secret);

		// The point of the fix: the submitted ciphertext reaches the Secret,
		// through SecretService so the version snapshot and the
		// possibly-compromised clearing both happen. It previously went nowhere
		// and the request was marked fulfilled regardless.
		$this->secretService->expects($this->once())
			->method('update')
			->with(
				'sec-1',
				['key' => 'CIPHER_KEY', 'login' => 'CIPHER_LOGIN'],
				'requester'
			)
			->willReturn($secret);

		$result = $service->fill(
			token: 'tok-good',
			encryptedFields: ['key' => 'CIPHER_KEY', 'login' => 'CIPHER_LOGIN'],
		);

		$this->assertSame(SecretRequest::STATUS_FULFILLED, $result->getStatus());
		$this->assertNotNull($result->getFulfilledAt());
	}//end testFillMarksFulfilledAndNotifies()

	/**
	 * An application-owned secret goes through the application write path.
	 *
	 * SecretService::update() hard-requires `ownerType === 'user'`, so an
	 * application-owned request — the entire point of application-initiated
	 * requests — cannot use it. Routing by owner type is what keeps that case
	 * working rather than throwing a Forbidden the recipient cannot act on.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-fill-in-via-link
	 */
	public function testFillOnAnApplicationOwnedSecretUsesTheApplicationPath(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['key']));

		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);

		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('application');
		$secret->setOwnerId('app-1');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->secretService->expects($this->once())
			->method('updateByApplication')
			->with('sec-1', ['key' => 'CIPHER'], 'app-1')
			->willReturn($secret);
		$this->secretService->expects($this->never())->method('update');

		$service = new SecretRequestService(
			mapper: $this->mapper,
			policy: new SecretRequestPolicy(
				mapper: $this->mapper,
				suiteMapper: $this->activeSuites(),
				typeMapper: $this->namedTypes()
			),
			outbox: new SecretRequestOutbox(),
			logger: $this->createMock(LoggerInterface::class),
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$result = $service->fill(token: 'tok-good', encryptedFields: ['key' => 'CIPHER']);

		$this->assertSame(SecretRequest::STATUS_FULFILLED, $result->getStatus());
	}//end testFillOnAnApplicationOwnedSecretUsesTheApplicationPath()

	/**
	 * A field with nowhere to be stored is refused, not silently dropped.
	 *
	 * `requested_fields` is free-form JSON, so a request can name anything.
	 * Accepting such a name and storing it nowhere is the defect being fixed;
	 * refusing keeps the request fillable once the caller corrects it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-fill-in-via-link
	 */
	public function testFillRefusesAFieldThatCannotBeStored(): void {
		$entity = $this->buildPending();
		// A name that is neither reserved nor deliverable as an additional
		// member, because it was sent as its own top-level ciphertext key.
		$entity->setRequestedFields(json_encode(['additionalFields']));

		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);

		// Neither the status nor the secret may move.
		$this->mapper->expects($this->never())->method('update');
		$this->secretService->expects($this->never())->method('update');

		$service = new SecretRequestService(
			mapper: $this->mapper,
			policy: new SecretRequestPolicy(
				mapper: $this->mapper,
				suiteMapper: $this->activeSuites(),
				typeMapper: $this->namedTypes()
			),
			outbox: new SecretRequestOutbox(),
			logger: $this->createMock(LoggerInterface::class),
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$this->expectException(InvalidArgumentException::class);

		$service->fill(token: 'tok-good', encryptedFields: ['api-key' => 'CIPHER']);
	}//end testFillRefusesAFieldThatCannotBeStored()

	/**
	 * Fills that put a value in the wrong bucket, with the refusal each gets.
	 *
	 * @return array<string,array{0:list<string>,1:array<string,string>,2:array<string,string>,3:string}>
	 */
	public static function misplacedFills(): array {
		return [
			'url as ciphertext'      => [['key'], ['key' => 'C', 'url' => 'C'], [], 'Field "url" is plaintext metadata and must be sent in plainFields'],
			'a member on its own'    => [['key'], ['key' => 'C', 'api-key' => 'C'], [], 'Field "api-key" cannot be stored on a secret. Additional members belong inside the "additionalFields" blob, keyed by their own names.'],
			'the key in plain'       => [['url'], [], ['url' => 'P', 'key' => 'P'], 'Field "key" is not plaintext metadata and must be encrypted'],
		];
	}//end misplacedFills()

	/**
	 * A value in the wrong bucket is refused with 400 and its reason, before
	 * the secret is read or the request moves.
	 *
	 * @param list<string>          $requested The requested fields
	 * @param array<string,string> $encrypted The encrypted bucket
	 * @param array<string,string> $plain     The plaintext bucket
	 * @param string               $message   The refusal
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('misplacedFills')]
	public function testFillRefusesAMisplacedValueWithItsReason(array $requested, array $encrypted, array $plain, string $message): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode($requested));
		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->expects($this->never())->method('update');
		$this->secretMapper->expects($this->never())->method('findById');

		try {
			$this->makeFillService()->fill(token: 'tok-good', encryptedFields: $encrypted, plainFields: $plain);
			$this->fail('A misplaced value must be refused');
		} catch (InvalidArgumentException $exception) {
			$this->assertSame([$message, 400], [$exception->getMessage(), $exception->getCode()]);
		}
	}//end testFillRefusesAMisplacedValueWithItsReason()

	/**
	 * A fill whose secret is gone is refused with 404 and leaves the request
	 * pending.
	 *
	 * @return void
	 */
	public function testFillOfAVanishedSecretIsNotFound(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['key']));
		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->expects($this->never())->method('update');
		$this->secretMapper->method('findById')->willThrowException(new DoesNotExistException('gone'));

		try {
			$this->makeFillService()->fill(token: 'tok-good', encryptedFields: ['key' => 'C']);
			$this->fail('A fill of a vanished secret must be refused');
		} catch (InvalidArgumentException $exception) {
			$this->assertSame(['The secret this request writes to no longer exists', 404], [$exception->getMessage(), $exception->getCode()]);
		}
	}//end testFillOfAVanishedSecretIsNotFound()

	/**
	 * A request that asked for no field is fulfilled by an empty fill
	 * without the target secret being read or written.
	 *
	 * @return void
	 */
	public function testAnEmptyFillOfARequestForNoFieldsTouchesNoSecret(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode([]));
		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->expects($this->once())->method('update')->willReturnArgument(0);
		$this->secretMapper->expects($this->never())->method('findById');
		$this->secretMapper->expects($this->never())->method('update');

		$result = $this->makeFillService()->fill(token: 'tok-good', encryptedFields: [], plainFields: []);

		$this->assertSame(SecretRequest::STATUS_FULFILLED, $result->getStatus());
	}//end testAnEmptyFillOfARequestForNoFieldsTouchesNoSecret()

	/**
	 * Every field a Secret supports is requestable, each in its own bucket.
	 *
	 * `key` is ciphertext, `url` is plaintext metadata the owner searches on,
	 * and any other requested name is a member of the single encrypted
	 * additionalFields blob. Encrypting `url` would put ciphertext in a
	 * searchable column. The blob is held back for the owner's browser to
	 * merge, also when the secret has no extra fields yet.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-requestable-fields
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	public function testFillStoresCiphertextPlaintextAndTheAdditionalBlob(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['key', 'url', 'api-interface-id']));

		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);

		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('requester');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->secretService->expects($this->once())
			->method('update')
			->with(
				'sec-1',
				[
					'key' => 'CIPHER_KEY',
					// Stored as given: plaintext, so it stays searchable.
					'url' => 'https://example.test/api',
				],
				'requester'
			)
			->willReturn($secret);

		$service = $this->makeFillService();

		$result = $service->fill(
			token: 'tok-good',
			encryptedFields: ['key' => 'CIPHER_KEY', 'additionalFields' => 'CIPHER_BLOB'],
			plainFields: ['url' => 'https://example.test/api'],
		);

		$this->assertSame(SecretRequest::STATUS_FULFILLED, $result->getStatus());
		$this->assertNull($secret->getAdditionalFields());
		$this->assertSame(['CIPHER_BLOB'], $secret->pendingAdditionalFieldList());
	}//end testFillStoresCiphertextPlaintextAndTheAdditionalBlob()

	/**
	 * Keepiq#750: when the secret already holds an extra-field blob, a fill
	 * does not overwrite it (the filler cannot read it to merge). The filled
	 * blob is appended to the pending list on the secret and the other
	 * values still go through update().
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-requestable-fields
	 */
	public function testFillKeepsTheOwnersExtraFieldsAndHoldsTheFilledBlobPending(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['key', 'api-interface-id']));
		$entity->setFieldSchemas(json_encode(['api-interface-id' => ['type' => 'string', 'hidden' => true]]));

		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);

		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('requester');
		$secret->setAdditionalFields('OWNERS_OWN_BLOB');
		$secret->setPendingAdditionalFields('["EARLIER_FILL"]');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->secretMapper->expects($this->once())
			->method('update')
			->willReturnCallback(static function (Secret $saved): Secret {
				return $saved;
			});
		$this->secretService->expects($this->once())
			->method('update')
			->with('sec-1', ['key' => 'CIPHER_KEY'], 'requester')
			->willReturn($secret);

		$this->makeFillService()->fill(
			token: 'tok-good',
			encryptedFields: ['key' => 'CIPHER_KEY', 'additionalFields' => 'CIPHER_BLOB'],
		);

		$this->assertSame('OWNERS_OWN_BLOB', $secret->getAdditionalFields());
		$this->assertSame(['EARLIER_FILL', 'CIPHER_BLOB'], $secret->pendingAdditionalFieldList());
		$this->assertSame(['EARLIER_FILL', 'CIPHER_BLOB'], $secret->jsonSerialize()['pendingAdditionalFields']);
		// The request's checked schemas travel with its blob, so the merge never needs the request again.
		$this->assertEquals(
			[(object)[], (object)['api-interface-id' => ['type' => 'string', 'hidden' => true]]],
			$secret->jsonSerialize()['pendingFieldSchemas']
		);
	}//end testFillKeepsTheOwnersExtraFieldsAndHoldsTheFilledBlobPending()

	/**
	 * A plaintext metadata field sent as ciphertext is refused.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-requestable-fields
	 */
	public function testFillRefusesPlaintextMetadataSentAsCiphertext(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['url']));

		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->expects($this->never())->method('update');
		$this->secretService->expects($this->never())->method('update');

		$service = $this->makeFillService();

		$this->expectException(InvalidArgumentException::class);

		// Encrypted, which would land ciphertext in a searchable column.
		$service->fill(token: 'tok-good', encryptedFields: ['url' => 'CIPHER_URL']);
	}//end testFillRefusesPlaintextMetadataSentAsCiphertext()

	/**
	 * An additional member is satisfied by the blob arriving, and no more.
	 *
	 * The server never decrypts (ADR-003), so it cannot confirm a named member
	 * is inside. The spec states that limitation rather than implying a
	 * guarantee; this pins the behaviour so nobody later "fixes" it by
	 * inspecting the blob.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-requestable-fields
	 */
	public function testAdditionalMembersAreSatisfiedByTheBlobAlone(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['api-key', 'api-interface-id']));

		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);

		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('requester');
		$this->secretMapper->method('findById')->willReturn($secret);
		$this->secretService->method('update')->willReturn($secret);

		$service = $this->makeFillService();

		// Two members requested, one blob submitted — accepted.
		$result = $service->fill(
			token: 'tok-good',
			encryptedFields: ['additionalFields' => 'CIPHER_BLOB'],
		);

		$this->assertSame(SecretRequest::STATUS_FULFILLED, $result->getStatus());
	}//end testAdditionalMembersAreSatisfiedByTheBlobAlone()

	/**
	 * Build the placeholder cleaner the service delegates removal to.
	 *
	 * A REAL cleaner over the same mocks, not a stub: the placeholder decisions these
	 * tests assert on (empty vs filled, which vault's delete path) live in it now, and
	 * stubbing it would let those assertions pass without exercising anything.
	 *
	 * Its logger is its own mock rather than the caller's, so a test that sets
	 * expectations on the service's logger is not disturbed by the cleaner's
	 * fail-soft logging.
	 *
	 * @return SecretPlaceholderCleaner
	 */
	private function makeCleaner(): SecretPlaceholderCleaner {
		return new SecretPlaceholderCleaner(
			secretMapper: $this->secretMapper,
			logger: $this->createMock(LoggerInterface::class),
			container: $this->container,
		);
	}//end makeCleaner()

	/**
	 * Build a service wired for the fill tests.
	 *
	 * @param ViewOnlyCopyGuard|null $viewOnlyCopies The view-only guard; a stub that lets every fill through when null
	 *
	 * @return SecretRequestService
	 */
	private function makeFillService(?ViewOnlyCopyGuard $viewOnlyCopies = null): SecretRequestService {
		return new SecretRequestService(
			mapper: $this->mapper,
			policy: new SecretRequestPolicy(
				mapper: $this->mapper,
				suiteMapper: $this->activeSuites(),
				typeMapper: $this->namedTypes()
			),
			outbox: new SecretRequestOutbox(),
			logger: $this->createMock(LoggerInterface::class),
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $viewOnlyCopies ?? $this->createStub(ViewOnlyCopyGuard::class),
		);
	}//end makeFillService()

	/**
	 * Fills of a view-only copy that carry an extra-field blob: with a key,
	 * and the blob alone.
	 *
	 * @return array<string,array{string[],array<string,string>}>
	 */
	public static function viewOnlyFills(): array {
		return [
			'a key and extra fields' => [['key', 'api-interface-id'], ['key' => 'CIPHER_KEY', 'additionalFields' => 'CIPHER_BLOB']],
			'extra fields only' => [['api-interface-id'], ['additionalFields' => 'CIPHER_BLOB']],
		];
	}//end viewOnlyFills()

	/**
	 * A fill onto a copy its holder may only view is refused before the
	 * filled extra-field blob is held back, so nothing is stored and the
	 * request stays pending (keepiq#1287).
	 *
	 * @param string[] $requested The requested fields
	 * @param array<string,string> $filled The filled ciphertext
	 *
	 * @return void
	 */
	#[DataProvider('viewOnlyFills')]
	public function testAFillOntoAViewOnlyCopyIsRefusedWithNothingStored(array $requested, array $filled): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode($requested));
		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->expects($this->never())->method('update');

		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('requester');
		$secret->setAdditionalFields('OWNERS_OWN_BLOB');
		$this->secretMapper->method('findById')->willReturn($secret);
		$this->secretMapper->expects($this->never())->method('update');
		$this->secretService->expects($this->never())->method('update');

		$guard = $this->createMock(ViewOnlyCopyGuard::class);
		$guard->expects($this->once())->method('assertMayChangeValue')
			->with($secret, array_keys($filled), 'requester')
			->willThrowException(new ViewOnlyCopyException());

		try {
			$this->makeFillService(viewOnlyCopies: $guard)->fill(token: 'tok-good', encryptedFields: $filled);
			$this->fail('A fill onto a view-only copy must be refused');
		} catch (ViewOnlyCopyException) {
			// Expected.
		}

		$this->assertSame([], $secret->pendingAdditionalFieldList());
		$this->assertSame('OWNERS_OWN_BLOB', $secret->getAdditionalFields());
		$this->assertSame(SecretRequest::STATUS_PENDING, $entity->getStatus());
	}//end testAFillOntoAViewOnlyCopyIsRefusedWithNothingStored()

	/**
	 * A failed write leaves the request pending, not fulfilled and empty.
	 *
	 * Ordering is the guarantee: values are persisted before the status flip,
	 * so a throw from the write path cannot leave a request reporting success
	 * with nothing stored — which is precisely the state the old code produced
	 * on every single fill.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-fill-in-via-link
	 */
	public function testFillLeavesTheRequestPendingWhenTheWriteFails(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['key']));

		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->expects($this->never())->method('update');

		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('requester');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->secretService->method('update')
			->willThrowException(new InvalidArgumentException(message: 'vault is write-locked'));

		$service = new SecretRequestService(
			mapper: $this->mapper,
			policy: new SecretRequestPolicy(
				mapper: $this->mapper,
				suiteMapper: $this->activeSuites(),
				typeMapper: $this->namedTypes()
			),
			outbox: new SecretRequestOutbox(),
			logger: $this->createMock(LoggerInterface::class),
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		try {
			$service->fill(token: 'tok-good', encryptedFields: ['key' => 'CIPHER']);
			$this->fail('Expected the write failure to propagate');
		} catch (InvalidArgumentException) {
			// The request must still be usable.
			$this->assertSame(SecretRequest::STATUS_PENDING, $entity->getStatus());
			$this->assertNull($entity->getFulfilledAt());
		}
	}//end testFillLeavesTheRequestPendingWhenTheWriteFails()

	/**
	 * An owner's save that lands between the fill's read and its write
	 * refuses the write, and the fill writes once more on the row as it is
	 * now.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function testFillWritesAgainOverASaveThatLandsDuringIt(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['key']));
		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);
		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('requester');
		$this->secretMapper->method('findById')->willReturn($secret);

		$calls = 0;
		$this->secretService->expects($this->exactly(2))->method('update')
			->with('sec-1', ['key' => 'CIPHER'], 'requester')
			->willReturnCallback(
				static function () use (&$calls, $secret): Secret {
					$calls++;
					if ($calls === 1) {
						throw new StaleWriteException(current: $secret);
					}

					return $secret;
				}
			);

		$result = $this->makeFillService()->fill(token: 'tok-good', encryptedFields: ['key' => 'CIPHER']);

		$this->assertSame(SecretRequest::STATUS_FULFILLED, $result->getStatus());
	}//end testFillWritesAgainOverASaveThatLandsDuringIt()

	/**
	 * Keepiq#750 with a save during the fill: the filled blob is held back
	 * before the first write, so the second write, on the row as it is now,
	 * carries only the other values and cannot overwrite the extra fields the
	 * owner saved meanwhile.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-requestable-fields
	 */
	public function testFillHoldsTheBlobBackWhenTheOwnerSavedExtraFieldsDuringIt(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['key', 'api-interface-id']));
		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);
		$read = new Secret();
		$read->setId('sec-1');
		$read->setOwnerType('user');
		$read->setOwnerId('requester');
		$current = clone $read;
		$current->setAdditionalFields('SAVED_MEANWHILE');
		$this->secretMapper->method('findById')->willReturn($read);
		$this->secretMapper->expects($this->once())->method('update')->with($this->identicalTo($read))->willReturnArgument(0);

		$writes = [];
		$this->secretService->expects($this->exactly(2))->method('update')->willReturnCallback(
			static function (string $id, array $data) use (&$writes, $current): Secret {
				$writes[] = $data;
				if (count($writes) === 1) {
					throw new StaleWriteException(current: $current);
				}

				return $current;
			}
		);

		$this->makeFillService()->fill(
			token: 'tok-good',
			encryptedFields: ['key' => 'CIPHER_KEY', 'additionalFields' => 'CIPHER_BLOB'],
		);

		$this->assertSame([['key' => 'CIPHER_KEY'], ['key' => 'CIPHER_KEY']], $writes);
		$this->assertSame('SAVED_MEANWHILE', $current->getAdditionalFields());
		$this->assertSame(['CIPHER_BLOB'], $read->pendingAdditionalFieldList());
	}//end testFillHoldsTheBlobBackWhenTheOwnerSavedExtraFieldsDuringIt()

	/**
	 * A fill of only an extra-field blob, on a secret with no extra fields
	 * yet, is held back as well and makes no update: written as is, the blob
	 * would keep whatever `@schema` the filler sealed into it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-requestable-fields
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	public function testAFillOfOnlyExtraFieldsIsHeldBackWithoutAnUpdate(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['api-interface-id']));
		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);
		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('requester');
		$this->secretMapper->method('findById')->willReturn($secret);
		$this->secretMapper->expects($this->once())->method('update')->with($this->identicalTo($secret))->willReturnArgument(0);
		$this->secretService->expects($this->never())->method('update');

		$result = $this->makeFillService()->fill(token: 'tok-good', encryptedFields: ['additionalFields' => 'CIPHER_BLOB']);

		$this->assertNull($secret->getAdditionalFields());
		$this->assertSame(['CIPHER_BLOB'], $secret->pendingAdditionalFieldList());
		$this->assertSame(SecretRequest::STATUS_FULFILLED, $result->getStatus());
	}//end testAFillOfOnlyExtraFieldsIsHeldBackWithoutAnUpdate()

	/**
	 * A row that moves again during the second write refuses the fill with
	 * 409 and leaves the request pending, so the filler can submit again.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-fill-in-via-link
	 */
	public function testFillLeavesTheRequestPendingWhenTheSecretMovesTwice(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['key']));
		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->expects($this->never())->method('update');
		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('requester');
		$this->secretMapper->method('findById')->willReturn($secret);
		$this->secretService->expects($this->exactly(2))->method('update')
			->willThrowException(new StaleWriteException(current: $secret));

		try {
			$this->makeFillService()->fill(token: 'tok-good', encryptedFields: ['key' => 'CIPHER']);
			$this->fail('A secret that moved twice must refuse the fill');
		} catch (InvalidArgumentException $e) {
			$this->assertSame(409, $e->getCode());
			$this->assertSame(SecretRequest::STATUS_PENDING, $entity->getStatus());
		}
	}//end testFillLeavesTheRequestPendingWhenTheSecretMovesTwice()

	/**
	 * On an application-owned secret the application's update makes the
	 * second attempt itself: its refusal is called once, not retried on top,
	 * and refuses the fill with 409 like the user's, leaving the request pending.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-fill-in-via-link
	 */
	public function testAnApplicationFillThatMovesTwiceIsRefusedOnceAndStaysPending(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['key']));
		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->expects($this->never())->method('update');
		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('application');
		$secret->setOwnerId('app-1');
		$this->secretMapper->method('findById')->willReturn($secret);
		$this->secretService->expects($this->once())->method('updateByApplication')
			->with('sec-1', ['key' => 'CIPHER'], 'app-1')
			->willThrowException(new StaleWriteException(current: $secret));
		$this->secretService->expects($this->never())->method('update');

		try {
			$this->makeFillService()->fill(token: 'tok-good', encryptedFields: ['key' => 'CIPHER']);
			$this->fail('A secret that moved twice must refuse the fill');
		} catch (InvalidArgumentException $e) {
			$this->assertSame(409, $e->getCode());
			$this->assertSame(SecretRequest::STATUS_PENDING, $entity->getStatus());
		}
	}//end testAnApplicationFillThatMovesTwiceIsRefusedOnceAndStaysPending()

	/**
	 * fill rejects payloads that omit a required field.
	 *
	 * @return void
	 */
	public function testFillRejectsMissingField(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['key', 'login']));
		$this->mapper->method('findByToken')->willReturn($entity);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Missing required field: login');

		$this->service->fill(token: 'tok-good', encryptedFields: ['key' => 'X']);
	}//end testFillRejectsMissingField()

	/**
	 * fill rejects empty values for required fields.
	 *
	 * @return void
	 */
	public function testFillRejectsEmptyValue(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['key']));
		$this->mapper->method('findByToken')->willReturn($entity);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Empty value for field: key');

		$this->service->fill(token: 'tok-good', encryptedFields: ['key' => '']);
	}//end testFillRejectsEmptyValue()

	/**
	 * lockByEncryptionSuiteId delegates to the mapper.
	 *
	 * @return void
	 */
	public function testLockByEncryptionSuiteIdDelegates(): void {
		$this->mapper->expects($this->once())
			->method('lockByEncryptionSuiteId')
			->with('suite-old')
			->willReturn(4);

		$this->assertSame(4, $this->suiteLockService->lockByEncryptionSuiteId(encryptionSuiteId: 'suite-old'));
	}//end testLockByEncryptionSuiteIdDelegates()

	/**
	 * unlockAndUpdateSuite delegates to the mapper.
	 *
	 * @return void
	 */
	public function testUnlockAndUpdateSuiteDelegates(): void {
		$this->mapper->expects($this->once())
			->method('unlockAndUpdateSuite')
			->with('suite-old', 'suite-new')
			->willReturn(2);

		$this->assertSame(
			2,
			$this->suiteLockService->unlockAndUpdateSuite(
				oldEncryptionSuiteId: 'suite-old',
				newEncryptionSuiteId: 'suite-new',
			)
		);
	}//end testUnlockAndUpdateSuiteDelegates()

	/**
	 * unlockAndUpdateSuite rejects identical suite IDs.
	 *
	 * @return void
	 */
	public function testUnlockAndUpdateSuiteRejectsSameSuite(): void {
		$this->expectException(RuntimeException::class);

		$this->suiteLockService->unlockAndUpdateSuite(
			oldEncryptionSuiteId: 'suite-x',
			newEncryptionSuiteId: 'suite-x',
		);
	}//end testUnlockAndUpdateSuiteRejectsSameSuite()

	/**
	 * The suite-lock operations refuse a blank suite id without touching the mapper.
	 *
	 * @return void
	 */
	public function testSuiteLockOperationsRejectABlankSuiteId(): void {
		$this->mapper->expects($this->never())->method('lockByEncryptionSuiteId');
		$this->mapper->expects($this->never())->method('unlockByEncryptionSuiteId');
		$this->mapper->expects($this->never())->method('unlockAndUpdateSuite');
		$calls = [
			'encryptionSuiteId is required' => fn () => $this->suiteLockService->lockByEncryptionSuiteId(encryptionSuiteId: ''),
			'A suite ID is required' => fn () => $this->suiteLockService->unlockInPlace(encryptionSuiteId: ''),
			'Both suite IDs are required' => fn () => $this->suiteLockService->unlockAndUpdateSuite(
				oldEncryptionSuiteId: 'suite-old',
				newEncryptionSuiteId: '',
			),
		];

		foreach ($calls as $message => $call) {
			try {
				$call();
				$this->fail('A blank suite id must be refused: ' . $message);
			} catch (\InvalidArgumentException $exception) {
				$this->assertSame($message, $exception->getMessage());
			}
		}
	}//end testSuiteLockOperationsRejectABlankSuiteId()

	/**
	 * listBySecret returns all requests when the caller owns the secret.
	 *
	 * @return void
	 */
	public function testListBySecretReturnsRequestsForOwner(): void {
		$secretMapper = $this->createMock(originalClassName: SecretMapper::class);
		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('owner');

		$secretMapper->method('findById')->with('sec-1')->willReturn($secret);

		$requests = [$this->buildPending()];
		$this->mapper->expects(matcher: $this->once())
			->method('findBySecretId')
			->with('sec-1')
			->willReturn($requests);

		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$service = new SecretRequestService(
			mapper: $this->mapper,
			policy: new SecretRequestPolicy(mapper: $this->mapper, secretMapper: $secretMapper, suiteMapper: $this->activeSuites()),
			outbox: new SecretRequestOutbox(),
			logger: $logger,
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$result = $service->listBySecret(secretId: 'sec-1', userId: 'owner');
		$this->assertSame(expected: $requests, actual: $result);
	}//end testListBySecretReturnsRequestsForOwner()

	/**
	 * listBySecret rejects callers who do not own the secret.
	 *
	 * @return void
	 */
	public function testListBySecretRejectsNonOwner(): void {
		$secretMapper = $this->createMock(originalClassName: SecretMapper::class);
		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('owner');
		$secretMapper->method('findById')->willReturn($secret);

		$this->mapper->expects(matcher: $this->never())->method('findBySecretId');

		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$service = new SecretRequestService(
			mapper: $this->mapper,
			policy: new SecretRequestPolicy(mapper: $this->mapper, secretMapper: $secretMapper, suiteMapper: $this->activeSuites()),
			outbox: new SecretRequestOutbox(),
			logger: $logger,
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$this->expectException(InvalidArgumentException::class);
		$service->listBySecret(secretId: 'sec-1', userId: 'someone-else');
	}//end testListBySecretRejectsNonOwner()

	/**
	 * listBySecret throws when the Secret does not exist.
	 *
	 * @return void
	 */
	public function testListBySecretRejectsUnknownSecret(): void {
		$secretMapper = $this->createMock(originalClassName: SecretMapper::class);
		$secretMapper->method('findById')->willThrowException(new DoesNotExistException(msg: 'gone'));

		$this->mapper->expects(matcher: $this->never())->method('findBySecretId');

		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$service = new SecretRequestService(
			mapper: $this->mapper,
			policy: new SecretRequestPolicy(mapper: $this->mapper, secretMapper: $secretMapper, suiteMapper: $this->activeSuites()),
			outbox: new SecretRequestOutbox(),
			logger: $logger,
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$this->expectException(InvalidArgumentException::class);
		$service->listBySecret(secretId: 'sec-missing', userId: 'owner');
	}//end testListBySecretRejectsUnknownSecret()

	/**
	 * listBySecret fails closed when the SecretMapper bind is missing.
	 *
	 * @return void
	 */
	public function testListBySecretFailsClosedWithoutSecretMapper(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->service->listBySecret(secretId: 'sec-1', userId: 'owner');
	}//end testListBySecretFailsClosedWithoutSecretMapper()

	/**
	 * Build a baseline pending request for getByToken/fill assertions.
	 *
	 * @return SecretRequest
	 */
	private function buildPending(): SecretRequest {
		$entity = new SecretRequest();
		$entity->setId('req-1');
		$entity->setSecretId('sec-1');
		$entity->setEncryptionSuiteId('suite-1');
		$entity->setToken('tok-good');
		$entity->setRequestedFields('["key"]');
		$entity->setStatus(SecretRequest::STATUS_PENDING);
		$entity->setCreatedBy('requester');
		$entity->setCreatedAt(new DateTime());

		return $entity;
	}//end buildPending()

	/**
	 * The write lock covers ALL THREE creation paths, not only create().
	 *
	 * The review on #219 read createForApplication() and createReRequest() as
	 * unguarded, since neither calls assertNotWriteLocked itself. They inherit
	 * it by delegating to create() — but "inherits it today" is exactly the
	 * kind of claim that a later refactor breaks silently, and inconsistent
	 * enforcement of a lock is close to no lock. So it is pinned here rather
	 * than argued.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-migration-covers-every-suite-bound-store
	 */
	public function testCreateForApplicationIsRefusedWhileWriteLocked(): void {
		$mapper = $this->createMock(SecretRequestMapper::class);
		$suiteMapper = $this->createMock(EncryptionSuiteMapper::class);

		$writeLock = $this->createMock(WriteLockService::class);
		$writeLock->expects($this->once())
			->method('assertNotWriteLocked')
			->willThrowException(new ForbiddenException(message: 'migration in progress'));

		// The refusal must land BEFORE anything is written.
		$mapper->expects($this->never())->method('insert');

		$service = new SecretRequestService(
			mapper: $mapper,
			policy: new SecretRequestPolicy(mapper: $mapper, suiteMapper: $suiteMapper),
			outbox: new SecretRequestOutbox(),
			logger: $this->createMock(LoggerInterface::class),
			writeLockService: $writeLock,
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$this->expectException(ForbiddenException::class);

		$service->createForApplication(
			secretId: 'sec-1',
			applicationId: 'app-1',
			requestedFields: new RequestedFields(names: ['key']),
			expiresAt: null,
			userId: 'requester',
		);
	}//end testCreateForApplicationIsRefusedWhileWriteLocked()

	/**
	 * The same for a re-request, which is the path a user hits mid-migration.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-migration-covers-every-suite-bound-store
	 */
	public function testCreateReRequestIsRefusedWhileWriteLocked(): void {
		$mapper = $this->createMock(SecretRequestMapper::class);
		$suiteMapper = $this->createMock(EncryptionSuiteMapper::class);

		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('requester');
		$secret->setEncryptionSuiteId('suite-1');

		$writeLock = $this->createMock(WriteLockService::class);
		$writeLock->expects($this->once())
			->method('assertNotWriteLocked')
			->willThrowException(new ForbiddenException(message: 'migration in progress'));

		$mapper->expects($this->never())->method('insert');

		$policy = $this->createMock(SecretRequestPolicy::class);
		$policy->method('requireReRequestableSecret')->willReturn($secret);

		$service = new SecretRequestService(
			mapper: $mapper,
			policy: $policy,
			outbox: new SecretRequestOutbox(),
			logger: $this->createMock(LoggerInterface::class),
			writeLockService: $writeLock,
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$this->expectException(ForbiddenException::class);

		$service->createReRequest(
			secretId: 'sec-1',
			requestedFields: new RequestedFields(names: ['key']),
			expiresAt: null,
			userId: 'requester',
		);
	}//end testCreateReRequestIsRefusedWhileWriteLocked()

	/**
	 * createForApplication resolves the application's active suite and persists the row.
	 *
	 * @return void
	 */
	public function testCreateForApplicationResolvesSuite(): void {
		$mapper = $this->createMock(SecretRequestMapper::class);
		$suiteMapper = $this->createMock(EncryptionSuiteMapper::class);
		$logger = $this->createMock(LoggerInterface::class);

		$suite = new EncryptionSuite();
		$suite->setId('app-suite-1');
		$suite->setOwnerType('application');
		$suite->setOwnerId('app-1');

		$suiteMapper->expects($this->once())
			->method('findActiveByOwner')
			->with('application', 'app-1')
			->willReturn($suite);

		$captured = null;
		$mapper->expects($this->once())
			->method('insert')
			->willReturnCallback(
				static function (SecretRequest $entity) use (&$captured) {
					$captured = $entity;
					return $entity;
				}
			);

		$service = new SecretRequestService(
			mapper: $mapper,
			policy: new SecretRequestPolicy(mapper: $mapper, suiteMapper: $suiteMapper),
			outbox: new SecretRequestOutbox(),
			logger: $logger,
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$result = $service->createForApplication(
			secretId: 'sec-1',
			applicationId: 'app-1',
			requestedFields: new RequestedFields(names: ['key']),
			expiresAt: null,
			userId: 'requester',
		);

		$this->assertSame($captured, $result);
		$this->assertSame('app-suite-1', $result->getEncryptionSuiteId());
		$this->assertSame('sec-1', $result->getSecretId());
		$this->assertFalse($result->getIsReRequest());
	}//end testCreateForApplicationResolvesSuite()

	/**
	 * createForApplication throws when the application has no active suite.
	 *
	 * @return void
	 */
	public function testCreateForApplicationRejectsMissingSuite(): void {
		$mapper = $this->createMock(SecretRequestMapper::class);
		$suiteMapper = $this->createMock(EncryptionSuiteMapper::class);
		$logger = $this->createMock(LoggerInterface::class);

		$suiteMapper->expects($this->once())
			->method('findActiveByOwner')
			->willThrowException(new DoesNotExistException('no suite'));

		$mapper->expects($this->never())->method('insert');

		$service = new SecretRequestService(
			mapper: $mapper,
			policy: new SecretRequestPolicy(mapper: $mapper, suiteMapper: $suiteMapper),
			outbox: new SecretRequestOutbox(),
			logger: $logger,
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('No active EncryptionSuite for application app-1');

		$service->createForApplication(
			secretId: 'sec-1',
			applicationId: 'app-1',
			requestedFields: new RequestedFields(names: ['key']),
			expiresAt: null,
			userId: 'requester',
		);
	}//end testCreateForApplicationRejectsMissingSuite()

	/**
	 * createReRequest reuses the secret's suite + flags isReRequest.
	 *
	 * @return void
	 */
	public function testCreateReRequestReusesSecretSuite(): void {
		$mapper = $this->createMock(SecretRequestMapper::class);
		$secretMapper = $this->createMock(SecretMapper::class);
		$logger = $this->createMock(LoggerInterface::class);

		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');
		$secret->setEncryptionSuiteId('user-suite-1');

		$secretMapper->expects($this->once())
			->method('findById')
			->with('sec-1')
			->willReturn($secret);

		// No pending request exists → continue.
		$mapper->expects($this->once())
			->method('findPendingBySecretId')
			->with('sec-1')
			->willThrowException(new DoesNotExistException('none'));

		$captured = null;
		$mapper->expects($this->once())
			->method('insert')
			->willReturnCallback(
				static function (SecretRequest $entity) use (&$captured) {
					$captured = $entity;
					return $entity;
				}
			);

		$service = new SecretRequestService(
			mapper: $mapper,
			policy: new SecretRequestPolicy(mapper: $mapper, secretMapper: $secretMapper, suiteMapper: $this->activeSuites()),
			outbox: new SecretRequestOutbox(),
			logger: $logger,
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$result = $service->createReRequest(
			secretId: 'sec-1',
			requestedFields: new RequestedFields(names: ['key']),
			expiresAt: null,
			userId: 'alice',
		);

		$this->assertSame($captured, $result);
		$this->assertSame('user-suite-1', $result->getEncryptionSuiteId());
		$this->assertTrue($result->getIsReRequest());
	}//end testCreateReRequestReusesSecretSuite()

	/**
	 * createReRequest rejects a non-owner caller.
	 *
	 * @return void
	 */
	public function testCreateReRequestRejectsNonOwner(): void {
		$mapper = $this->createMock(SecretRequestMapper::class);
		$secretMapper = $this->createMock(SecretMapper::class);
		$logger = $this->createMock(LoggerInterface::class);

		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerId('bob');

		$secretMapper->expects($this->once())
			->method('findById')
			->willReturn($secret);

		$mapper->expects($this->never())->method('insert');

		$service = new SecretRequestService(
			mapper: $mapper,
			policy: new SecretRequestPolicy(mapper: $mapper, secretMapper: $secretMapper, suiteMapper: $this->activeSuites()),
			outbox: new SecretRequestOutbox(),
			logger: $logger,
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Only the secret owner may create a re-request');

		$service->createReRequest(
			secretId: 'sec-1',
			requestedFields: new RequestedFields(names: ['key']),
			expiresAt: null,
			userId: 'alice',
		);
	}//end testCreateReRequestRejectsNonOwner()

	/**
	 * createReRequest rejects when a pending request is already open.
	 *
	 * @return void
	 */
	public function testCreateReRequestRejectsExistingPending(): void {
		$mapper = $this->createMock(SecretRequestMapper::class);
		$secretMapper = $this->createMock(SecretMapper::class);
		$logger = $this->createMock(LoggerInterface::class);

		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerId('alice');
		$secret->setEncryptionSuiteId('user-suite-1');

		$secretMapper->expects($this->once())
			->method('findById')
			->willReturn($secret);

		$pending = new SecretRequest();
		$pending->setId('req-existing');
		$mapper->expects($this->once())
			->method('findPendingBySecretId')
			->willReturn($pending);

		$mapper->expects($this->never())->method('insert');

		$service = new SecretRequestService(
			mapper: $mapper,
			policy: new SecretRequestPolicy(mapper: $mapper, secretMapper: $secretMapper, suiteMapper: $this->activeSuites()),
			outbox: new SecretRequestOutbox(),
			logger: $logger,
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('A pending request already exists for this secret');

		$service->createReRequest(
			secretId: 'sec-1',
			requestedFields: new RequestedFields(names: ['key']),
			expiresAt: null,
			userId: 'alice',
		);
	}//end testCreateReRequestRejectsExistingPending()
	/**
	 * A FRESH request creates its own unfilled Secret and links to it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
	 */
	public function testFreshRequestCreatesItsOwnPlaceholder(): void {
		$shell = new Secret();
		$shell->setId('sec-placeholder');
		$shell->setEncryptionSuiteId('suite-9');
		$shell->setOwnerType('user');
		$shell->setOwnerId('alice');

		// The placeholder must be created keyless, and ONLY with the explicit
		// opt-in — the whole point is that the requester supplies no value.
		$this->secretService->expects($this->once())
			->method('create')
			->with(
				$this->callback(
					static fn (array $data): bool => $data['key'] === ''
						&& $data['name'] === 'Supplier API key'
				),
				'alice',
				true
			)
			->willReturn($shell);

		$captured = null;
		$this->mapper->expects($this->once())
			->method('insert')
			->willReturnCallback(
				static function (SecretRequest $entity) use (&$captured) {
					$captured = $entity;
					return $entity;
				}
			);

		$request = $this->service->createForUserVault(
			userId: 'alice',
			requestedFields: new RequestedFields(names: ['key', 'url']),
			placeholder: ['name' => 'Supplier API key'],
		);

		$this->assertSame('sec-placeholder', $captured->getSecretId());
		// Read off the created Secret, never from a caller parameter.
		$this->assertSame('suite-9', $captured->getEncryptionSuiteId());
		$this->assertFalse($captured->getIsReRequest());
		$this->assertSame(SecretRequest::STATUS_PENDING, $captured->getStatus());
		$this->assertNotSame('', (string)$request->getToken());
	}//end testFreshRequestCreatesItsOwnPlaceholder()

	/**
	 * A FRESH request files its placeholder as the type the requester picked.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
	 */
	public function testFreshRequestFilesThePlaceholderAsTheChosenType(): void {
		$shell = new Secret();
		$shell->setId('sec-placeholder');
		$shell->setEncryptionSuiteId('suite-9');

		$this->secretService->expects($this->once())
			->method('create')
			->with(
				$this->callback(
					static fn (array $data): bool => $data['typeId'] === 'type-certificate'
				),
				'alice',
				true
			)
			->willReturn($shell);
		$this->mapper->method('insert')->willReturnArgument(0);

		$this->service->createForUserVault(
			userId: 'alice',
			requestedFields: new RequestedFields(names: ['key']),
			placeholder: ['name' => 'Supplier TLS certificate', 'typeId' => 'type-certificate'],
		);
	}//end testFreshRequestFilesThePlaceholderAsTheChosenType()

	/**
	 * Without a type the placeholder keeps SecretService's default.
	 *
	 * Null is passed on rather than replaced here, so the default lives in one
	 * place: SecretTypeService::resolveTypeForSecret().
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
	 */
	public function testFreshRequestWithoutATypeLeavesTheDefault(): void {
		$shell = new Secret();
		$shell->setId('sec-placeholder');
		$shell->setEncryptionSuiteId('suite-9');

		$this->secretService->expects($this->once())
			->method('create')
			->with(
				$this->callback(
					static fn (array $data): bool => array_key_exists('typeId', $data) === true
						&& $data['typeId'] === null
				),
				'alice',
				true
			)
			->willReturn($shell);
		$this->mapper->method('insert')->willReturnArgument(0);

		$this->service->createForUserVault(userId: 'alice', requestedFields: new RequestedFields(names: ['key']), placeholder: ['name' => 'Anything']);
	}//end testFreshRequestWithoutATypeLeavesTheDefault()

	/**
	 * A fresh request asked as an identity is refused before any placeholder exists.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-item-types-that-cannot-be-requested
	 */
	public function testFreshRequestRefusesANotRequestableTypeWithoutAPlaceholder(): void {
		$this->secretService->expects($this->never())->method('create');
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionCode(403);

		$this->service->createForUserVault(
			userId: 'alice',
			requestedFields: new RequestedFields(names: ['key']),
			placeholder: ['name' => 'Your passport', 'typeId' => 'type-identity'],
		);
	}//end testFreshRequestRefusesANotRequestableTypeWithoutAPlaceholder()

	/**
	 * A fill-in or re-request on an existing payment card is refused.
	 *
	 * Both end in create(), which is where the rule sits.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-item-types-that-cannot-be-requested
	 */
	public function testRequestOnACardSecretIsRefused(): void {
		$card = new Secret();
		$card->setId('sec-card');
		$card->setTypeId('type-card');
		$this->secretMapper->method('findById')->willReturn($card);
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionCode(403);

		$this->service->create(
			secretId: 'sec-card',
			encryptionSuiteId: 'suite-1',
			requestedFields: new RequestedFields(names: ['key']),
			isReRequest: false,
			expiresAt: null,
			userId: 'alice',
		);
	}//end testRequestOnACardSecretIsRefused()

	/**
	 * A request whose Secret was changed to a type that cannot be requested
	 * after it was made is refused when its link is opened.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-item-types-that-cannot-be-requested
	 */
	public function testALinkIsRefusedOnceItsSecretBecameACard(): void {
		$this->mapper->method('findByToken')->willReturn($this->buildPending());
		$this->secretMapper->method('findById')->willReturn($this->cardSecret());

		try {
			$this->service->getByToken(token: 'tok-good');
			$this->fail('A link onto a card must be refused');
		} catch (InvalidArgumentException $e) {
			// As any unavailable link: the recipient cannot tell this case apart.
			$this->assertSame(410, $e->getCode());
			// The anonymous recipient is not told what the Secret became.
			$this->assertSame('Request is no longer available', $e->getMessage());
		}

		$this->assertSame(SecretRequestPolicy::REASON_UNAVAILABLE, $this->service->refusalReason(token: 'tok-good'));
	}//end testALinkIsRefusedOnceItsSecretBecameACard()

	/**
	 * The member holding the field schemas is not a field, so it cannot be requested.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-custom-fields-carry-a-schema
	 */
	public function testTheSchemaMemberCannotBeRequested(): void {
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('@schema holds the field schemas and cannot be requested');

		$this->service->create(
			secretId: 'sec-1',
			encryptionSuiteId: 'suite-1',
			requestedFields: new RequestedFields(names: ['key', '@schema']),
			isReRequest: false,
			expiresAt: null,
			userId: 'alice',
		);
	}//end testTheSchemaMemberCannotBeRequested()

	/**
	 * Another user's Secret is refused before its type is looked at, so the
	 * answer does not tell whether it is a card.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-item-types-that-cannot-be-requested
	 */
	public function testAnotherUsersCardIsRefusedWithoutNamingItsType(): void {
		$this->secretMapper->method('findById')->willReturn($this->cardSecret());
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Not authorized for this secret');
		$this->expectExceptionCode(403);

		$this->service->create(
			secretId: 'sec-1',
			encryptionSuiteId: 'suite-1',
			requestedFields: new RequestedFields(names: ['key']),
			isReRequest: false,
			expiresAt: null,
			userId: 'mallory',
		);
	}//end testAnotherUsersCardIsRefusedWithoutNamingItsType()

	/**
	 * A re-request on the owner's own payment card is refused.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-item-types-that-cannot-be-requested
	 */
	public function testReRequestOnACardSecretIsRefused(): void {
		$this->secretMapper->method('findById')->willReturn($this->cardSecret());
		$this->mapper->method('findPendingBySecretId')->willThrowException(new DoesNotExistException('none'));
		$this->mapper->expects($this->never())->method('insert');
		$service = new SecretRequestService(
			mapper: $this->mapper,
			policy: new SecretRequestPolicy(
				mapper: $this->mapper,
				suiteMapper: $this->activeSuites(),
				secretMapper: $this->secretMapper,
				typeMapper: $this->namedTypes()
			),
			outbox: new SecretRequestOutbox(),
			logger: $this->createMock(LoggerInterface::class),
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionCode(403);

		$service->createReRequest(secretId: 'sec-1', requestedFields: new RequestedFields(names: ['key']), expiresAt: null, userId: 'requester');
	}//end testReRequestOnACardSecretIsRefused()

	/**
	 * A fill whose Secret was changed to a type that cannot be requested
	 * after the request was made is refused, with nothing written and the
	 * request left pending.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-item-types-that-cannot-be-requested
	 */
	public function testAFillIsRefusedOnceItsSecretBecameACard(): void {
		$entity = $this->buildPending();
		$entity->setRequestedFields(json_encode(['key']));
		$this->mapper->method('findByToken')->willReturn($entity);
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->expects($this->never())->method('update');
		$this->secretMapper->method('findById')->willReturn($this->cardSecret());
		$this->secretService->expects($this->never())->method('update');

		try {
			$this->makeFillService()->fill(token: 'tok-good', encryptedFields: ['key' => 'CIPHER']);
			$this->fail('A fill onto a card must be refused');
		} catch (InvalidArgumentException $e) {
			$this->assertSame(410, $e->getCode());
			$this->assertSame('Request is no longer available', $e->getMessage());
			$this->assertSame(SecretRequest::STATUS_PENDING, $entity->getStatus());
		}
	}//end testAFillIsRefusedOnceItsSecretBecameACard()

	/**
	 * A user-owned Secret of the payment card type.
	 *
	 * @return Secret
	 */
	private function cardSecret(): Secret {
		$card = new Secret();
		$card->setId('sec-1');
		$card->setOwnerType('user');
		$card->setOwnerId('requester');
		$card->setTypeId('type-card');
		$card->setEncryptionSuiteId('suite-1');
		return $card;
	}//end cardSecret()

	/**
	 * A failed request creation leaves no orphan placeholder behind.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
	 */
	public function testFreshRequestRollsBackThePlaceholderOnFailure(): void {
		$shell = new Secret();
		$shell->setId('sec-doomed');
		$shell->setEncryptionSuiteId('suite-9');
		$this->secretService->method('create')->willReturn($shell);

		$this->mapper->method('insert')->willThrowException(new RuntimeException('db down'));

		// The shell exists only to receive this request, so it must not survive.
		$this->secretService->expects($this->once())
			->method('delete')
			->with('sec-doomed', 'alice');

		$this->expectException(RuntimeException::class);
		$this->service->createForUserVault(
			userId: 'alice',
			requestedFields: new RequestedFields(names: ['key']),
			placeholder: ['name' => 'doomed'],
		);
	}//end testFreshRequestRollsBackThePlaceholderOnFailure()

	/**
	 * An empty field list is refused before any Secret is created.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
	 */
	public function testFreshRequestRefusesAnEmptyFieldList(): void {
		$this->secretService->expects($this->never())->method('create');

		$this->expectException(InvalidArgumentException::class);
		$this->service->createForUserVault(userId: 'alice', requestedFields: new RequestedFields(names: []));
	}//end testFreshRequestRefusesAnEmptyFieldList()

	/**
	 * Revoking a fresh request deletes the placeholder it created.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function testRevokeDeletesTheUnfilledPlaceholder(): void {
		$entity = $this->makePending('req-1', 'sec-empty');
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);

		$empty = new Secret();
		$empty->setId('sec-empty');
		$empty->setKey('');
		$empty->setOwnerType('user');
		$empty->setOwnerId('alice');
		$this->secretMapper->method('findById')->willReturn($empty);

		$this->secretService->expects($this->once())
			->method('delete')
			->with('sec-empty', 'alice');

		$this->service->decline(requestId: 'req-1', userId: 'alice');
	}//end testRevokeDeletesTheUnfilledPlaceholder()

	/**
	 * Revoking must NEVER delete a Secret that holds a value.
	 *
	 * This is the hazard the emptiness discriminator exists for: a plain request
	 * also carries `isReRequest === false` while targeting a Secret the USER
	 * chose, so keying the delete on that flag would destroy real credentials.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function testRevokeNeverDeletesAFilledSecret(): void {
		$entity = $this->makePending('req-2', 'sec-filled');
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);

		$filled = new Secret();
		$filled->setId('sec-filled');
		$filled->setKey('CIPHERTEXT');
		$filled->setOwnerType('user');
		$filled->setOwnerId('alice');
		$this->secretMapper->method('findById')->willReturn($filled);

		$this->secretService->expects($this->never())->method('delete');

		$this->service->decline(requestId: 'req-2', userId: 'alice');
	}//end testRevokeNeverDeletesAFilledSecret()

	/**
	 * A placeholder in someone else's vault is never touched by this path.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function testRevokeDoesNotReachAcrossAnOwnershipBoundary(): void {
		$entity = $this->makePending('req-3', 'sec-app');
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);

		$appOwned = new Secret();
		$appOwned->setId('sec-app');
		$appOwned->setKey('');
		$appOwned->setOwnerType('application');
		$appOwned->setOwnerId('app-1');
		$this->secretMapper->method('findById')->willReturn($appOwned);

		$this->secretService->expects($this->never())->method('delete');

		$this->service->decline(requestId: 'req-3', userId: 'alice');
	}//end testRevokeDoesNotReachAcrossAnOwnershipBoundary()

	/**
	 * Build a pending request owned by alice.
	 *
	 * @param string $id The request id
	 * @param string $secretId The linked Secret id
	 *
	 * @return SecretRequest
	 */
	private function makePending(string $id, string $secretId): SecretRequest {
		$entity = new SecretRequest();
		$entity->setId($id);
		$entity->setSecretId($secretId);
		$entity->setStatus(SecretRequest::STATUS_PENDING);
		$entity->setCreatedBy('alice');
		$entity->setToken('tok-' . $id);

		return $entity;
	}//end makePending()

	/**
	 * Two fresh requests each get their own Secret.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
	 */
	public function testTwoFreshRequestsDoNotShareAPlaceholder(): void {
		$first = new Secret();
		$first->setId('sec-a');
		$first->setEncryptionSuiteId('suite-9');
		$second = new Secret();
		$second->setId('sec-b');
		$second->setEncryptionSuiteId('suite-9');

		$this->secretService->method('create')->willReturnOnConsecutiveCalls($first, $second);

		$seen = [];
		$this->mapper->method('insert')->willReturnCallback(
			static function (SecretRequest $entity) use (&$seen) {
				$seen[] = $entity->getSecretId();
				return $entity;
			}
		);

		$this->service->createForUserVault(userId: 'alice', requestedFields: new RequestedFields(names: ['key']), placeholder: ['name' => 'one']);
		$this->service->createForUserVault(userId: 'alice', requestedFields: new RequestedFields(names: ['key']), placeholder: ['name' => 'two']);

		$this->assertSame(['sec-a', 'sec-b'], $seen);
		$this->assertCount(2, array_unique($seen));
	}//end testTwoFreshRequestsDoNotShareAPlaceholder()

	/**
	 * Expiring a fresh request deletes its placeholder and records the SYSTEM.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-optional-expiry
	 */
	public function testExpireDeletesThePlaceholderAndAttributesTheSystem(): void {
		$entity = $this->makePending('req-exp', 'sec-empty');
		$entity->setExpiresAt(new DateTime('-1 day'));
		// expire() now transitions conditionally; the DB says it was still pending.
		$this->mapper->method('transitionIfPending')->willReturn(true);
		$this->mapper->method('update')->willReturnArgument(0);

		$empty = new Secret();
		$empty->setId('sec-empty');
		$empty->setKey('');
		$empty->setOwnerType('user');
		$empty->setOwnerId('alice');
		$this->secretMapper->method('findById')->willReturn($empty);

		$this->secretService->expects($this->once())->method('delete')->with('sec-empty', 'alice');

		$updated = $this->service->expire(request: $entity);

		$this->assertNotNull($updated);
		$this->assertSame(SecretRequest::STATUS_EXPIRED, $updated->getStatus());
	}//end testExpireDeletesThePlaceholderAndAttributesTheSystem()

	/**
	 * Expiring a re-request preserves the Secret and its values.
	 *
	 * A request lapsing must never cost the owner a working credential.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-optional-expiry
	 */
	public function testExpireNeverDeletesAFilledSecret(): void {
		$entity = $this->makePending('req-exp2', 'sec-filled');
		$entity->setExpiresAt(new DateTime('-1 day'));
		// expire() now transitions conditionally; the DB says it was still pending.
		$this->mapper->method('transitionIfPending')->willReturn(true);
		$this->mapper->method('update')->willReturnArgument(0);

		$filled = new Secret();
		$filled->setId('sec-filled');
		$filled->setKey('CIPHERTEXT');
		$filled->setOwnerType('user');
		$filled->setOwnerId('alice');
		$this->secretMapper->method('findById')->willReturn($filled);

		$this->secretService->expects($this->never())->method('delete');

		$this->assertSame(
			SecretRequest::STATUS_EXPIRED,
			$this->service->expire(request: $entity)->getStatus()
		);
	}//end testExpireNeverDeletesAFilledSecret()

	/**
	 * Only a PENDING request can lapse.
	 *
	 * Re-terminating a fulfilled or declined request would rewrite history, so the
	 * transition refuses rather than overwrites.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-optional-expiry
	 */
	public function testExpireRefusesANonPendingRequest(): void {
		foreach ([SecretRequest::STATUS_FULFILLED, SecretRequest::STATUS_DECLINED] as $status) {
			$entity = $this->makePending('req-' . $status, 'sec-x');
			$entity->setStatus($status);

			$this->mapper->expects($this->never())->method('update');

			$this->assertNull($this->service->expire(request: $entity), $status);
		}
	}//end testExpireRefusesANonPendingRequest()

	/**
	 * A missing userId is refused before any Secret is created.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
	 */
	public function testFreshRequestRefusesAnEmptyUserId(): void {
		$this->secretService->expects($this->never())->method('create');

		$this->expectException(InvalidArgumentException::class);
		$this->service->createForUserVault(userId: '', requestedFields: new RequestedFields(names: ['key']));
	}//end testFreshRequestRefusesAnEmptyUserId()

	/**
	 * A rollback that itself fails must not mask the original error.
	 *
	 * This path decides whether a failed request leaves an orphan placeholder
	 * behind. If the cleanup throws and that throw escapes, the caller sees a
	 * confusing "could not delete" instead of the real reason the request failed,
	 * and the orphan is still there either way.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
	 */
	public function testAFailingRollbackDoesNotMaskTheOriginalError(): void {
		$shell = new Secret();
		$shell->setId('sec-doomed');
		$shell->setEncryptionSuiteId('suite-9');
		$this->secretService->method('create')->willReturn($shell);
		$this->mapper->method('insert')->willThrowException(new RuntimeException('db down'));
		$this->secretService->method('delete')
			->willThrowException(new RuntimeException('cleanup also failed'));

		try {
			$this->service->createForUserVault(
				userId: 'alice',
				requestedFields: new RequestedFields(names: ['key']),
				placeholder: ['name' => 'doomed'],
			);
			$this->fail('the original failure must surface');
		} catch (RuntimeException $e) {
			$this->assertSame('db down', $e->getMessage(), 'the ORIGINAL error must survive');
		}
	}//end testAFailingRollbackDoesNotMaskTheOriginalError()

	/**
	 * Revoking when the linked Secret is already gone is not an error.
	 *
	 * The request is still revoked; there is simply nothing left to clean up.
	 * Throwing here would turn a successful revoke into a failure the user has to
	 * retry against a Secret that no longer exists.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function testRevokeSurvivesAMissingSecret(): void {
		$entity = $this->makePending('req-gone', 'sec-vanished');
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);
		$this->secretMapper->method('findById')
			->willThrowException(new DoesNotExistException('gone'));

		$this->secretService->expects($this->never())->method('delete');

		$this->assertSame(
			SecretRequest::STATUS_DECLINED,
			$this->service->decline(requestId: 'req-gone', userId: 'alice')->getStatus()
		);
	}//end testRevokeSurvivesAMissingSecret()

	/**
	 * A failing placeholder delete must not fail the revoke.
	 *
	 * An orphan empty Secret is untidy; a revoke the user believes did not work is
	 * worse, because they will try again on a request that is already declined.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function testRevokeSurvivesAFailingPlaceholderDelete(): void {
		$entity = $this->makePending('req-stubborn', 'sec-empty');
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);

		$empty = new Secret();
		$empty->setId('sec-empty');
		$empty->setKey('');
		$empty->setOwnerType('user');
		$empty->setOwnerId('alice');
		$this->secretMapper->method('findById')->willReturn($empty);
		$this->secretService->method('delete')
			->willThrowException(new RuntimeException('locked'));

		$this->assertSame(
			SecretRequest::STATUS_DECLINED,
			$this->service->decline(requestId: 'req-stubborn', userId: 'alice')->getStatus()
		);
	}//end testRevokeSurvivesAFailingPlaceholderDelete()

	/**
	 * Build a keyless but genuinely filled Secret owned by alice.
	 *
	 * @param string $id The secret id
	 *
	 * @return Secret
	 */
	private function keylessSecret(string $id): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setKey('');
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');

		return $secret;
	}//end keylessSecret()

	/**
	 * A Secret holding only a login must survive a revoke.
	 *
	 * `key` is not a mandatory member of `requestedFields`, so a requester can ask
	 * for a login alone. Filling that request writes `login` and leaves `key`
	 * empty, which an emptiness test keyed on `key` alone reads as "never filled".
	 * The delete is hard and takes the version history with it, so getting this
	 * wrong destroys the very credential the request existed to collect.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function testRevokeNeverDeletesASecretHoldingOnlyALogin(): void {
		$entity = $this->makePending('req-login', 'sec-login');
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);

		$secret = $this->keylessSecret('sec-login');
		$secret->setLogin('CIPHERTEXT-LOGIN');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->secretService->expects($this->never())->method('delete');

		$this->service->decline(requestId: 'req-login', userId: 'alice');
	}//end testRevokeNeverDeletesASecretHoldingOnlyALogin()

	/**
	 * A Secret holding only additional fields must survive a revoke.
	 *
	 * Custom members are one encrypted blob (ADR-003), so this is the case where a
	 * requester asked for something the schema does not name at all — and where
	 * the deleted ciphertext could hold any number of credentials.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function testRevokeNeverDeletesASecretHoldingOnlyAdditionalFields(): void {
		$entity = $this->makePending('req-extra', 'sec-extra');
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);

		$secret = $this->keylessSecret('sec-extra');
		$secret->setAdditionalFields('CIPHERTEXT-BLOB');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->secretService->expects($this->never())->method('delete');

		$this->service->decline(requestId: 'req-extra', userId: 'alice');
	}//end testRevokeNeverDeletesASecretHoldingOnlyAdditionalFields()

	/**
	 * A Secret holding only a url must survive a revoke.
	 *
	 * `url` is plaintext and requestable (SecretRequestPolicy::PLAINTEXT_FIELDS),
	 * and `createForUserVault()` never sets it, so a real fresh placeholder always
	 * has it null. A url present therefore means somebody put it there.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function testRevokeNeverDeletesASecretHoldingOnlyAUrl(): void {
		$entity = $this->makePending('req-url', 'sec-url');
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);

		$secret = $this->keylessSecret('sec-url');
		$secret->setUrl('https://vault.example.org/login');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->secretService->expects($this->never())->method('delete');

		$this->service->decline(requestId: 'req-url', userId: 'alice');
	}//end testRevokeNeverDeletesASecretHoldingOnlyAUrl()

	/**
	 * A truly empty placeholder is still deleted.
	 *
	 * The counterpart to the three tests above: widening the emptiness test must
	 * not disable the cleanup it guards.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function testRevokeStillDeletesATrulyEmptyPlaceholder(): void {
		$entity = $this->makePending('req-empty', 'sec-empty-2');
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->method('update')->willReturnArgument(0);
		$this->secretMapper->method('findById')->willReturn($this->keylessSecret('sec-empty-2'));

		$this->secretService->expects($this->once())
			->method('delete')
			->with('sec-empty-2', 'alice');

		$this->service->decline(requestId: 'req-empty', userId: 'alice');
	}//end testRevokeStillDeletesATrulyEmptyPlaceholder()

	/**
	 * Expiry never deletes a Secret that holds a value under another field.
	 *
	 * expire() and decline() share deletePlaceholderIfUnfilled(), so today this is
	 * covered by the revoke-side tests. It is pinned separately anyway because the
	 * expiry caller is the dangerous one: ExpireSecretRequestsJob runs unattended,
	 * 500 requests to a batch, with nobody watching the result. If someone later
	 * gives expiry its own emptiness test, this fails rather than the loss being
	 * discovered from a user's missing credential.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-optional-expiry
	 */
	public function testExpireNeverDeletesASecretHoldingOnlyALogin(): void {
		$entity = $this->makePending('req-exp-login', 'sec-exp-login');
		$entity->setExpiresAt(new DateTime('-1 day'));
		// expire() now transitions conditionally; the DB says it was still pending.
		$this->mapper->method('transitionIfPending')->willReturn(true);
		$this->mapper->method('update')->willReturnArgument(0);

		$secret = $this->keylessSecret('sec-exp-login');
		$secret->setLogin('CIPHERTEXT-LOGIN');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->secretService->expects($this->never())->method('delete');

		$this->assertSame(
			SecretRequest::STATUS_EXPIRED,
			$this->service->expire(request: $entity)->getStatus()
		);
	}//end testExpireNeverDeletesASecretHoldingOnlyALogin()

	/**
	 * The user's own listing is untouched by this change.
	 *
	 * Pinned because the cheap alternative was widening `listByUser()`, and the
	 * whole reason it was not widened is that "mine" must keep meaning mine. The
	 * uid is passed through with NO application prefix, which is exactly why a user
	 * listing can never match an application's rows.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-mgmt/spec.md#requirement-outstanding-application-requests-visible-to-administrators
	 * @spec openspec/specs/application-mgmt/spec.md#scenario-a-non-administrator-cannot-list-them
	 * @spec openspec/specs/application-mgmt/spec.md#scenario-the-users-own-listing-is-unchanged
	 */
	public function testListByUserStillQueriesTheRawUid(): void {
		$mine = new SecretRequest();
		$mine->setId('req-mine');
		$mine->setCreatedBy('alice');

		$this->mapper->expects($this->once())
			->method('findByCreatedBy')
			->with('alice')
			->willReturn([$mine]);

		// Exactly the user's own rows, as the mapper returned them.
		$this->assertSame([$mine], $this->service->listByUser('alice'));
	}//end testListByUserStillQueriesTheRawUid()

	/**
	 * The actor string is composed in one place, and a uid can never collide.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-mgmt/spec.md#requirement-outstanding-application-requests-visible-to-administrators
	 */
	public function testTheApplicationActorStringCannotCollideWithAUid(): void {
		$this->assertSame('application:app-1', SecretRequest::actorForApplication('app-1'));
		$this->assertStringStartsWith(
			SecretRequest::ACTOR_APPLICATION_PREFIX,
			SecretRequest::actorForApplication('app-1')
		);
	}//end testTheApplicationActorStringCannotCollideWithAUid()

	/**
	 * Expiry deletes an APPLICATION-owned placeholder too.
	 *
	 * Reported on PR #282. The cleanup was routed through the user-only path, whose
	 * gate is `owner_type === 'user'`, so an application placeholder could never be
	 * reached — and `expire()` compounded it by passing the request's `created_by`
	 * (`application:<id>`, never a user id) as the owner to match against.
	 *
	 * This is precisely what the job exists for: its own docblock says abandoned
	 * application requests "accumulated empty Secrets in application vaults with
	 * nothing to clean them up". Nothing did.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-optional-expiry
	 */
	public function testExpiryDeletesAnApplicationOwnedPlaceholder(): void {
		$entity = $this->makePending('req-app', 'sec-app-empty');
		$entity->setCreatedBy('application:app-1');
		$entity->setExpiresAt(new DateTime('-1 day'));
		$this->mapper->method('update')->willReturnArgument(0);
		$this->mapper->method('transitionIfPending')->willReturn(true);

		$secret = new Secret();
		$secret->setId('sec-app-empty');
		$secret->setKey('');
		$secret->setOwnerType('application');
		$secret->setOwnerId('app-1');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->secretService->expects($this->once())
			->method('deleteByApplication')
			->with('sec-app-empty', 'app-1');
		$this->secretService->expects($this->never())->method('delete');

		$this->service->expire(request: $entity);
	}//end testExpiryDeletesAnApplicationOwnedPlaceholder()

	/**
	 * A user-owned placeholder still goes through the user path.
	 *
	 * The counterpart, so branching on the Secret's owner type cannot fix the
	 * application case by breaking the one that already worked.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-optional-expiry
	 */
	public function testExpiryStillDeletesAUserOwnedPlaceholder(): void {
		$entity = $this->makePending('req-user', 'sec-user-empty');
		$entity->setCreatedBy('alice');
		$entity->setExpiresAt(new DateTime('-1 day'));
		$this->mapper->method('update')->willReturnArgument(0);
		$this->mapper->method('transitionIfPending')->willReturn(true);

		$secret = new Secret();
		$secret->setId('sec-user-empty');
		$secret->setKey('');
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');
		$this->secretMapper->method('findById')->willReturn($secret);

		$this->secretService->expects($this->once())
			->method('delete')
			->with('sec-user-empty', 'alice');
		$this->secretService->expects($this->never())->method('deleteByApplication');

		$this->service->expire(request: $entity);
	}//end testExpiryStillDeletesAUserOwnedPlaceholder()

	/**
	 * A request filled after the job selected it is NOT overwritten.
	 *
	 * Reported on PR #282. `findLapsedPending()` hands the job entities that may sit
	 * in memory for a whole 500-item batch, and QBMapper::update() writes
	 * `WHERE id = ?` with no status guard — so a recipient fulfilling in between had
	 * `fulfilled` replaced by `expired`.
	 *
	 * The values themselves survive (fill persists them BEFORE flipping the status),
	 * which makes the damage subtler rather than smaller: the row ends up expired
	 * with `fulfilled_at` still set, so the requester is told their request lapsed
	 * while the credential is sitting in their vault.
	 *
	 * The conditional transition reports that it changed nothing, and nothing
	 * downstream may then run — no placeholder delete, no audit event claiming an
	 * expiry that did not happen.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-optional-expiry
	 */
	public function testARequestFilledDuringTheSweepIsNotOverwritten(): void {
		// The in-memory entity still says pending, exactly as the job would hold it.
		$entity = $this->makePending('req-raced', 'sec-raced');
		$entity->setExpiresAt(new DateTime('-1 day'));

		// The database disagrees: somebody filled it in the meantime.
		$this->mapper->method('transitionIfPending')->willReturn(false);
		$this->mapper->expects($this->never())->method('update');
		$this->secretService->expects($this->never())->method('delete');
		$this->secretService->expects($this->never())->method('deleteByApplication');

		$this->assertNull(
			$this->service->expire(request: $entity),
			'a request that did not transition must not be reported as expired'
		);
	}//end testARequestFilledDuringTheSweepIsNotOverwritten()

	/**
	 * A compromise termination unlocks the requests on the old suite, but their
	 * public link stays closed (#809 review).
	 *
	 * Runs the real chain after terminateForCompromise() dispatches its event:
	 * SuiteMigrationAbortedListener -> SecretRequestSuiteLockService::unlockInPlace()
	 * puts the request back to pending on the old suite, which the force-revoke
	 * has left revoked or compromised; the real policy then refuses it, both on
	 * the fill page's lookup and in SecretRequestService::fill(). Only the
	 * mappers are stubbed, over one in-memory request.
	 *
	 * @param string $suiteStatus The old suite's state after the force-revoke
	 *
	 * @return void
	 *
	 * @dataProvider compromisedSuiteProvider
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-administrator-force-revocation
	 */
	public function testACompromiseTerminationUnlocksButKeepsTheFillLinkClosed(string $suiteStatus): void {
		$request = $this->buildPending();
		$request->setEncryptionSuiteId('old-suite');
		$request->setStatus(SecretRequest::STATUS_LOCKED);

		$mapper = $this->createMock(SecretRequestMapper::class);
		$mapper->method('unlockByEncryptionSuiteId')->willReturnCallback(
			static function (string $suiteId) use ($request): int {
				if ($request->getEncryptionSuiteId() !== $suiteId || $request->getStatus() !== SecretRequest::STATUS_LOCKED) {
					return 0;
				}

				$request->setStatus(SecretRequest::STATUS_PENDING);
				return 1;
			}
		);
		$mapper->method('findByToken')->willReturn($request);
		$mapper->method('findById')->willReturn($request);
		$mapper->expects($this->never())->method('update');

		$oldSuite = new EncryptionSuite();
		$oldSuite->setId('old-suite');
		$oldSuite->setStatus($suiteStatus);
		$suites = $this->createMock(EncryptionSuiteMapper::class);
		$suites->method('findById')->willReturnCallback(
			static function (string $id) use ($oldSuite): EncryptionSuite {
				if ($id !== 'old-suite') {
					throw new DoesNotExistException('no such suite');
				}

				return $oldSuite;
			}
		);

		$logger = $this->createMock(LoggerInterface::class);
		$listener = new SuiteMigrationAbortedListener(
			secretRequestService: new SecretRequestSuiteLockService(mapper: $mapper, logger: $logger),
			logger: $logger,
		);
		$listener->handle(new SuiteMigrationAbortedEvent(oldSuiteId: 'old-suite', newSuiteId: 'new-suite', migrationId: 'mig-1'));

		// The unlock is real: the request is pending again, on the old suite.
		$this->assertSame(SecretRequest::STATUS_PENDING, $request->getStatus());
		$this->assertSame('old-suite', $request->getEncryptionSuiteId());

		$service = new SecretRequestService(
			mapper: $mapper,
			policy: new SecretRequestPolicy(mapper: $mapper, suiteMapper: $suites),
			outbox: new SecretRequestOutbox(),
			logger: $logger,
			writeLockService: $this->createMock(WriteLockService::class),
			secretMapper: $this->secretMapper,
			container: $this->container,
			placeholderCleaner: $this->makeCleaner(),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
		);

		$this->assertSame(SecretRequestPolicy::REASON_UNAVAILABLE, $service->refusalReason(token: 'tok-good'));
		foreach (['getByToken', 'fill'] as $call) {
			try {
				if ($call === 'getByToken') {
					$service->getByToken(token: 'tok-good');
				} else {
					$service->fill(token: 'tok-good', encryptedFields: ['key' => 'CIPHERTEXT']);
				}

				$this->fail($call . ' must refuse a request on a ' . $suiteStatus . ' suite');
			} catch (InvalidArgumentException $e) {
				$this->assertSame(410, $e->getCode(), $call);
			}
		}
	}//end testACompromiseTerminationUnlocksButKeepsTheFillLinkClosed()

	/**
	 * The states a compromise force-revoke leaves the old suite in.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function compromisedSuiteProvider(): array {
		return [
			'revoked' => ['revoked'],
			'compromised' => ['compromised'],
		];
	}//end compromisedSuiteProvider()

	/**
	 * A suite mapper whose every suite is active, so the policy's suite check
	 * passes for tests that are not about it.
	 *
	 * @return EncryptionSuiteMapper
	 */
	private function activeSuites(): EncryptionSuiteMapper {
		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setStatus('active');
		$suites = $this->createMock(EncryptionSuiteMapper::class);
		$suites->method('findById')->willReturn($suite);
		return $suites;
	}//end activeSuites()

	/**
	 * A type mapper naming `type-card` and `type-identity` as such and every
	 * other id a Login, so the not-requestable rule passes for tests that are
	 * not about it.
	 *
	 * @return SecretTypeMapper
	 */
	private function namedTypes(): SecretTypeMapper {
		$types = $this->createStub(SecretTypeMapper::class);
		$types->method('findById')->willReturnCallback(
			static function (string $id): SecretType {
				$type = new SecretType();
				$type->setId($id);
				$type->setName(
					match ($id) {
						'type-card' => 'card',
						'type-identity' => 'identity',
						default => 'login',
					}
				);
				return $type;
			}
		);
		return $types;
	}//end namedTypes()
	/**
	 * A healthy token has no refusal to explain, and a request whose Secret is
	 * gone is still openable by its link (no type to refuse).
	 *
	 * @return void
	 */
	public function testRefusalReasonOfAnOpenRequestWhoseSecretIsGone(): void {
		$this->mapper->method('findByToken')->with('tok-good')->willReturn($this->buildPending());
		$this->secretMapper->method('findById')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('gone'));

		$this->assertSame(SecretRequestPolicy::REASON_UNKNOWN, $this->service->refusalReason(token: 'tok-good'));
	}//end testRefusalReasonOfAnOpenRequestWhoseSecretIsGone()

	/**
	 * Without a Secret mapper the policy cannot name the type.
	 *
	 * @return void
	 */
	public function testSecretTypeNameIsNullWhenThePolicyCannotResolveIt(): void {
		$this->assertNull($this->service->secretTypeName(request: $this->buildPending()));
	}//end testSecretTypeNameIsNullWhenThePolicyCannotResolveIt()

	/**
	 * A request for a Secret that does not exist (yet) skips the ownership check.
	 *
	 * @return void
	 */
	public function testCreateForAMissingSecretSkipsTheOwnershipCheck(): void {
		$this->secretMapper->method('findById')->willThrowException(new \OCP\AppFramework\Db\MultipleObjectsReturnedException('twice'));
		$this->mapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$result = $this->service->create(
			secretId: 'sec-new',
			encryptionSuiteId: 'suite-1',
			requestedFields: new RequestedFields(names: ['password']),
			isReRequest: false,
			expiresAt: null,
			userId: 'alice'
		);

		$this->assertSame('sec-new', $result->getSecretId());
		$this->assertSame('alice', $result->getCreatedBy());
	}//end testCreateForAMissingSecretSkipsTheOwnershipCheck()

	/**
	 * Only a pending request can be declined.
	 *
	 * @return void
	 */
	public function testDeclineRejectsARequestThatIsNotPending(): void {
		$entity = $this->buildPending();
		$entity->setStatus(SecretRequest::STATUS_FULFILLED);
		$entity->setCreatedBy('alice');
		$this->mapper->method('findById')->willReturn($entity);
		$this->mapper->expects($this->never())->method('update');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Request is not pending');

		$this->service->decline(requestId: 'req-1', userId: 'alice');
	}//end testDeclineRejectsARequestThatIsNotPending()

	/**
	 * Deleting a Secret's requests is one mapper call.
	 *
	 * @return void
	 */
	public function testDeleteAllForSecretDelegatesToTheMapper(): void {
		$this->mapper->expects($this->once())->method('deleteBySecretId')->with('sec-1');

		$this->service->deleteAllForSecret(secretId: 'sec-1');
	}//end testDeleteAllForSecretDelegatesToTheMapper()
}//end class
