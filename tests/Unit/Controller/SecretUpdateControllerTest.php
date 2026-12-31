<?php

/**
 * Unit tests for SecretUpdateController.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\SecretUpdateController;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Exception\ShareSaveRequiredException;
use OCA\Keepiq\Exception\StaleWriteException;
use OCA\Keepiq\Exception\ViewOnlyCopyException;
use OCA\Keepiq\Exception\WriteLockedException;
use OCA\Keepiq\Service\LinkShareService;
use OCA\Keepiq\Service\MigrationService;
use OCA\Keepiq\Service\PrivilegedAccess\PrivilegedCopyGate;
use OCA\Keepiq\Service\SecretService;
use OCA\Keepiq\Service\SecretTypeService;
use OCA\Keepiq\Service\SecretVersionService;
use OCA\Keepiq\Service\ShareSaveRequiredGuard;
use OCA\Keepiq\Service\ViewOnlyCopyGuard;
use OCP\AppFramework\Http;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use InvalidArgumentException;
use OCA\Keepiq\Exception\NotFoundException;

/**
 * The update route forwards only the fields the request carries, maps a
 * stale offline edit to 409 with the current row, and runs an update
 * without a base once more when a save lands during it.
 */
#[AllowMockObjectsWithoutExpectations]
class SecretUpdateControllerTest extends TestCase {
	private SecretService&MockObject $secretService;

	/**
	 * The controller for a request with these parameters.
	 *
	 * @param array<string,mixed> $params The request parameters
	 * @param SecretService|null $service A service to use instead of the mock
	 *
	 * @return SecretUpdateController
	 */
	private function controller(array $params, ?SecretService $service = null): SecretUpdateController {
		$request = $this->createMock(IRequest::class);
		// As Nextcloud's Request: a JSON null reads as absent.
		$request->method('getParam')->willReturnCallback(
			static fn (string $name, $default = null) => $params[$name] ?? $default
		);
		$this->secretService = $this->createMock(SecretService::class);
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new SecretUpdateController(request: $request, secretService: $service ?? $this->secretService, userSession: $session);
	}//end controller()

	/**
	 * A secret with ciphertext.
	 *
	 * @return Secret
	 */
	private function secret(): Secret {
		$secret = new Secret();
		$secret->setId('s-1');
		$secret->setName('Router');
		$secret->setKey('ENCRYPTED');
		return $secret;
	}//end secret()

	/**
	 * Only present fields are forwarded; a null one counts as absent and an
	 * empty one clears; the merge count is an int.
	 *
	 * @return void
	 */
	public function testForwardsOnlyThePresentFields(): void {
		$controller = $this->controller(['name' => 'New', 'url' => null, 'login' => '', 'mergedPending' => '2']);
		$this->secretService->expects($this->once())->method('updateAlone')
			->with('s-1', ['name' => 'New', 'login' => '', 'mergedPending' => 2], 'alice')
			->willReturn($this->secret());

		$this->assertSame(Http::STATUS_OK, $controller->update('s-1')->getStatus());
	}//end testForwardsOnlyThePresentFields()

	/**
	 * With Nextcloud's getParam(), which reads a JSON null as absent, a null
	 * totp or passkeys leaves the stored value untouched like a left-out one,
	 * and an empty string is what clears it.
	 *
	 * @return void
	 */
	public function testAnEmptyTotpOrPasskeysClearsAndANullOneIsLeftOut(): void {
		$controller = $this->controller(['totp' => 'TOTP-CIPHER', 'passkeys' => '']);
		$this->secretService->expects($this->once())->method('updateAlone')
			->with('s-1', ['totp' => 'TOTP-CIPHER', 'passkeys' => ''], 'alice')
			->willReturn($this->secret());
		$this->assertSame(Http::STATUS_OK, $controller->update('s-1')->getStatus());

		$controller = $this->controller(['key' => 'NEW-CIPHER', 'totp' => null, 'passkeys' => null]);
		$this->secretService->expects($this->once())->method('updateAlone')
			->with('s-1', ['key' => 'NEW-CIPHER'], 'alice')
			->willReturn($this->secret());
		$this->assertSame(Http::STATUS_OK, $controller->update('s-1')->getStatus());
	}//end testAnEmptyTotpOrPasskeysClearsAndANullOneIsLeftOut()

