<?php

/**
 * SecretRequestPolicy: an unknown type, an unknown status, pending-by-id
 * refusals, a request without a field list, re-request and application refusals.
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

use InvalidArgumentException;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRequest;
use OCA\Keepiq\Db\SecretRequestMapper;
use OCA\Keepiq\Db\SecretTypeMapper;
use OCA\Keepiq\Service\SecretRequestPolicy;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The edges of SecretRequestPolicy the scenario tests leave out.
 *
 * @spec openspec/specs/secret-requests/spec.md#requirement-fill-in-via-link
 */
#[CoversClass(SecretRequestPolicy::class)]
#[UsesClass(SecretRequest::class)]
#[AllowMockObjectsWithoutExpectations]
class SecretRequestPolicyEdgesTest extends TestCase {

	/**
	 * The request mapper double.
	 *
	 * @var SecretRequestMapper&MockObject
	 */
	private SecretRequestMapper&MockObject $mapper;

	/**
	 * Set up the mapper.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(SecretRequestMapper::class);
	}//end setUp()

	/**
	 * A request in the given status.
	 *
	 * @param string $status The status
	 *
	 * @return SecretRequest
	 */
	private static function request(string $status): SecretRequest {
		$request = new SecretRequest();
		$request->setId('r1');
		$request->setStatus($status);
		$request->setEncryptionSuiteId('suite-1');
		return $request;
	}//end request()

	/**
	 * Run a call and return the exception it threw.
	 *
	 * @param callable $call The call
	 *
	 * @return \Throwable
	 */
	private static function refusal(callable $call): \Throwable {
		try {
			$call();
		} catch (\Throwable $exception) {
			return $exception;
		}

		self::fail('Expected a refusal');
	}//end refusal()

	/**
	 * A type id that does not resolve is not refused: the type check has nothing to judge.
	 *
	 * @return void
	 */
	public function testAnUnknownTypeIsNotRefused(): void {
		$types = $this->createMock(SecretTypeMapper::class);
		$types->expects($this->once())->method('findById')->with('gone')->willThrowException(new DoesNotExistException('none'));
		$policy = new SecretRequestPolicy(mapper: $this->mapper, suiteMapper: $this->createStub(EncryptionSuiteMapper::class), typeMapper: $types);

		$policy->requireRequestableType(typeId: 'gone');
		$this->addToAssertionCount(1);
	}//end testAnUnknownTypeIsNotRefused()

	/**
	 * A request in a status the policy does not know reads as unknown.
	 *
	 * @return void
	 */
	public function testAnUnknownStatusIsReportedAsUnknown(): void {
		$this->mapper->method('findByToken')->willReturn(self::request(status: 'archived'));
		$policy = new SecretRequestPolicy(mapper: $this->mapper, suiteMapper: $this->createStub(EncryptionSuiteMapper::class));

		$this->assertSame(SecretRequestPolicy::REASON_UNKNOWN, $policy->refusalReason(token: 'tok'));
	}//end testAnUnknownStatusIsReportedAsUnknown()

	/**
	 * Pending-by-id refuses an unknown request with 404 and a settled one with 409.
	 *
	 * @return void
	 */
	public function testPendingByIdRefusals(): void {
		$this->mapper->method('findById')->willReturnCallback(
			static fn (string $id): SecretRequest => match ($id) {
				'done' => self::request(status: SecretRequest::STATUS_FULFILLED),
				'open' => self::request(status: SecretRequest::STATUS_PENDING),
				default => throw new DoesNotExistException('none'),
			}
		);
		$policy = new SecretRequestPolicy(mapper: $this->mapper, suiteMapper: $this->createStub(EncryptionSuiteMapper::class));

		$missing = self::refusal(fn () => $policy->requirePendingById(requestId: 'nope'));
		$this->assertSame(['Request not found', 404], [$missing->getMessage(), $missing->getCode()]);

		$settled = self::refusal(fn () => $policy->requirePendingById(requestId: 'done'));
		$this->assertSame(['Request is not pending', 409], [$settled->getMessage(), $settled->getCode()]);

		$this->assertSame(SecretRequest::STATUS_PENDING, $policy->requirePendingById(requestId: 'open')->getStatus());
	}//end testPendingByIdRefusals()

	/**
	 * A request without a readable field list asks for nothing in particular.
	 *
	 * @return void
	 */
	public function testARequestWithoutAFieldListAcceptsAnyAnswer(): void {
		$request = self::request(status: SecretRequest::STATUS_PENDING);
		$request->setRequestedFields('not json');
		$policy = new SecretRequestPolicy(mapper: $this->mapper, suiteMapper: $this->createStub(EncryptionSuiteMapper::class));

		$policy->requireAllRequestedFields(entity: $request, encryptedFields: []);
		$this->addToAssertionCount(1);
	}//end testARequestWithoutAFieldListAcceptsAnyAnswer()

