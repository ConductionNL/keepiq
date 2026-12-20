<?php

/**
 * Keepiq Secret Type Controller
 *
 * Authenticated API controller for SecretType CRUD: listing available
 * types, creating user/global custom types, relabelling, and deleting with
 * fallback-to-login reassignment.
 *
 * @category Controller
 * @package  OCA\Keepiq\Controller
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

namespace OCA\Keepiq\Controller;

use OCA\Keepiq\Service\TypeEdit;
use InvalidArgumentException;
use OCA\Keepiq\Exception\ConflictException;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\AdminAreaAuthorizerInterface;
use OCA\Keepiq\Kernel\Contracts\SecretTypeServiceInterface;
use OCA\Keepiq\Service\NewSecretType;
use OCA\Keepiq\Settings\AdminSettings;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Authenticated API controller for SecretType CRUD.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The request, session, areas and service collaborators plus the NewSecretType it hands the service.
 */
class SecretTypeController extends OCSController {
	/**
	 * Constructor for SecretTypeController.
	 *
	 * @param IRequest $request The request object
	 * @param SecretTypeServiceInterface $typeService The secret type service
	 * @param IUserSession $userSession The user session
	 * @param AdminAreaAuthorizerInterface $areas Whether the caller holds the General admin area
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private SecretTypeServiceInterface $typeService,
		private IUserSession $userSession,
		private AdminAreaAuthorizerInterface $areas,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * List the secret types available to the current user.
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-secrets/tasks.md#task-4.2
	 */
	#[NoAdminRequired]
	public function index(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$types = $this->typeService->getAvailableTypes($user->getUID());

		return new JSONResponse(
			data: array_map(static fn ($type) => $type->jsonSerialize(), $types)
		);
	}//end index()

	/**
	 * Create a custom secret type (user scope by default; global for admins).
	 *
	 * @param string $name The unique type name
	 * @param string $label The human-readable label
	 * @param string $scope The scope (user or global)
	 * @param array<mixed>|null $fields The fields an item of this type carries
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-secrets/tasks.md#task-4.2
	 * @spec openspec/specs/admin-secret-types/spec.md#requirement-item-type-definitions
	 */
	#[NoAdminRequired]
	public function create(string $name, string $label, string $scope='user', ?array $fields=null): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$userId = $user->getUID();
		$isAdmin = $this->areas->holds(userId: $userId, areaClass: AdminSettings::class);

		try {
			$type = $this->typeService->createType(
				definition: new NewSecretType(name: $name, label: $label, scope: $scope, fields: $fields),
				userId: $userId,
				isAdmin: $isAdmin,
			);
		} catch (ForbiddenException $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_CONFLICT);
		} catch (InvalidArgumentException $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse(data: $type->jsonSerialize(), statusCode: Http::STATUS_CREATED);
	}//end create()

	/**
	 * Relabel a custom secret type the requester may manage.
	 *
	 * @param string $id The type ID
	 * @param string $label The new label
	 * @param array<mixed>|null $fields The new field list, or null to keep it
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-secrets/tasks.md#task-4.2
	 * @spec openspec/specs/admin-secret-types/spec.md#requirement-item-type-definitions
	 */
	#[NoAdminRequired]
	public function update(string $id, string $label, ?array $fields=null): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$userId = $user->getUID();
		$isAdmin = $this->areas->holds(userId: $userId, areaClass: AdminSettings::class);

		try {
			$type = $this->typeService->updateType(
				id: $id,
				edit: new TypeEdit(label: $label, fields: $fields),
				userId: $userId,
				isAdmin: $isAdmin,
			);
		} catch (NotFoundException $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_FORBIDDEN);
		} catch (InvalidArgumentException $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse(data: $type->jsonSerialize());
	}//end update()

	/**
	 * Delete a custom secret type, reassigning its secrets to login.
	 *
	 * @param string $id The type ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-secrets/tasks.md#task-4.2
	 */
	#[NoAdminRequired]
	public function destroy(string $id): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$userId = $user->getUID();
		$isAdmin = $this->areas->holds(userId: $userId, areaClass: AdminSettings::class);

		try {
			$this->typeService->deleteType($id, $userId, $isAdmin);
		} catch (NotFoundException $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_FORBIDDEN);
		}

		return new JSONResponse(data: ['status' => 'deleted']);
	}//end destroy()
}//end class