	/**
	 * A stale base answers 409 with the current row at once; the update is
	 * not tried again.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function testAStaleBaseAnswers409WithTheCurrentRow(): void {
		$controller = $this->controller(['name' => 'Offline name', 'baseUpdatedAt' => '2026-10-01T09:00:00+00:00']);
		$this->secretService->expects($this->once())->method('updateAlone')
			->with('s-1', ['name' => 'Offline name', 'baseUpdatedAt' => '2026-10-01T09:00:00+00:00'], 'alice')
			->willThrowException(new StaleWriteException(current: $this->secret()));

		$response = $controller->update('s-1');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('ENCRYPTED', $response->getData()['current']['key']);
	}//end testAStaleBaseAnswers409WithTheCurrentRow()

	/**
	 * A privileged copy outside its window comes back without its ciphertext,
	 * after an update and in a 409 body alike.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-use-of-a-privileged-login-needs-an-approved-time-window
	 */
	public function testAPrivilegedCopyOutsideItsWindowComesBackWithoutCiphertext(): void {
		$request = $this->createStub(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $name, $default = null) => ['name' => 'Renamed', 'baseUpdatedAt' => '2026-10-01T09:00:00+00:00'][$name] ?? $default
		);
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$service = $this->createStub(SecretService::class);
		$service->method('updateAlone')->willReturnOnConsecutiveCalls(
			$this->secret(),
			$this->throwException(new StaleWriteException(current: $this->secret()))
		);
		$withheld = ['id' => 's-1', 'blocked' => true, 'privilegedAccess' => 'privileged_access_required'];
		$gate = $this->createMock(PrivilegedCopyGate::class);
		$gate->expects($this->exactly(2))->method('serialisedFor')
			->with($this->isInstanceOf(Secret::class), 'alice')
			->willReturn($withheld);
		$controller = new SecretUpdateController(request: $request, secretService: $service, userSession: $session, privilegedGate: $gate);

		$updated = $controller->update('s-1');
		$this->assertSame(Http::STATUS_OK, $updated->getStatus());
		$this->assertSame($withheld, $updated->getData());

