<?php

/**
 * Unit tests for ApplicationSecretsController (machine secret-store API).
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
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

namespace OCA\Keepiq\Tests\Unit\Controller;

use DateTime;
use OCA\Keepiq\Controller\ApplicationSecretsController;
use OCA\Keepiq\Db\Application;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Exception\PreconditionFailedException;
use OCA\Keepiq\Exception\StaleWriteException;
use OCA\Keepiq\Service\MachineSecretEnvelopeService;
use OCA\Keepiq\Service\MachineSecretResponseService;
use OCA\Keepiq\Service\SecretService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Tests the machine secret-store endpoints: by-name resolution semantics,
 * the encrypted envelope, ETag/304, updated_since, strict own-vault
 * scoping, and client-encrypted write-back.
 */
#[AllowMockObjectsWithoutExpectations]
class ApplicationSecretsControllerTest extends TestCase {

	private IRequest $request;

	private SecretMapper $secretMapper;

	private FolderMapper $folderMapper;

	private SecretService $secretService;

	private MachineSecretEnvelopeService $envelopeService;

	private IEventDispatcher $dispatcher;

	private ApplicationSecretsController $controller;

	/**
	 * @var array<string,string> Header overrides for the mock request.
	 */
	private array $headers = [];

	/**
	 * @var array<string,string|null> Param overrides for the mock request.
	 */
	private array $params = [];