	/**
	 * Every requested field must arrive as a non-empty string in its own bucket: `url` in the plaintext
	 * one, `key` and `login` in the encrypted one, and any other member as the `additionalFields` blob.
	 *
	 * @return void
	 */
	public function testEveryRequestedFieldMustArriveInItsBucket(): void {
		$policy = new SecretRequestPolicy(mapper: $this->mapper, suiteMapper: $this->createStub(EncryptionSuiteMapper::class));
		$cases = [
			'a missing ciphertext column' => [['key', 'login'], ['key' => 'C'], [], 'Missing required field: login'],
			'an empty ciphertext column' => [['key'], ['key' => ''], [], 'Empty value for field: key'],
			'a non-string ciphertext column' => [['key'], ['key' => 7], [], 'Empty value for field: key'],
			'a missing url' => [['url'], ['key' => 'C'], [], 'Missing required field: url'],
			'a url sent in the encrypted bucket only' => [['url'], ['url' => 'C'], [], 'Missing required field: url'],
			'an empty url' => [['url'], [], ['url' => ''], 'Empty value for field: url'],
			'a member without its blob' => [['api-key'], ['key' => 'C'], [], 'Missing required field: api-key'],
			'a member with an empty blob' => [['api-key'], ['additionalFields' => ''], [], 'Empty value for field: api-key'],
		];
		foreach ($cases as $name => [$requested, $encrypted, $plain, $message]) {
			$request = self::request(status: SecretRequest::STATUS_PENDING);
			$request->setRequestedFields((string) json_encode($requested));
			$refusal = self::refusal(fn () => $policy->requireAllRequestedFields(entity: $request, encryptedFields: $encrypted, plainFields: $plain));
			$this->assertInstanceOf(InvalidArgumentException::class, $refusal, $name);
			$this->assertSame([$message, 400], [$refusal->getMessage(), $refusal->getCode()], $name);
		}

		$request = self::request(status: SecretRequest::STATUS_PENDING);
		$request->setRequestedFields((string) json_encode(['key', 'login', 'url', 'api-key']));
		$policy->requireAllRequestedFields(
			entity: $request,
			encryptedFields: ['key' => 'C1', 'login' => 'C2', 'additionalFields' => 'BLOB'],
			plainFields: ['url' => 'https://example.org']
		);
		$this->addToAssertionCount(1);
	}//end testEveryRequestedFieldMustArriveInItsBucket()

	/**
	 * A re-request needs a secret id, a wired secret mapper and an existing secret.
	 *
	 * @return void
	 */
	public function testReRequestRefusals(): void {
		$bare = new SecretRequestPolicy(mapper: $this->mapper, suiteMapper: $this->createStub(EncryptionSuiteMapper::class));

		$noId = self::refusal(fn () => $bare->requireReRequestableSecret(secretId: '', userId: 'alice'));
		$this->assertInstanceOf(InvalidArgumentException::class, $noId);
		$this->assertSame('secretId is required', $noId->getMessage());

		$unwired = self::refusal(fn () => $bare->requireReRequestableSecret(secretId: 's1', userId: 'alice'));
		$this->assertInstanceOf(RuntimeException::class, $unwired);
		$this->assertSame('Secret mapper not wired for re-requests', $unwired->getMessage());

		$secrets = $this->createStub(SecretMapper::class);
		$secrets->method('findById')->willThrowException(new DoesNotExistException('none'));
		$wired = new SecretRequestPolicy(mapper: $this->mapper, suiteMapper: $this->createStub(EncryptionSuiteMapper::class), secretMapper: $secrets);
		$missing = self::refusal(fn () => $wired->requireReRequestableSecret(secretId: 's1', userId: 'alice'));
		$this->assertInstanceOf(InvalidArgumentException::class, $missing);
		$this->assertSame(['Secret not found', 404], [$missing->getMessage(), $missing->getCode()]);
	}//end testReRequestRefusals()

	/**
	 * An application request needs an application id before any suite is looked up.
	 *
	 * @return void
	 */
	public function testAnApplicationRequestNeedsAnId(): void {
		$suites = $this->createMock(EncryptionSuiteMapper::class);
		$suites->expects($this->never())->method('findActiveByOwner');
		$policy = new SecretRequestPolicy(mapper: $this->mapper, suiteMapper: $suites);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('applicationId is required');
		$policy->requireApplicationSuiteId(applicationId: '');
	}//end testAnApplicationRequestNeedsAnId()
}//end class