		$conflict = $controller->update('s-1');
		$this->assertSame(Http::STATUS_CONFLICT, $conflict->getStatus());
		$this->assertSame($withheld, $conflict->getData()['current']);
	}//end testAPrivilegedCopyOutsideItsWindowComesBackWithoutCiphertext()

	/**
	 * A save that lands between the read and the write of an update without
	 * a base does not fail it: the update runs once more on the row as it is
	 * now, and that save is kept as a version.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function testAnUpdateWithoutABaseRunsOnceMoreOnTheCurrentRow(): void {
		$read = $this->secret();
		$read->setOwnerType('user');
		$read->setOwnerId('alice');
		$read->setUpdatedAt(new \DateTime('2026-10-02T10:00:00+00:00'));
		$moved = clone $read;
		$moved->setKey('SAVED-MEANWHILE');
		$moved->setUpdatedAt(new \DateTime('2026-10-02T10:00:01+00:00'));
		$mapper = $this->createMock(SecretMapper::class);
		$mapper->method('findById')->willReturnOnConsecutiveCalls($read, $moved, $moved);
		$mapper->expects($this->exactly(2))->method('advanceVersion')->willReturnOnConsecutiveCalls(0, 1);
		$mapper->expects($this->once())->method('update')->with($this->identicalTo($moved))->willReturnArgument(0);
		$versions = $this->createPartialMock(SecretVersionService::class, ['snapshot']);
		$versions->expects($this->once())->method('snapshot')
			->with($this->callback(static fn (Secret $before): bool => $before->getKey() === 'SAVED-MEANWHILE'));
		$service = new SecretService(
			mapper: $mapper,
			typeService: $this->createStub(SecretTypeService::class),
			suiteMapper: $this->createStub(EncryptionSuiteMapper::class),
			migrationService: $this->createStub(MigrationService::class),
			linkShareService: $this->createStub(LinkShareService::class),
			logger: $this->createStub(LoggerInterface::class),
			versionService: $versions,
			db: $this->createStub(IDBConnection::class),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
			shareSaveRequired: $this->createStub(ShareSaveRequiredGuard::class),
		);

		$response = $this->controller(['key' => 'NEW-CIPHERTEXT'], $service)->update('s-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('NEW-CIPHERTEXT', $response->getData()['key']);
	}//end testAnUpdateWithoutABaseRunsOnceMoreOnTheCurrentRow()

	/**
	 * An update without a base whose row moves again during the second run
	 * answers 409 with the current row.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function testAnUpdateWithoutABaseThatMovesTwiceAnswers409(): void {
		$controller = $this->controller(['key' => 'NEW-CIPHERTEXT']);
		$this->secretService->expects($this->exactly(2))->method('updateAlone')
			->with('s-1', ['key' => 'NEW-CIPHERTEXT'], 'alice')
			->willThrowException(new StaleWriteException(current: $this->secret()));

		$response = $controller->update('s-1');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('ENCRYPTED', $response->getData()['current']['key']);
	}//end testAnUpdateWithoutABaseThatMovesTwiceAnswers409()

	/**
	 * A suite migration in progress answers 423.
	 *
	 * @return void
	 */
	public function testAWriteLockAnswers423(): void {
		$controller = $this->controller(['name' => 'X']);
		$this->secretService->method('updateAlone')->willThrowException(new WriteLockedException('locked'));

		$this->assertSame(423, $controller->update('s-1')->getStatus());
	}//end testAWriteLockAnswers423()

	/**
	 * A value change of a view-only copy answers 403 with the refusal and its
	 * code `view_only`, and is not tried again (keepiq#1287).
	 *
	 * @return void
	 */
	public function testAValueChangeOfAViewOnlyCopyAnswers403(): void {
		$controller = $this->controller(['key' => 'NEW']);
		$this->secretService->expects($this->once())->method('updateAlone')
			->willThrowException(new ViewOnlyCopyException());

		$response = $controller->update('s-1');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame(['message' => Secret::VIEW_ONLY_REFUSAL, 'code' => 'view_only'], $response->getData());
	}//end testAValueChangeOfAViewOnlyCopyAnswers403()

	/**
	 * A value change of a shared secret answers 409 `share_save_required`,
	 * and is not tried again (keepiq#1300).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-value-change-of-a-shared-secret-goes-through-the-share-save
	 */
	public function testAValueChangeOfASharedSecretAnswers409ShareSaveRequired(): void {
		$controller = $this->controller(['key' => 'NEW']);
		$this->secretService->expects($this->once())->method('updateAlone')
			->willThrowException(new ShareSaveRequiredException());

		$response = $controller->update('s-1');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('share_save_required', $response->getData()['error']);
		$this->assertSame('share_save_required', $response->getData()['code']);
	}//end testAValueChangeOfASharedSecretAnswers409ShareSaveRequired()

	/**
	 * Without a user nothing is updated and the answer is 401.
	 *
	 * @return void
	 */
	public function testWithoutAUserTheAnswerIs401(): void {
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$service = $this->createMock(SecretService::class);
		$service->expects($this->never())->method('updateAlone');
		$controller = new SecretUpdateController(request: $this->createStub(IRequest::class), secretService: $service, userSession: $session);

		$response = $controller->update('s-1');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		$this->assertSame(['message' => 'Unauthorized'], $response->getData());
	}//end testWithoutAUserTheAnswerIs401()

	/**
	 * An unknown secret answers 404, and invalid input 400, each with the service's message.
	 *
	 * @return void
	 */
	public function testAnUnknownSecretIs404AndInvalidInputIs400(): void {
		$controller = $this->controller(['name' => 'X']);
		$this->secretService->method('updateAlone')->willThrowException(new NotFoundException('Secret not found'));

		$response = $controller->update('s-1');
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['message' => 'Secret not found'], $response->getData());

		$controller = $this->controller(['name' => '']);
		$this->secretService->method('updateAlone')->willThrowException(new InvalidArgumentException('Name is required'));

		$response = $controller->update('s-1');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => 'Name is required'], $response->getData());
	}//end testAnUnknownSecretIs404AndInvalidInputIs400()
}//end class
