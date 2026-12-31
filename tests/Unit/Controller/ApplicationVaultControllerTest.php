<?php

/**
 * Tests for ApplicationVaultController.
 *
 * The application page lists the secrets in the application's own vault, as
 * metadata, for an applications admin and the registrant; anyone else gets an
 * empty list.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/application-mgmt/spec.md#requirement-the-application-page-lists-the-secrets-in-its-vault
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use DateTime;
use OCA\Keepiq\Controller\ApplicationVaultController;
use OCA\Keepiq\Db\Application;
use OCA\Keepiq\Db\ApplicationMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretListFilter;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRowWindow;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Kernel\Contracts\AdminAreaAuthorizerInterface;
use OCA\Keepiq\Service\ApplicationManagerGuard;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(ApplicationVaultController::class)]
#[UsesClass(ApplicationManagerGuard::class)]
#[UsesClass(Application::class)]
#[UsesClass(Secret::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[UsesClass(SecretListFilter::class)]
#[UsesClass(SecretRowWindow::class)]
#[AllowMockObjectsWithoutExpectations]
class ApplicationVaultControllerTest extends TestCase {

	/**
	 * The mocked secret mapper.
	 *
	 * @var SecretMapper&MockObject
	 */
	private SecretMapper&MockObject $secrets;

	/**
	 * The mocked application mapper.
	 *
	 * @var ApplicationMapper&MockObject
	 */
	private ApplicationMapper&MockObject $applications;

	/**
	 * The mocked user session.
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession&MockObject $session;

	/**
	 * The mocked admin-area authorizer.
	 *
	 * @var AdminAreaAuthorizerInterface&MockObject
	 */
	private AdminAreaAuthorizerInterface&MockObject $areas;

	/**
	 * Build fresh mocks; zgw-connector is registered by alice.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->secrets = $this->createMock(SecretMapper::class);
		$this->applications = $this->createMock(ApplicationMapper::class);
		$this->session = $this->createMock(IUserSession::class);
		$this->areas = $this->createMock(AdminAreaAuthorizerInterface::class);

		$application = new Application();
		$application->setRegisteredBy('alice');
		$this->applications->method('findById')->willReturnCallback(
			static function (string $id) use ($application): Application {
				if ($id !== 'zgw-connector') {
					throw new DoesNotExistException('none');
				}

				return $application;
			}
		);
	}//end setUp()

	/**
	 * The controller under test, signed in as the given user.
	 *
	 * @param string|null $uid The session user, null for none
	 * @param bool $admin Whether the user holds the applications area
	 *
	 * @return ApplicationVaultController
	 */
	private function controllerFor(?string $uid, bool $admin = false): ApplicationVaultController {
		$user = null;
		if ($uid !== null) {
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}

		$this->session->method('getUser')->willReturn($user);
		$this->areas->method('holds')->willReturn($admin);

		return new ApplicationVaultController(
			request: $this->createStub(IRequest::class),
			secretMapper: $this->secrets,
			managers: new ApplicationManagerGuard(applications: $this->applications, areas: $this->areas),
			userSession: $this->session,
		);
	}//end controllerFor()

	/**
	 * A secret in the application's vault, with a value.
	 *
	 * @param string $id The secret id
	 * @param string $name The secret name
	 *
	 * @return Secret
	 */
	private function secret(string $id, string $name): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setName($name);
		$secret->setTypeId('api-key');
		$secret->setKey('CIPHERTEXT-' . $id);
		$secret->setCreatedAt(new DateTime('2026-12-01T10:00:00+00:00'));

		return $secret;
	}//end secret()

	/**
	 * An administrator sees both secrets of the application's own vault, with
	 * type and creation date and no value.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-mgmt/spec.md#scenario-an-administrator-sees-what-an-application-holds
	 */
	public function testAnAdministratorSeesWhatAnApplicationHolds(): void {
		$this->secrets->expects($this->once())->method('findByOwner')
			->with(new SecretListFilter(ownerType: 'application', ownerId: 'zgw-connector', state: SecretMapper::STATE_LIVE))
			->willReturn([$this->secret('s1', 'zgw-api-token'), $this->secret('s2', 'db-password')]);

		$response = $this->controllerFor(uid: 'admin', admin: true)->index(id: 'zgw-connector');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$rows = $response->getData();
		$this->assertSame(['zgw-api-token', 'db-password'], array_column($rows, 'name'));
		$this->assertSame(['api-key', 'api-key'], array_column($rows, 'typeId'));
		$this->assertSame('2026-12-01T10:00:00+00:00', $rows[0]['created_at']);
		$this->assertStringNotContainsString('CIPHERTEXT', json_encode($rows));
	}//end testAnAdministratorSeesWhatAnApplicationHolds()

	/**
	 * The registrant sees the vault too.
	 *
	 * @return void
	 */
	public function testTheRegistrantSeesTheVault(): void {
		$this->secrets->method('findByOwner')->willReturn([$this->secret('s1', 'zgw-api-token')]);

		$rows = $this->controllerFor(uid: 'alice')->index(id: 'zgw-connector')->getData();

		$this->assertSame(['zgw-api-token'], array_column($rows, 'name'));
	}//end testTheRegistrantSeesTheVault()

	/**
	 * A user who is neither admin nor registrant gets an empty list, and the
	 * vault is never read; so does anyone asking for an unknown application.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-mgmt/spec.md#scenario-a-user-who-may-not-manage-the-application-sees-nothing
	 */
	public function testAUserWhoMayNotManageTheApplicationSeesNothing(): void {
		$this->secrets->expects($this->never())->method('findByOwner');
		$controller = $this->controllerFor(uid: 'bob');

		$this->assertSame([], $controller->index(id: 'zgw-connector')->getData());
		$this->assertSame([], $controller->index(id: 'unknown')->getData());
		$this->assertSame(Http::STATUS_OK, $controller->index(id: 'zgw-connector')->getStatus());
	}//end testAUserWhoMayNotManageTheApplicationSeesNothing()

	/**
	 * Without a session the answer is 401.
	 *
	 * @return void
	 */
	public function testAnAnonymousCallerIsRefused(): void {
		$this->secrets->expects($this->never())->method('findByOwner');

		$response = $this->controllerFor(uid: null)->index(id: 'zgw-connector');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}//end testAnAnonymousCallerIsRefused()
}//end class