	/**
	 * Wire the controller with a real envelope service and a real response
	 * service (both over mocked mappers) and an authenticated application.
	 *
	 * The response service is the REAL collaborator, not a stub: the ETag/304
	 * and audit-dispatch assertions below are assertions about what it does,
	 * so stubbing it would assert nothing.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->secretMapper = $this->createMock(SecretMapper::class);
		$this->folderMapper = $this->createMock(FolderMapper::class);
		$this->secretService = $this->createMock(SecretService::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->envelopeService = new MachineSecretEnvelopeService(
			suiteMapper: $this->createStub(\OCA\Keepiq\Db\EncryptionSuiteMapper::class),
			folderMapper: $this->folderMapper,
		);

		$this->request->method('getParam')->willReturnCallback(
			fn (string $k, $d = null) => $this->params[$k] ?? $d
		);
		$this->request->method('getHeader')->willReturnCallback(
			fn (string $k) => $this->headers[$k] ?? ''
		);

		$this->controller = new ApplicationSecretsController(
			request: $this->request,
			secretMapper: $this->secretMapper,
			folderMapper: $this->folderMapper,
			secretService: $this->secretService,
			envelopeService: $this->envelopeService,
			responseService: new MachineSecretResponseService(
				request: $this->request,
				envelopeService: $this->envelopeService,
				eventDispatcher: $this->dispatcher,
			),
		);

		$app = new Application();
		$app->setId('app-1');
		$app->setName('Connector');
		$this->controller->setApplication($app);
	}//end setUp()

	/**
	 * Build a secret owned by the given application.
	 *
	 * @param string $id The secret id
	 * @param string $name The secret name
	 * @param string $ownerId The owning application id
	 *
	 * @return Secret
	 */
	private function secret(string $id, string $name, string $ownerId = 'app-1'): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setName($name);
		$secret->setTypeId('api_key');
		$secret->setKey('CIPHER');
		$secret->setEncryptionSuiteId('suite-1');
		$secret->setOwnerType('application');
		$secret->setOwnerId($ownerId);
		$secret->setCreatedAt(new DateTime('2026-01-01T00:00:00+00:00'));
		$secret->setUpdatedAt(new DateTime('2026-01-02T00:00:00+00:00'));
		return $secret;
	}//end secret()

	/**
	 * by-name with exactly one match returns the envelope.
	 *
	 * @return void
	 */
	public function testByNameSingleMatch(): void {
		$this->secretMapper->method('findByName')
			->willReturn([$this->secret('s1', 'zgw-api-token')]);

		$response = $this->controller->byName('zgw-api-token');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('doriath-machine-secret-v1', $response->getData()['format']);
	}//end testByNameSingleMatch()

	/**
	 * by-name with no match returns 404.
	 *
	 * @return void
	 */
	public function testByNameNoMatch(): void {
		$this->secretMapper->method('findByName')->willReturn([]);
		$response = $this->controller->byName('missing');
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testByNameNoMatch()

	/**
	 * by-name with multiple matches returns 409 with candidates and never
	 * silently picks one.
	 *
	 * @return void
	 */
	public function testByNameAmbiguousReturns409WithCandidates(): void {
		$this->folderMapper->method('getPath')->willReturn('a/b');
		$this->secretMapper->method('findByName')->willReturn(
			[
				$this->secret('s1', 'dup'),
				$this->secret('s2', 'dup'),
			]
		);

		$response = $this->controller->byName('dup');
		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$candidates = $response->getData()['candidates'];
		$this->assertCount(2, $candidates);
		$this->assertSame(['id', 'name', 'folderPath', 'updatedAt'], array_keys($candidates[0]));
	}//end testByNameAmbiguousReturns409WithCandidates()

	/**
	 * A folder-scoped by-name request resolves the folder path to an id and
	 * passes it to the mapper.
	 *
	 * @return void
	 */
	public function testByNameFolderScoped(): void {
		$this->params['folder'] = 'infra/zgw';
		$folder = new \OCA\Keepiq\Db\Folder();
		$folder->setId('fol-9');
		$this->folderMapper->method('findByOwner')->willReturn([$folder]);
		$this->folderMapper->method('getPath')->willReturn('infra/zgw');

		$this->secretMapper->expects($this->once())
			->method('findByName')
			->with('application', 'app-1', 'zgw-api-token', 'fol-9')
			->willReturn([$this->secret('s1', 'zgw-api-token')]);

		$response = $this->controller->byName('zgw-api-token');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}//end testByNameFolderScoped()

	/**
	 * Among the application's folders, the one whose path matches is used,
	 * with leading and trailing slashes ignored.
	 *
	 * @return void
	 */
	public function testByNamePicksTheFolderAtThePath(): void {
		$this->params['folder'] = '/infra/zgw/';
		$other = new \OCA\Keepiq\Db\Folder();
		$other->setId('fol-1');
		$wanted = new \OCA\Keepiq\Db\Folder();
		$wanted->setId('fol-9');
		$this->folderMapper->method('findByOwner')->willReturn([$other, $wanted]);
		$this->folderMapper->method('getPath')->willReturnMap([['fol-1', 'infra'], ['fol-9', 'infra/zgw']]);

		$this->secretMapper->expects($this->once())
			->method('findByName')
			->with('application', 'app-1', 'zgw-api-token', 'fol-9')
			->willReturn([$this->secret('s1', 'zgw-api-token')]);

		$response = $this->controller->byName('zgw-api-token');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}//end testByNamePicksTheFolderAtThePath()

	/**
	 * A by-name request scoped to a nonexistent folder returns 404.
	 *
	 * @return void
	 */
	public function testByNameUnknownFolderReturns404(): void {
		$this->params['folder'] = 'no/such';
		$this->folderMapper->method('findByOwner')->willReturn([]);

		$response = $this->controller->byName('x');
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testByNameUnknownFolderReturns404()

	/**
	 * show() on another application's secret returns 404, indistinguishable
	 * from a nonexistent id (no existence oracle).
	 *
	 * @return void
	 */
	public function testCrossVaultShowReturns404(): void {
		$this->secretMapper->method('findById')
			->willReturn($this->secret('s1', 'other', 'app-2'));

		$response = $this->controller->show('s1');
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testCrossVaultShowReturns404()

	/**
	 * show() on a nonexistent id returns the same 404.
	 *
	 * @return void
	 */
	public function testShowNonexistentReturns404(): void {
		$this->secretMapper->method('findById')
			->willThrowException(new DoesNotExistException('none'));

		$response = $this->controller->show('ghost');
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testShowNonexistentReturns404()

	/**
	 * A matching If-None-Match returns 304 with no body and no audit event.
	 *
	 * @return void
	 */
	public function testIfNoneMatchReturns304(): void {
		$secret = $this->secret('s1', 'zgw-api-token');
		$this->secretMapper->method('findById')->willReturn($secret);
		$etag = $this->envelopeService->etag($secret);
		$this->headers['If-None-Match'] = $etag;

		$this->dispatcher->expects($this->never())->method('dispatchTyped');

		$response = $this->controller->show('s1');
		$this->assertSame(Http::STATUS_NOT_MODIFIED, $response->getStatus());
		$this->assertSame([], $response->getData());
	}//end testIfNoneMatchReturns304()

	/**
	 * A full read dispatches an application.secret_retrieved audit event.
	 *
	 * @return void
	 */
	public function testFullReadDispatchesAudit(): void {
		$this->secretMapper->method('findById')
			->willReturn($this->secret('s1', 'zgw-api-token'));
		$this->dispatcher->expects($this->once())->method('dispatchTyped');

		$response = $this->controller->show('s1');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}//end testFullReadDispatchesAudit()

	/**
	 * index with a valid updated_since calls the filtered mapper query.
	 *
	 * @return void
	 */
	public function testUpdatedSinceFilter(): void {
		$this->params['updated_since'] = '2026-01-01T00:00:00+00:00';
		$this->secretMapper->expects($this->once())
			->method('findByOwnerUpdatedSince')
			->willReturn([$this->secret('s1', 'a')]);
		$this->secretMapper->expects($this->never())->method('findByOwner');

		$response = $this->controller->index();
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(1, $response->getData()['total']);
	}//end testUpdatedSinceFilter()

	/**
	 * An invalid updated_since value returns 400.
	 *
	 * @return void
	 */
	public function testUpdatedSinceInvalidReturns400(): void {
		$this->params['updated_since'] = 'not-a-date';
		$response = $this->controller->index();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}//end testUpdatedSinceInvalidReturns400()

	/**
	 * Write-back create returns 201 with the envelope.
	 *
	 * @return void
	 */
	public function testCreateReturns201(): void {
		$this->params['name'] = 'new-token';
		$this->params['key'] = 'CIPHER';
		$this->secretService->method('createByApplication')
			->willReturn($this->secret('s9', 'new-token'));

		$response = $this->controller->create();
		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame('doriath-machine-secret-v1', $response->getData()['format']);
	}//end testCreateReturns201()

	/**
	 * A machine write that carries totp or passkeys hands them to the service,
	 * whose refusal answers 400 instead of a 2xx that dropped them.
	 *
	 * @return void
	 */
	public function testAWriteWithTotpOrPasskeysReachesTheServiceAndIsRefused(): void {
		$this->params = ['name' => 'new-token', 'key' => 'CIPHER', 'totp' => 'TOTP-CIPHER', 'passkeys' => 'PASSKEYS-CIPHER'];
		$refuse = static function (...$args): never {
			$data = $args['data'] ?? $args[0];
			if (($data['totp'] ?? null) !== 'TOTP-CIPHER' || ($data['passkeys'] ?? null) !== 'PASSKEYS-CIPHER') {
				throw new \LogicException('the value fields did not reach the service');
			}

			throw new \InvalidArgumentException('totp and passkeys are not supported on an application-owned secret');
		};
		$this->secretService->expects($this->once())->method('createByApplication')->willReturnCallback($refuse);
		$this->secretService->expects($this->once())->method('updateByApplication')
			->willReturnCallback(static fn (string $id, array $data) => $refuse($data));

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->create()->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->update('s9')->getStatus());
	}//end testAWriteWithTotpOrPasskeysReachesTheServiceAndIsRefused()

	/**
	 * Write-back update advances the secret and returns the new envelope;
	 * a cross-vault id surfaces as 404.
	 *
	 * @return void
	 */
	public function testUpdateCrossVaultReturns404(): void {
		$this->secretService->method('updateByApplication')
			->willThrowException(new NotFoundException('Secret not found'));

		$response = $this->controller->update('s-other');
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testUpdateCrossVaultReturns404()

	/**
	 * PUT with the current ETag in If-Match writes and returns the envelope.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-store-api/spec.md
	 */
	public function testUpdateWithMatchingIfMatchWrites(): void {
		$current = $this->secret('s1', 'pg-app-password');
		$this->headers['If-Match'] = $this->envelopeService->etag($current);
		$this->params['key'] = 'NEW-CIPHER';

		$updated = $this->secret('s1', 'pg-app-password');
		$updated->setKey('NEW-CIPHER');
		$updated->setUpdatedAt(new DateTime('2026-01-03T00:00:00+00:00'));
		$this->serviceReads(row: $current, written: $updated);

		$response = $this->controller->update('s1');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('NEW-CIPHER', $response->getData()['ciphertext']['key']);
	}//end testUpdateWithMatchingIfMatchWrites()

	/**
	 * PUT with a stale ETag answers 412 with the current ETag; the
	 * precondition is checked by the service on the row it reads for the
	 * write, and the controller reads no row of its own.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-store-api/spec.md#requirement-conditional-machine-write-back
	 */
	public function testUpdateWithStaleIfMatchReturns412(): void {
		$read = $this->secret('s1', 'pg-app-password');
		$staleEtag = $this->envelopeService->etag($read);
		$current = $this->secret('s1', 'pg-app-password');
		$current->setKey('CIPHER-B');
		$current->setUpdatedAt(new DateTime('2026-01-05T00:00:00+00:00'));
		$this->secretMapper->expects($this->never())->method('findById');
		$this->headers['If-Match'] = $staleEtag;
		$this->params['key'] = 'NEW-CIPHER';
		$this->serviceReads(row: $current);

		$response = $this->controller->update('s1');
		$this->assertSame(Http::STATUS_PRECONDITION_FAILED, $response->getStatus());
		$this->assertSame($this->envelopeService->etag($current), $this->setHeaders($response)['ETag']);
	}//end testUpdateWithStaleIfMatchReturns412()

	/**
	 * PUT without If-Match passes no precondition, and the controller reads
	 * no row of its own.
	 *
	 * @return void
	 */
	public function testUpdateWithoutIfMatchWritesAsBefore(): void {
		$this->secretMapper->expects($this->never())->method('findById');
		$this->secretService->expects($this->once())->method('updateByApplication')
			->with('s1', [], 'app-1', null)
			->willReturn($this->secret('s1', 'pg-app-password'));

		$response = $this->controller->update('s1');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}//end testUpdateWithoutIfMatchWritesAsBefore()

	/**
	 * If-Match on a secret of another vault is the same 404 as without it:
	 * the service refuses it before any precondition is checked.
	 *
	 * @return void
	 */
	public function testUpdateIfMatchOnAnotherVaultReturns404(): void {
		$this->headers['If-Match'] = '"whatever"';
		$this->secretService->expects($this->once())->method('updateByApplication')
			->willThrowException(new NotFoundException('Secret not found'));

		$response = $this->controller->update('s1');
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertArrayNotHasKey('ETag', $this->setHeaders($response));
	}//end testUpdateIfMatchOnAnotherVaultReturns404()

	/**
	 * If-Match takes a list and "*"; a weak tag or garbage never matches
	 * (strong comparison, RFC 9110 13.1.1).
	 *
	 * @return void
	 */
	public function testIfMatchListStarAndWeakTags(): void {
		$current = $this->secret('s1', 'pg-app-password');
		$etag = $this->envelopeService->etag($current);
		$this->serviceReads(row: $current);

		$this->headers['If-Match'] = '"other", ' . $etag;
		$this->assertSame(Http::STATUS_OK, $this->controller->update('s1')->getStatus());
		$this->headers['If-Match'] = '*';
		$this->assertSame(Http::STATUS_OK, $this->controller->update('s1')->getStatus());
		$this->headers['If-Match'] = 'W/' . $etag;
		$this->assertSame(Http::STATUS_PRECONDITION_FAILED, $this->controller->update('s1')->getStatus());
		$this->headers['If-Match'] = ', ,garbage';
		$this->assertSame(Http::STATUS_PRECONDITION_FAILED, $this->controller->update('s1')->getStatus());
	}//end testIfMatchListStarAndWeakTags()

	/**
	 * A write-back that loses its version lock twice is a 409 with a plain
	 * message, not a 500, and carries no secret value.
	 *
	 * @return void
	 */
	public function testUpdateThatMovedTwiceReturns409(): void {
		$current = $this->secret('s1', 'pg-app-password');
		$this->secretService->method('updateByApplication')
			->willThrowException(new StaleWriteException(current: $current));

		$response = $this->controller->update('s1');
		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['message'], array_keys($response->getData()));
		$this->assertStringNotContainsString('CIPHER', json_encode($response->getData()));
	}//end testUpdateThatMovedTwiceReturns409()

	/**
	 * Stand in for the service's read: the precondition the controller
	 * passes is checked on `$row`, as the service checks it on the row it
	 * reads for the write.
	 *
	 * @param Secret      $row     The row the service reads
	 * @param Secret|null $written The row it returns after the write; `$row` when null
	 *
	 * @return void
	 */
	private function serviceReads(Secret $row, ?Secret $written = null): void {
		$this->secretService->method('updateByApplication')->willReturnCallback(
			static function (string $id, array $data, string $applicationId, ?\Closure $precondition = null) use ($row, $written): Secret {
				if ($precondition !== null && $precondition($row) === false) {
					throw new PreconditionFailedException(current: $row);
				}

				return $written ?? $row;
			}
		);
	}//end serviceReads()

	/**
	 * The headers a response set itself. Response::getHeaders() merges CSP
	 * defaults that need a booted server.
	 *
	 * @param \OCP\AppFramework\Http\Response $response The response
	 *
	 * @return array<string,string>
	 */
	private function setHeaders(\OCP\AppFramework\Http\Response $response): array {
		return (new \ReflectionProperty(\OCP\AppFramework\Http\Response::class, 'headers'))->getValue($response);
	}//end setHeaders()

	/**
	 * The machine surface exposes no delete handler — the controller class
	 * has no destroy()/delete() method.
	 *
	 * @return void
	 */
	public function testNoDeleteHandlerExists(): void {
		$this->assertFalse(method_exists($this->controller, 'destroy'));
		$this->assertFalse(method_exists($this->controller, 'delete'));
	}//end testNoDeleteHandlerExists()
}//end class
